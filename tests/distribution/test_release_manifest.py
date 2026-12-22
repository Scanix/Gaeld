import json
from pathlib import Path
from types import SimpleNamespace
import subprocess
import sys
import tempfile
import unittest

BUILDER = Path(__file__).resolve().parents[2] / 'scripts/distribution/release_manifest.py'
sys.path.insert(0, str(BUILDER.parent))
from adopt import SAIL_RELEASES
from release_manifest import (EE_2_10_2, EE_2_10_5, HOSTED_CHECKS, PRESERVATION_BASELINES, PRESERVATION_CHECKS, main,
                              preservation_predecessors, verify_archive_upgrade, verify_preservation_acceptance,
                              verify_preservation_candidate)
from unittest.mock import patch
from verify_adoption_receipt import CHECKS, sha256


class ReleaseManifestTest(unittest.TestCase):
    def test_invoice_release_uses_the_signed_preservation_predecessor(self):
        with tempfile.TemporaryDirectory() as directory:
            root = Path(directory)
            source = root / 'archive.tar.gz'
            source.write_bytes(b'invoice release fixture')
            path = root / 'acceptance.json'
            manifest = root / 'stable-preservation-manifest.json'
            previous = 'b' * 40
            stable = {'version': '3.13.0', 'edition': 'ce', 'commit': previous, 'allowed_from': PRESERVATION_BASELINES,
                      'source': {'sha256': 'a' * 64}, 'images': {}}
            stable_proof = {'sha256': 'e' * 64, 'url': 'https://example.invalid/ee-acceptance.json'}
            key, public = root / 'test.key', root / 'test.pub'
            subprocess.run(['openssl', 'genpkey', '-algorithm', 'ED25519', '-out', key], check=True)
            subprocess.run(['openssl', 'pkey', '-in', key, '-pubout', '-out', public], check=True)

            def sign_predecessor(data):
                manifest.write_text(json.dumps(data))
                subprocess.run(['openssl', 'pkeyutl', '-sign', '-inkey', key, '-rawin', '-in', manifest,
                                '-out', manifest.with_suffix('.json.sig')], check=True)

            args = SimpleNamespace(version='3.14.0', commit='c' * 40, source=source,
                                   ee_receipt=path, ee_receipt_signature='sig', ee_receipt_key='key',
                                   baseline_manifest=[manifest])
            pair = ['2.10.3']
            checks = dict.fromkeys(('capture', 'deduplication', 'missing_source_incident', 'retry', 'export',
                                    'access_controls', 'existing_rows_unchanged', 'existing_files_unchanged',
                                    'recovery_rows_unchanged', 'recovery_files_unchanged'), True)
            row = {'baseline_version': '3.13.0', 'baseline_commit': previous, 'candidate_version': args.version,
                   'candidate_commit': args.commit, 'checks': checks}
            package = {'version': pair[0], 'commit': 'd' * 40, 'content_sha256': 'c' * 64}
            receipt = {'source_sha256': sha256(source), 'candidate_images': {}, 'baseline_images': {},
                       'baseline_source_sha256': stable['source']['sha256'], 'ee_packages': [package],
                       'archive_upgrades': [dict(row, edition='CE'), dict(row, edition='EE', ee_version=pair[0],
                           ee_commit=package['commit'], ee_content_sha256=package['content_sha256'])]}
            path.write_text(json.dumps(receipt))
            for prior in ('3.12.3', '3.12.4', '3.12.5', '3.13.0-rc.19', '3.13.0-rc.20'):
                with self.assertRaisesRegex(ValueError, 'qualified predecessor'):
                    verify_archive_upgrade(args, [prior], {}, pair)
            with (patch('release_manifest.subprocess.check_output', return_value=previous),
                  patch('release_manifest.RELEASE_PUBLIC_KEY', public),
                  patch('release_manifest.RELEASE_KEY_SHA256', sha256(public))):
                sign_predecessor(stable)
                with self.assertRaisesRegex(ValueError, 'stable preservation acceptance'):
                    verify_archive_upgrade(args, ['3.13.0'], {}, pair)
                accepted = dict(stable, preservation_acceptance=stable_proof, ee_acceptance=stable_proof)
                for invalid in (PRESERVATION_BASELINES[:-1], PRESERVATION_BASELINES[::-1],
                                PRESERVATION_BASELINES[:-1] + ['3.12.4']):
                    sign_predecessor(dict(accepted, allowed_from=invalid))
                    with self.assertRaisesRegex(ValueError, 'every archive predecessor'):
                        verify_archive_upgrade(args, ['3.13.0'], {}, pair)
                sign_predecessor(accepted)
                verify_archive_upgrade(args, ['3.13.0'], {}, pair)

    def test_preservation_upgrade_matrix_tracks_the_releases_available_to_each_candidate(self):
        all_patches = ['3.12.0', '3.12.1', '3.12.2', '3.12.3', '3.12.4', '3.12.5']
        for version, lengths in [('3.13.0-rc.12', (1, 2)), ('3.13.0-rc.13', (4,)), ('3.13.0-rc.18', (4,)),
                                 ('3.13.0-rc.19', (5,)), ('3.13.0-rc.20', (6,)), ('3.13.0-rc.21', (6,)),
                                 ('3.13.0', (6,))]:
            for count in range(len(all_patches) + 1):
                allowed = all_patches[:count]
                with self.subTest(version=version, count=count):
                    if count in lengths:
                        self.assertEqual(allowed, preservation_predecessors(version, allowed))
                    else:
                        with self.assertRaisesRegex(ValueError, 'qualified predecessor'):
                            preservation_predecessors(version, allowed)
        for invalid in [all_patches[::-1], all_patches[:5] + ['3.12.4'], all_patches + ['3.12.6']]:
            with self.assertRaisesRegex(ValueError, 'qualified predecessor'):
                preservation_predecessors('3.13.0', invalid)

    def test_preservation_receipts_remain_bound_to_their_ordered_paths_from_rc19(self):
        with tempfile.TemporaryDirectory() as directory:
            source = Path(directory) / 'source.tar.gz'
            source.write_bytes(b'qualification')
            receipt = Path(directory) / 'receipt.json'
            for rc, count in ((19, 5), (20, 6), (21, 6)):
                expected = PRESERVATION_BASELINES[:count]
                args = SimpleNamespace(version=f'3.13.0-rc.{rc}', source=source, ee_receipt=receipt,
                                       ee_receipt_signature='receipt.sig', ee_receipt_key='key')
                for invalid in (None, expected[:-1], expected[::-1], expected + expected[-1:]):
                    with self.subTest(rc=rc, allowed=invalid):
                        receipt.write_text(json.dumps({'source_sha256': sha256(source), 'candidate_images': {},
                                                       'allowed_from': invalid}))
                        with self.assertRaisesRegex(ValueError, 'all archive predecessors'):
                            verify_archive_upgrade(args, expected, {}, ['2.10.5'])

    def test_preservation_keeps_the_exact_ee_package_from_rc19(self):
        with tempfile.TemporaryDirectory() as directory, patch('release_manifest.verify_archive_predecessor'):
            source = Path(directory) / 'source'
            source.write_bytes(b'qualification')
            receipt = Path(directory) / 'receipt.json'
            for version, count in [('3.13.0-rc.18', 4), ('3.13.0-rc.19', 5), ('3.13.0-rc.20', 6), ('3.13.0', 6)]:
                baselines = PRESERVATION_BASELINES[:count]
                args = SimpleNamespace(version=version, source=source, ee_receipt=receipt,
                                       ee_receipt_signature='receipt.sig', ee_receipt_key='key',
                                       baseline_manifest=[Path(v) for v in baselines])
                package = EE_2_10_2 if count == 4 else EE_2_10_5
                record = {'source_sha256': sha256(source), 'candidate_images': {}, 'allowed_from': baselines,
                          'archive_paths': {v: {} for v in baselines}, 'ee_versions': [package['version']],
                          'ee_packages': [package]}
                receipt.write_text(json.dumps(record))
                verify_archive_upgrade(args, baselines, {}, record['ee_versions'])
                if count == 4:
                    continue
                invalid = [[], [EE_2_10_2], [dict(package, version='2.11.0')], [package, EE_2_10_2]]
                for key in ('commit', 'tag_object', 'content_sha256', 'registry_zip_sha256'):
                    invalid.append([{**package, key: '0' * len(package[key])}])
                for packages in invalid:
                    with self.subTest(version=version, packages=packages):
                        versions = [p['version'] for p in packages] or record['ee_versions']
                        receipt.write_text(json.dumps(dict(record, ee_packages=packages, ee_versions=versions)))
                        with self.assertRaisesRegex(ValueError, 'published EE v2.10.5'):
                            verify_archive_upgrade(args, baselines, {}, versions)
                receipt.write_text(json.dumps(record))
                with self.assertRaisesRegex(ValueError, 'published EE v2.10.5'):
                    verify_archive_upgrade(args, baselines, {}, ['2.11.0'])

    def test_new_preservation_candidate_requires_every_signed_patch_and_both_editions(self):
        with tempfile.TemporaryDirectory() as directory:
            root = Path(directory)
            source = root / 'archive.tar.gz'
            source.write_bytes(b'qualification')
            receipt = root / 'acceptance.json'
            pair = [EE_2_10_5['version']]
            baselines = PRESERVATION_BASELINES
            args = SimpleNamespace(version='3.13.0-rc.20', commit='c' * 40, source=source,
                                   ee_receipt=receipt, ee_receipt_signature='receipt.sig', ee_receipt_key='key',
                                   baseline_manifest=[root / version / 'release.json' for version in baselines])
            paths = {version: {'baseline_version': version} for version in baselines}
            record = {'source_sha256': sha256(source), 'candidate_images': {}, 'archive_paths': paths, 'allowed_from': baselines,
                      'ee_packages': [EE_2_10_5], 'ee_versions': pair,
                      'preservation_qualification': {'profile': 'gaeld-sealed-package/1.0.0',
                      'baseline_commit': 'a' * 40, 'status': 'passed', 'qualification_only': True,
                      'evidence_sha256': 'b' * 64, 'checks': dict.fromkeys(PRESERVATION_CHECKS, True)}}
            receipt.write_text(json.dumps(record))
            with (patch('release_manifest.subprocess.check_output', return_value='a' * 40),
                  patch('release_manifest.verify_archive_predecessor') as verify):
                verify_preservation_candidate(args, baselines, {}, pair)
                self.assertEqual(
                    [(args, version, manifest, paths[version], pair, {pair[0]: EE_2_10_5}) for version, manifest in
                     zip(baselines, args.baseline_manifest, strict=True)],
                    [call.args for call in verify.call_args_list])
                args.baseline_manifest.pop()
                with self.assertRaisesRegex(ValueError, 'every supported upgrade path'):
                    verify_preservation_candidate(args, baselines, {}, pair)
                paths.pop('3.12.5')
                receipt.write_text(json.dumps(record))
                with self.assertRaisesRegex(ValueError, 'all published upgrade paths'):
                    verify_preservation_candidate(args, baselines, {}, pair)
                with self.assertRaisesRegex(ValueError, 'archive predecessor'):
                    verify_preservation_candidate(args, ['3.12.0', '3.12.1'], {}, pair)

    def test_preservation_qualification_excludes_stable_and_requires_independent_recovery(self):
        with tempfile.TemporaryDirectory() as directory:
            root = Path(directory)
            source = root / 'source'
            source.write_bytes(b'qualification')
            path = root / 'receipt.json'
            args = SimpleNamespace(version='3.13.0', source=source, ee_receipt=path)
            with self.assertRaisesRegex(ValueError, 'Stable publication'):
                verify_preservation_candidate(args, ['3.12.0'], {}, ['2.10.1'])
            args.version = '3.13.0-rc.1'
            checks = dict.fromkeys(('pdfa_2b', 'cms_signature', 'rfc3161_https', 'compliance_retention',
                                    'renewal', 'independent_recovery', 'prior_archive_continuity', 'ce_ee_compatibility'), True)
            proof = {'profile': 'gaeld-sealed-package/1.0.0', 'baseline_commit': 'a' * 40, 'status': 'passed',
                     'qualification_only': True, 'evidence_sha256': 'b' * 64, 'checks': checks}
            receipt = {'source_sha256': sha256(source), 'candidate_images': {}, 'preservation_qualification': proof}
            with patch('release_manifest.subprocess.check_output', return_value='a' * 40):
                path.write_text(json.dumps(receipt))
                verify_preservation_candidate(args, ['3.12.0'], {}, ['2.10.1'])
                checks['independent_recovery'] = False
                path.write_text(json.dumps(receipt))
                with self.assertRaisesRegex(ValueError, 'incomplete'):
                    verify_preservation_candidate(args, ['3.12.0'], {}, ['2.10.1'])

    def test_stable_preservation_requires_signed_predecessor_release_pair_and_reviewed_hosted_evidence(self):
        with tempfile.TemporaryDirectory() as directory:
            root = Path(directory)
            source = root / 'source.tar.gz'
            source.write_bytes(b'stable test fixture')
            previous, current = 'a' * 40, 'b' * 40
            baselines = PRESERVATION_BASELINES
            predecessor_commits = dict(zip(baselines, [previous, 'c' * 40, 'd' * 40, 'e' * 40, 'f' * 40, '1' * 40], strict=True))
            key, public = root / 'fixture.key', root / 'fixture.pub'
            subprocess.run(['openssl', 'genpkey', '-algorithm', 'ED25519', '-out', key], check=True)
            subprocess.run(['openssl', 'pkey', '-in', key, '-pubout', '-out', public], check=True)
            manifests = []
            for version, commit in predecessor_commits.items():
                baseline = root / version / 'release.json'
                baseline.parent.mkdir()
                baseline.write_text(json.dumps({'version': version, 'edition': 'ce', 'commit': commit,
                                                'source': {'sha256': 'd' * 64}, 'images': {'app': 'previous'}}))
                subprocess.run(['openssl', 'pkeyutl', '-sign', '-inkey', key, '-rawin', '-in', baseline,
                                '-out', baseline.with_suffix('.json.sig')], check=True)
                manifests.append(baseline)
            target = root / 'receipt.json'
            args = SimpleNamespace(version='3.13.0', commit=current, source=source, ee_receipt=target,
                                   ee_receipt_signature='fixture', ee_receipt_key='fixture', baseline_manifest=manifests)
            checks = dict.fromkeys(('capture', 'deduplication', 'missing_source_incident', 'retry', 'export',
                                    'access_controls', 'existing_rows_unchanged', 'existing_files_unchanged',
                                    'recovery_rows_unchanged', 'recovery_files_unchanged'), True)
            row = {'baseline_version': '3.12.0', 'baseline_commit': previous, 'candidate_version': '3.13.0',
                   'candidate_commit': current, 'checks': checks}
            package = EE_2_10_5.copy()
            proof = {'profile': 'gaeld-sealed-package/1.0.0', 'provider': 'gaeld-hosted', 'qualification_only': False,
                     'status': 'passed', 'baseline_commit': previous, 'baseline_commits': predecessor_commits,
                     'released_candidate': '3.13.0-rc.20',
                     'evidence_sha256': 'e' * 64, 'provider_profile_sha256': 'f' * 64,
                     'checks': dict.fromkeys(PRESERVATION_CHECKS + HOSTED_CHECKS, True),
                     'signoffs': {role: 'a' * 64 for role in ('operations', 'accounting', 'legal')}}
            images = {key: reference + '@sha256:' + 'e' * 64 for key, reference in
                      {'app': 'ghcr.io/scanix/gaeld', 'web': 'ghcr.io/scanix/gaeld-web',
                       'postgres': 'ghcr.io/scanix/gaeld-postgres', 'redis': 'ghcr.io/scanix/gaeld-redis'}.items()}
            paths = {}
            for version, commit in predecessor_commits.items():
                edition_row = dict(row, baseline_version=version, baseline_commit=commit)
                paths[version] = {
                    'baseline_source_sha256': 'd' * 64, 'baseline_images': {'app': 'previous'},
                    'archive_upgrades': [dict(edition_row, edition='CE'), dict(
                        edition_row, edition='EE', ee_version=package['version'], ee_commit=package['commit'],
                        ee_content_sha256=package['content_sha256'])],
                }
            receipt = {'ce_commit': current, 'ce_version': '3.13.0', 'boundary_contract': '1.0.0',
                       'status': 'passed', 'ee_versions': [package['version']],
                       'source_sha256': sha256(source), 'candidate_images': images,
                       'ee_packages': [package], 'archive_paths': paths, 'allowed_from': baselines,
                       'preservation_acceptance': proof}

            def verify(data):
                target.write_text(json.dumps(data))
                verify_preservation_acceptance(args, baselines, images, [package['version']])

            def commit_for_tag(argv, **kwargs):
                version = argv[-1].removeprefix('refs/tags/v').removesuffix('^{commit}')
                return predecessor_commits.get(version, current)

            with (patch('release_manifest.subprocess.check_output', side_effect=commit_for_tag),
                  patch('release_manifest.RELEASE_PUBLIC_KEY', public),
                  patch('release_manifest.RELEASE_KEY_SHA256', sha256(public)),
                  patch('release_manifest.EE_ACCEPTANCE_KEY_SHA256', sha256(public))):
                verify(receipt)
                signature = root / 'receipt.sig'
                subprocess.run(['openssl', 'pkeyutl', '-sign', '-inkey', key, '-rawin', '-in', target,
                                '-out', signature], check=True)
                manifest = root / 'stable-manifest.json'
                cli = [str(BUILDER), '--version', args.version, '--commit', args.commit, '--source', str(source),
                       '--provenance', str(source), '--sbom', str(source), '--output', str(manifest),
                       '--compatible-ee-versions', json.dumps([package['version']]), '--allowed-from', json.dumps(baselines),
                       '--ee-receipt', str(target), '--ee-receipt-key', str(public),
                       '--ee-receipt-signature', str(signature)]
                for baseline in manifests:
                    cli.extend(['--baseline-manifest', str(baseline)])
                for role in images:
                    cli.extend(['--' + role + '-digest', 'sha256:' + 'e' * 64])
                with patch.object(sys, 'argv', cli):
                    main()
                    self.assertEqual(sha256(target), json.loads(manifest.read_text())['preservation_acceptance']['sha256'])
                    target.write_bytes(target.read_bytes() + b' ')
                    with self.assertRaises(subprocess.CalledProcessError):
                        main()
                first = paths[baselines[0]]
                cases = [
                    (dict(receipt, allowed_from=baselines[:-1]), 'all archive predecessors'),
                    (dict(receipt, preservation_acceptance=dict(proof, released_candidate='3.13.0-rc.19')), 'same predecessor'),
                    (dict(receipt, archive_paths={v: path for v, path in paths.items() if v != '3.12.5'}), 'all published'),
                    (dict(receipt, preservation_acceptance=dict(proof, released_candidate='3.13.0-rc.18')), 'same predecessor'),
                    (dict(receipt, archive_paths={v: path for v, path in paths.items() if v != '3.12.4'}), 'all published'),
                    (dict(receipt, preservation_acceptance=None), 'hosted provider'),
                    (dict(receipt, preservation_acceptance=dict(proof, qualification_only=True)), 'hosted provider'),
                    (dict(receipt, preservation_acceptance=dict(proof, signoffs={'operations': 'a' * 64})), 'sign-offs'),
                    (dict(receipt, preservation_acceptance=dict(proof, checks=dict(proof['checks'], latest_renewal=False))), 'incomplete'),
                    (dict(receipt, archive_paths={**paths, baselines[0]: dict(first, baseline_source_sha256='e' * 64)}), 'signed predecessor'),
                    (dict(receipt, archive_paths={**paths, baselines[0]: dict(first, archive_upgrades=[
                        dict(row, edition='CE', candidate_commit='d' * 40), first['archive_upgrades'][1]])}), 'preservation build'),
                    (dict(receipt, archive_paths={**paths, baselines[0]: dict(first, archive_upgrades=[dict(row, edition='CE')])}), 'missing an exact'),
                    (dict(receipt, archive_paths={version: path for version, path in paths.items() if version != '3.12.3'}), 'all published'),
                    (dict(receipt, preservation_acceptance=dict(proof, baseline_commits={'3.12.0': previous})), 'different predecessor'),
                    (dict(receipt, source_sha256='0' * 64), 'exact source'),
                    (dict(receipt, candidate_images={'app': 'different'}), 'exact source'),
                ]
                for data, message in cases:
                    with self.subTest(message=message), self.assertRaisesRegex(ValueError, message):
                        verify(data)
                with (patch('release_manifest.subprocess.check_output', side_effect=[*predecessor_commits.values(), 'c' * 40]),
                      self.assertRaisesRegex(ValueError, 'stable source commit')):
                    verify(receipt)
                target.write_text(json.dumps(receipt))
                with self.assertRaisesRegex(ValueError, 'qualified predecessor'):
                    verify_preservation_acceptance(args, ['3.12.0'], images, [package['version']])
                baseline.write_bytes(baseline.read_bytes() + b' ')
                with self.assertRaises(subprocess.CalledProcessError):
                    verify(receipt)

    def test_archive_receipt_binds_both_editions_to_the_same_predecessor_and_complete_recovery(self):
        with tempfile.TemporaryDirectory() as directory:
            root = Path(directory)
            source = root / 'app.tar.gz'
            source.write_bytes(b'exact release payload')
            path = root / 'integrated.json'
            manifest = root / 'release.json'
            args = SimpleNamespace(source=source, ee_receipt=path, ee_receipt_signature='sig', ee_receipt_key='key', baseline_manifest=[manifest], version='3.12.0')
            images = {'app': 'test@sha256:' + 'd' * 64}
            baseline_images = {name: 'original@sha256:' + 'c' * 64 for name in ('app','web','postgres','redis')}
            predecessor = {'version':'3.11.0','commit':'a' * 40,'edition':'ce','source':{'sha256':'f' * 64},'images':baseline_images}
            manifest.write_text(json.dumps(predecessor))
            key = root / 'test.key'
            public = root / 'test.pub'
            subprocess.run(['openssl','genpkey','-algorithm','ED25519','-out',key],check=True)
            subprocess.run(['openssl','pkey','-in',key,'-pubout','-out',public],check=True)
            subprocess.run(['openssl','pkeyutl','-sign','-inkey',key,'-rawin','-in',manifest,
                            '-out',manifest.with_name('release.json.sig')],check=True)
            checks = dict.fromkeys(('capture','deduplication','missing_source_incident','retry','export','access_controls',
                                    'existing_rows_unchanged','existing_files_unchanged','recovery_rows_unchanged','recovery_files_unchanged'), True)
            row = {'baseline_version':'3.11.0','baseline_commit':'a' * 40,'checks':checks}
            report = {'source_sha256':sha256(source),'candidate_images':images,'baseline_source_sha256':'f' * 64,'baseline_images':baseline_images,
                      'ee_packages':[{'version':'2.10.0', 'commit':'b' * 40, 'content_sha256':'c' * 64}],
                      'archive_upgrades':[dict(row, edition='CE'),dict(row,edition='EE',ee_version='2.10.0',
                                                                     ee_commit='b' * 40,ee_content_sha256='c' * 64)]}
            with (patch('release_manifest.subprocess.check_output',return_value='a' * 40),
                  patch('release_manifest.RELEASE_PUBLIC_KEY',public),
                  patch('release_manifest.RELEASE_KEY_SHA256',sha256(public))):
                path.write_text(json.dumps(report))
                verify_archive_upgrade(args,['3.11.0'],images,['2.10.0'])
                report['baseline_source_sha256'] = 'e' * 64
                path.write_text(json.dumps(report))
                with self.assertRaisesRegex(ValueError,'signed predecessor'):
                    verify_archive_upgrade(args,['3.11.0'],images,['2.10.0'])
                report['baseline_source_sha256'] = 'f' * 64
                report['archive_upgrades'][1]['ee_commit'] = 'e' * 40
                path.write_text(json.dumps(report))
                with self.assertRaisesRegex(ValueError,'signed commit'):
                    verify_archive_upgrade(args,['3.11.0'],images,['2.10.0'])
                report['archive_upgrades'][1]['ee_commit'] = 'b' * 40
                report['archive_upgrades'][1]['checks'] = dict(checks,recovery_files_unchanged=False)
                path.write_text(json.dumps(report))
                with self.assertRaisesRegex(ValueError,'incomplete'):
                    verify_archive_upgrade(args,['3.11.0'],images,['2.10.0'])
                report['archive_upgrades'].pop()
                path.write_text(json.dumps(report))
                with self.assertRaisesRegex(ValueError,'missing an exact'):
                    verify_archive_upgrade(args,['3.11.0'],images,['2.10.0'])

    def test_patch_binds_signed_baselines_and_the_previous_stable_rollback(self):
        for target, allowed in [('3.12.1-rc.1', ['3.11.0', '3.12.0']),
                                ('3.12.2-rc.1', ['3.11.0', '3.12.0', '3.12.1']),
                                ('3.12.2', ['3.11.0', '3.12.0', '3.12.1']),
                                ('3.12.3-rc.1', ['3.11.0', '3.12.0', '3.12.1', '3.12.2']),
                                ('3.12.3', ['3.11.0', '3.12.0', '3.12.1', '3.12.2']),
                                ('3.12.4-rc.1', ['3.11.0', '3.12.0', '3.12.1', '3.12.2', '3.12.3']),
                                ('3.12.4', ['3.11.0', '3.12.0', '3.12.1', '3.12.2', '3.12.3']),
                                ('3.12.5-rc.1', ['3.11.0', '3.12.0', '3.12.1', '3.12.2', '3.12.3', '3.12.4']),
                                ('3.12.5', ['3.11.0', '3.12.0', '3.12.1', '3.12.2', '3.12.3', '3.12.4'])]:
            with self.subTest(target=target):
                self.check_archive_patch(target, allowed)

    def check_archive_patch(self, target, allowed):
        with tempfile.TemporaryDirectory() as directory:
            root = Path(directory)
            source = root / 'source'
            source.write_bytes(b'patched source')
            key, public = root / 'test.key', root / 'test.pub'
            subprocess.run(['openssl', 'genpkey', '-algorithm', 'ED25519', '-out', key], check=True)
            subprocess.run(['openssl', 'pkey', '-in', key, '-pubout', '-out', public], check=True)
            images = {'app': 'candidate@sha256:' + 'd' * 64}
            package = (EE_2_10_5 if target.startswith(('3.12.4', '3.12.5')) else EE_2_10_2).copy()
            report = {'source_sha256': sha256(source), 'candidate_images': images,
                      'ee_packages': [package], 'archive_paths': {}}
            args = SimpleNamespace(version=target, commit='e' * 40, source=source,
                                   ee_receipt=root / 'receipt.json', ee_receipt_signature='sig',
                                   ee_receipt_key='key', baseline_manifest=[])
            revisions = {}
            if target.startswith(('3.12.4', '3.12.5')):
                report['allowed_from'] = allowed
            for version, prefix in zip(allowed, 'abcdef'[:len(allowed)], strict=True):
                manifest = root / version
                previous = {'version': version, 'commit': prefix * 40, 'edition': 'ce',
                            'source': {'sha256': prefix * 64}, 'images': {'app': 'published@sha256:' + prefix * 64}}
                manifest.write_text(json.dumps(previous))
                revisions[f'refs/tags/v{version}^{{commit}}'] = previous['commit']
                subprocess.run(['openssl', 'pkeyutl', '-sign', '-inkey', key, '-rawin', '-in', manifest,
                                '-out', root / (version + '.sig')], check=True)
                args.baseline_manifest.append(manifest)
                checks = dict.fromkeys(('capture', 'deduplication', 'missing_source_incident', 'retry', 'export',
                                        'access_controls', 'existing_rows_unchanged', 'existing_files_unchanged',
                                        'recovery_rows_unchanged', 'recovery_files_unchanged'), True)
                if version != '3.11.0':
                    checks.update(rollback_to_predecessor=True, rollback_login_and_data=True)
                row = {'baseline_version': version, 'baseline_commit': previous['commit'], 'candidate_version': args.version,
                       'candidate_commit': args.commit, 'checks': checks}
                report['archive_paths'][version] = {
                    'baseline_source_sha256': previous['source']['sha256'], 'baseline_images': previous['images'],
                    'archive_upgrades': [dict(row, edition='CE'),
                                         dict(row, edition='EE', ee_version=package['version'],
                                              ee_commit=package['commit'], ee_content_sha256=package['content_sha256'])]}

            def verify():
                args.ee_receipt.write_text(json.dumps(report))
                verify_archive_upgrade(args, allowed, images, [package['version']])

            with (patch('release_manifest.subprocess.check_output', side_effect=lambda cmd, **kwargs: revisions[cmd[-1]]),
                  patch('release_manifest.RELEASE_PUBLIC_KEY', public),
                  patch('release_manifest.RELEASE_KEY_SHA256', sha256(public))):
                verify()
                for version in allowed[1:]:
                    rows = report['archive_paths'][version]['archive_upgrades']
                    rows[1]['checks'] = dict(rows[1]['checks'], rollback_login_and_data=False)
                    with self.assertRaisesRegex(ValueError, 'incomplete'):
                        verify()
                    rows[1]['checks']['rollback_login_and_data'] = True
                if target.startswith(('3.12.4', '3.12.5')):
                    for invalid in (allowed[:-1], allowed[::-1], allowed + allowed[-1:]):
                        report['allowed_from'] = invalid
                        with self.assertRaisesRegex(ValueError, 'all published predecessors'):
                            verify()
                    report['allowed_from'] = allowed
                    report['ee_packages'] = [EE_2_10_2]
                    with self.assertRaisesRegex(ValueError, 'published EE'):
                        verify()
                    report['ee_packages'] = [package]
                    for version in allowed:
                        path = report['archive_paths'].pop(version)
                        with self.assertRaisesRegex(ValueError, 'all published'):
                            verify()
                        report['archive_paths'][version] = path
                        rows = path['archive_upgrades']
                        rows.append(rows[1])
                        with self.assertRaisesRegex(ValueError, 'exact CE or EE'):
                            verify()
                        rows.pop()
                    last = args.baseline_manifest[-1]
                    original = last.read_bytes()
                    last.write_bytes(original + b' ')
                    with self.assertRaises(subprocess.CalledProcessError):
                        verify()
                    last.write_bytes(original)
                    verify()
                if target.startswith(('3.12.2', '3.12.3', '3.12.4', '3.12.5')):
                    report['ee_packages'] = [dict(package, registry_zip_sha256='f' * 64)]
                    with self.assertRaisesRegex(ValueError, 'published EE'):
                        verify()
                    report['ee_packages'] = [package]
                rows = report['archive_paths'][allowed[-1]]['archive_upgrades']
                rows[0]['candidate_commit'] = 'f' * 40
                with self.assertRaisesRegex(ValueError, 'exact patch target'):
                    verify()
                rows[0]['candidate_commit'] = args.commit
                args.baseline_manifest.reverse()
                with self.assertRaisesRegex(ValueError, 'signed predecessor'):
                    verify()
                args.baseline_manifest.reverse()
                del report['archive_paths']['3.11.0']
                with self.assertRaisesRegex(ValueError, 'all published'):
                    verify()

    def test_requires_attestations_and_exact_ee_acceptance_before_declaring_compatibility(self):
        with tempfile.TemporaryDirectory() as directory:
            root = Path(directory)
            for name in ('source.tar.gz', 'provenance.json', 'sbom.json'):
                (root / name).write_text('{}')
            subprocess.run(['git', 'init', '--quiet', directory], check=True)
            subprocess.run(['git', '-c', 'user.name=Fixture', '-c', 'user.email=fixture@example.invalid',
                            'commit', '--allow-empty', '--quiet', '-m', 'Test baseline'], cwd=root, check=True)
            previous_commit = subprocess.check_output(['git', 'rev-parse', 'HEAD'], cwd=root, text=True).strip()
            for baseline in SAIL_RELEASES:
                subprocess.run(['git', 'tag', 'v' + baseline], cwd=root, check=True)
            receipt = {'schema': 1, 'status': 'passed', 'candidate_version': '3.11.0-rc.2',
                       'baseline_commit': previous_commit, 'host_system': 'Linux',
                       'candidate_commit': 'a' * 40, 'source_tree_clean': True,
                       'source_sha256': sha256(root / 'source.tar.gz'), 'platform': 'linux/amd64',
                       'candidate_images': {'app': 'ghcr.io/scanix/gaeld@sha256:' + 'b' * 64,
                                            'web': 'ghcr.io/scanix/gaeld-web@sha256:' + 'b' * 64,
                                            'postgres': 'docker.io/library/postgres@sha256:' + 'b' * 64,
                                            'redis': 'docker.io/library/redis@sha256:' + 'b' * 64},
                       'checks': dict.fromkeys(CHECKS, True)}
            receipts = [dict(receipt, baseline_version=previous, source_kind='git', platform=arch)
                        for previous in SAIL_RELEASES for arch in ('linux/amd64', 'linux/arm64')]
            receipts.extend(dict(receipt, baseline_version='3.9.0', source_kind='archive', platform=arch)
                            for arch in ('linux/amd64', 'linux/arm64'))
            (root / 'adoption.json').write_text(json.dumps(receipts))
            command = [sys.executable, str(BUILDER), '--version', '3.11.0-rc.2', '--commit', 'a' * 40,
                       '--source', str(root / 'source.tar.gz'), '--allowed-from', json.dumps(SAIL_RELEASES),
                       '--provenance', str(root / 'provenance.json'), '--sbom', str(root / 'sbom.json'),
                       '--adoption-receipt', str(root / 'adoption.json'),
                       '--output', str(root / 'release.json')]
            for image in ('app', 'web', 'postgres', 'redis'):
                command += ['--' + image + '-digest', 'sha256:' + 'b' * 64]
            subprocess.run(command, check=True, capture_output=True, cwd=root)
            manifest = json.loads((root / 'release.json').read_text())
            self.assertEqual([], manifest['compatible_ee_versions'])
            self.assertEqual(list(SAIL_RELEASES), manifest['allowed_from'])
            self.assertEqual(4, len(manifest['images']))
            self.assertEqual(sha256(root / 'adoption.json'), manifest['adoption_acceptance']['sha256'])
            result = subprocess.run(command + ['--compatible-ee-versions', '["2.9.31"]'], capture_output=True, cwd=root)
            self.assertNotEqual(0, result.returncode)
            self.assertIn(b'signed exact-pair acceptance receipt', result.stderr)
            (root / 'adoption.json').write_text(json.dumps(receipts[1:]))
            result = subprocess.run(command, capture_output=True, cwd=root)
            self.assertNotEqual(0, result.returncode)
            self.assertIn(b'missing a supported Git baseline', result.stderr)
            (root / 'adoption.json').write_text(json.dumps(receipts[:-1]))
            result = subprocess.run(command, capture_output=True, cwd=root)
            self.assertNotEqual(0, result.returncode)
            self.assertIn(b'archive must pass on each architecture', result.stderr)
            receipts[0]['checks']['restore'] = False
            (root / 'adoption.json').write_text(json.dumps(receipts))
            result = subprocess.run(command, capture_output=True, cwd=root)
            self.assertNotEqual(0, result.returncode)
            self.assertIn(b'missing or failed recovery checks', result.stderr)


if __name__ == '__main__':
    unittest.main()
