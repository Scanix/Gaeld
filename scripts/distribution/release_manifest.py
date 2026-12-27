#!/usr/bin/env python3
"""Build the document signed by the protected public-release workflow."""
import argparse
import hashlib
import json
from pathlib import Path
import re
import subprocess

from adopt import SAIL_RELEASES
from manage import EE_ACCEPTANCE_KEY_SHA256, RELEASE_KEY_SHA256, build_image_repositories, supports_managed_postgres, supports_managed_redis, version as version_order
from verify_adoption_receipt import verify as verify_adoption_receipt


RELEASE_PUBLIC_KEY = Path(__file__).resolve().parents[2] / 'docs/keys/release.pub'
PRESERVATION_BASELINES = ['3.12.0', '3.12.1', '3.12.2', '3.12.3', '3.12.4', '3.12.5', '3.12.6']
ARCHIVE_PREDECESSORS = {
    '3.12.0': ['3.11.0'],
    '3.12.1': ['3.11.0', '3.12.0'],
    '3.12.2': ['3.11.0', '3.12.0', '3.12.1'],
    '3.12.3': ['3.11.0', '3.12.0', '3.12.1', '3.12.2'],
    '3.12.4': ['3.11.0', '3.12.0', '3.12.1', '3.12.2', '3.12.3'],
    '3.12.5': ['3.11.0', '3.12.0', '3.12.1', '3.12.2', '3.12.3', '3.12.4'],
    '3.12.6': ['3.11.0', '3.12.0', '3.12.1', '3.12.2', '3.12.3', '3.12.4', '3.12.5'],
}

# Public package identity recorded in the signed v3.12.1 EE acceptance.
EE_2_10_2 = {
    'version': '2.10.2',
    'commit': 'e61c2533263084f98aedba31b73fc4af7154887b',
    'content_sha256': '9d1ba467c613e7ca717aa87467600697cc15434ba69ed851646c1073ab6375d0',
    'registry_zip_sha256': 'a84b32d8d14ace9696a9e7dc9b03872ec8b4be87c153ec616ccb339aa9b8e9ef',
    'tag_object': 'b2c788476ad5790ab7a608a7a12a4e919dbc3fb8',
}

# Keep the Enterprise identity for 3.12.4, 3.12.5 and preservation RC.19 and RC.20.
EE_2_10_5 = {
    'version': '2.10.5',
    'commit': 'e3f6a4ca2753ea9322f8f73d01b3c5210b936062',
    'content_sha256': 'c7580ecf41c7018cd30e11b1da44ad00f4d5a335fdcecb6cffef340714a1a432',
    'registry_zip_sha256': 'ac286b81009940e4615337c53f358a13c6045cd7aa7442847d5a1eecf91d455f',
    'tag_object': '5e013486d35f0cf63b1ce8a3261e696f8e3bd14f',
}


EE_2_10_6 = {
    'version': '2.10.6',
    'commit': '064774115c28557c28b40c4625ec7974283a9ea5',
    'content_sha256': 'e960a33417eb99ac487df39f199271743e9b8eb9c909eb8a63ad660697b34fc7',
    'registry_zip_sha256': '6a4d9cae3abe2c973512002a0f3a5e0c6226b7b061f087200ad745f40576cc32',
    'tag_object': '38b8254ecb6b84cf317859c68af5f22dfa9d1eb1',
}


def preservation_paths(version):
    candidate = re.fullmatch(r'3\.13\.0-rc\.([1-9][0-9]*)', version)
    if candidate and int(candidate[1]) <= 12:
        return (['3.12.0'], PRESERVATION_BASELINES[:2])
    if candidate and int(candidate[1]) <= 18:
        return (PRESERVATION_BASELINES[:4],)
    if candidate and int(candidate[1]) == 19:
        return (PRESERVATION_BASELINES[:5],)
    if candidate and int(candidate[1]) == 20:
        return (PRESERVATION_BASELINES[:6],)
    return (PRESERVATION_BASELINES,)


def preservation_predecessors(version, allowed):
    if allowed not in preservation_paths(version):
        raise ValueError('Preservation requires the qualified predecessor releases in order.')
    return allowed


def sha256(path):
    with Path(path).open('rb') as stream:
        return hashlib.file_digest(stream, 'sha256').hexdigest()


def verify_installer(args, allowed, images):
    if not isinstance(allowed, list) or sorted(allowed) != sorted(SAIL_RELEASES):
        raise ValueError('The v3.11 installer requires exact rehearsals from every supported Sail release.')
    evidence = json.loads(Path(args.adoption_receipt).read_text())
    if not isinstance(evidence, list):
        raise ValueError('A complete adoption matrix is required.')
    observed = set()
    for receipt in evidence:
        if not isinstance(receipt, dict) or receipt.get('host_system') != 'Linux' or receipt.get('baseline_version') not in allowed:
            raise ValueError('The adoption matrix contains an unknown baseline.')
        previous = receipt['baseline_version']
        tag_commit = subprocess.check_output(['git', 'rev-parse', f'refs/tags/v{previous}^{{commit}}'], text=True).strip()
        verify_adoption_receipt(receipt, version=args.version, commit=args.commit, source=args.source,
                                images=images, baseline_version=previous, baseline_commit=tag_commit)
        observed.add((previous, receipt['platform'], receipt['source_kind']))
    required = {(previous, platform, 'git') for previous in allowed for platform in ('linux/amd64', 'linux/arm64')}
    if not required.issubset(observed):
        raise ValueError('The adoption matrix is missing a supported Git baseline or Docker architecture.')
    required.update(('3.9.0', platform, 'archive') for platform in ('linux/amd64', 'linux/arm64'))
    if observed != required or len(evidence) != len(required):
        raise ValueError('The published v3.9.0 archive must pass on each architecture, with one receipt per required route.')


def verify_archive_upgrade(args, allowed, images, ee):
    stage = args.version.split('-')[0]
    if stage == '3.13.0':
        baselines = preservation_predecessors(args.version, allowed)
    else:
        baselines = ARCHIVE_PREDECESSORS[stage]
    if allowed != baselines or not ee:
        raise ValueError('Archive packages require the qualified predecessor releases and a verified EE pair.')
    if not all((args.ee_receipt, args.ee_receipt_signature, args.ee_receipt_key)):
        raise ValueError('A signed exact-pair acceptance receipt is required before declaring EE compatibility.')
    receipt = json.loads(Path(args.ee_receipt).read_text())
    if receipt.get('source_sha256') != sha256(args.source) or receipt.get('candidate_images') != images:
        raise ValueError('Archive qualification must cover the exact source bytes and images.')
    if stage in ('3.12.2', '3.12.3') and (ee != ['2.10.2'] or receipt.get('ee_packages') != [EE_2_10_2]):
        raise ValueError(f'The v{stage} upgrade requires the published EE v2.10.2 package.')
    # RC.19 first added the 3.12.4 baseline. Keep earlier preservation receipts verifiable.
    preservation = stage == '3.13.0' and '3.12.4' in baselines
    if stage in ('3.12.4', '3.12.5', '3.12.6') or preservation:
        if receipt.get('allowed_from') != baselines:
            if preservation:
                raise ValueError('The signed preservation receipt must cover all archive predecessors in order.')
            raise ValueError('The signed maintenance receipt must cover all published predecessors in order.')
        uses_new_package = stage == '3.12.6' or (preservation and '3.12.6' in baselines)
        expected = EE_2_10_6 if uses_new_package else EE_2_10_5
        if ee != [expected['version']] or receipt.get('ee_packages') != [expected]:
            raise ValueError(f"The v{stage} upgrade requires the published EE v{expected['version']} package.")
    if len(baselines) > 1:
        paths = receipt.get('archive_paths')
        if not isinstance(paths, dict) or set(paths) != set(baselines):
            raise ValueError('Qualification requires all published upgrade paths.')
    else:
        paths = {baselines[0]: receipt}
    manifests = args.baseline_manifest
    if not manifests or len(manifests) != len(baselines):
        raise ValueError('A signed predecessor manifest is required for every supported upgrade path.')
    packages = {package['version']: package for package in receipt.get('ee_packages', [])}
    for baseline, manifest in zip(baselines, manifests, strict=True):
        verify_archive_predecessor(args, baseline, Path(manifest), paths[baseline], ee, packages)


def verify_archive_predecessor(args, version, manifest, evidence, ee, packages):
    previous = subprocess.check_output(['git', 'rev-parse', f'refs/tags/v{version}^{{commit}}'], text=True).strip()
    key = RELEASE_PUBLIC_KEY
    if sha256(key) != RELEASE_KEY_SHA256:
        raise ValueError('Unexpected public release signing key.')
    subprocess.run(['openssl', 'pkeyutl', '-verify', '-pubin', '-inkey', key, '-rawin', '-in', manifest,
                    '-sigfile', manifest.with_name(manifest.name + '.sig')], check=True)
    baseline = json.loads(manifest.read_text())
    if (baseline.get('version') != version or baseline.get('edition') != 'ce' or baseline.get('commit') != previous
            or evidence.get('baseline_source_sha256') != baseline['source']['sha256']
            or evidence.get('baseline_images') != baseline['images']):
        raise ValueError('Archive qualification must use the signed predecessor source and image digests.')
    attempts = evidence.get('archive_upgrades')
    if not isinstance(attempts, list):
        raise ValueError('Both CE and EE archive upgrade and recovery results are required.')
    tested = set()
    checks = ('capture', 'deduplication', 'missing_source_incident', 'retry', 'export', 'access_controls',
              'existing_rows_unchanged', 'existing_files_unchanged', 'recovery_rows_unchanged', 'recovery_files_unchanged')
    stage = args.version.split('-')[0]
    patch = stage in ARCHIVE_PREDECESSORS and len(ARCHIVE_PREDECESSORS[stage]) > 1
    if patch and version.startswith('3.12.'):
        checks += ('rollback_to_predecessor', 'rollback_login_and_data')
    for row in attempts:
        if not isinstance(row, dict) or row.get('baseline_version') != version or row.get('baseline_commit') != previous:
            raise ValueError('Archive upgrades require the signed predecessor commit.')
        if (patch or stage == '3.13.0') and (row.get('candidate_version') != args.version or row.get('candidate_commit') != args.commit):
            raise ValueError('An upgrade row does not identify the exact patch target or preservation build.')
        if not isinstance(row.get('checks'), dict) or any(row['checks'].get(check) is not True for check in checks):
            raise ValueError('Archive upgrade or recovery evidence is incomplete.')
        edition = row.get('edition')
        if edition == 'CE':
            tested.add('CE')
        elif edition == 'EE' and row.get('ee_version') in ee:
            package = packages.get(row['ee_version'], {})
            commit, content = row.get('ee_commit', ''), row.get('ee_content_sha256', '')
            if (not re.fullmatch(r'[a-f0-9]{40}', commit) or not re.fullmatch(r'[a-f0-9]{64}', content)
                    or commit != package.get('commit') or content != package.get('content_sha256')):
                raise ValueError('The restored EE package must match the signed commit and content digest.')
            tested.add(row['ee_version'])
        else:
            raise ValueError('The archive receipt contains an unrecognized edition pair.')
    if tested != {'CE', *ee} or len(attempts) != len(tested):
        raise ValueError('Archive evidence is missing an exact CE or EE upgrade path.')


PRESERVATION_CHECKS = ('pdfa_2b', 'cms_signature', 'rfc3161_https', 'compliance_retention', 'renewal',
                       'independent_recovery', 'prior_archive_continuity', 'ce_ee_compatibility')
HOSTED_CHECKS = ('tenant_enrollment', 'clock_failure', 'key_rotation_and_revocation', 'retention_and_hold_controls',
                 'primary_site_loss', 'inventory_completeness', 'latest_renewal', 'customer_offline_export')


def verify_preservation_candidate(args, allowed, images, ee):
    if not re.fullmatch(r'3\.13\.0-rc\.[1-9][0-9]*', args.version):
        raise ValueError('The preservation profile is in qualification. Stable publication requires provider, operational and accounting/legal approval.')
    if allowed not in preservation_paths(args.version) or not ee or not args.ee_receipt:
        raise ValueError('Preservation qualification requires the archive predecessor and the signed exact EE pair.')
    receipt = json.loads(Path(args.ee_receipt).read_text())
    if receipt.get('source_sha256') != sha256(args.source) or receipt.get('candidate_images') != images:
        raise ValueError('Preservation qualification must cover the selected source artifact and images.')
    if len(allowed) > 1:
        verify_archive_upgrade(args, allowed, images, ee)
    proof = receipt.get('preservation_qualification', {})
    previous = subprocess.check_output(['git', 'rev-parse', 'refs/tags/v3.12.0^{commit}'], text=True).strip()
    if (proof.get('baseline_commit') != previous or proof.get('profile') != 'gaeld-sealed-package/1.0.0'
            or proof.get('status') != 'passed' or proof.get('qualification_only') is not True
            or not re.fullmatch(r'[a-f0-9]{64}', proof.get('evidence_sha256', ''))):
        raise ValueError('The signed proof profile must identify its exact predecessor and qualification report.')
    if any(proof.get('checks', {}).get(name) is not True for name in PRESERVATION_CHECKS):
        raise ValueError('Preservation qualification checks are incomplete.')


def verify_preservation_acceptance(args, allowed, images, ee):
    if not args.ee_receipt:
        raise ValueError('Stable publication requires a signed first-party acceptance receipt.')
    receipt = json.loads(Path(args.ee_receipt).read_text())
    proof = receipt.get('preservation_acceptance', {})
    if (args.version != '3.13.0' or not isinstance(proof, dict) or proof.get('profile') != 'gaeld-sealed-package/1.0.0'
            or proof.get('provider') != 'gaeld-hosted' or proof.get('qualification_only') is not False
            or proof.get('status') != 'passed'):
        raise ValueError('Stable publication requires Gäld hosted provider acceptance.')

    verify_archive_upgrade(args, allowed, images, ee)
    predecessors = {
        version: json.loads(Path(manifest).read_text())['commit']
        for version, manifest in zip(allowed, args.baseline_manifest, strict=True)
    }
    if proof.get('baseline_commit') != predecessors[allowed[0]] or proof.get('baseline_commits') != predecessors:
        raise ValueError('Preservation acceptance has a different predecessor.')
    rc = proof.get('released_candidate', '')
    if not re.fullmatch(r'3\.13\.0-rc\.[1-9][0-9]*', rc):
        raise ValueError('A published preservation candidate is required.')
    if allowed not in preservation_paths(rc):
        raise ValueError('The published candidate must qualify the same predecessor releases.')
    rc_commit = subprocess.check_output(['git', 'rev-parse', f'refs/tags/v{rc}^{{commit}}'], text=True).strip()
    if rc_commit != args.commit:
        raise ValueError('The published candidate must have the stable source commit.')

    if any(proof.get('checks', {}).get(check) is not True for check in PRESERVATION_CHECKS + HOSTED_CHECKS):
        raise ValueError('First-party preservation acceptance checks are incomplete.')
    digests = [proof.get(key) for key in ('evidence_sha256', 'provider_profile_sha256')]
    digests.extend(proof.get('signoffs', {}).get(role) for role in ('operations', 'accounting', 'legal'))
    if not all(isinstance(value, str) and re.fullmatch(r'[0-9a-f]{64}', value) for value in digests):
        raise ValueError('Acceptance must bind the profile, evidence and all three private sign-offs.')


def main():
    parser = argparse.ArgumentParser()
    for name in ('version', 'commit', 'source', 'app-digest', 'web-digest', 'postgres-digest', 'redis-digest', 'allowed-from', 'provenance', 'sbom', 'output'):
        parser.add_argument('--' + name, required=True)
    parser.add_argument('--compatible-ee-versions', default='[]')
    parser.add_argument('--adoption-receipt')
    parser.add_argument('--baseline-manifest', action='append')
    parser.add_argument('--ee-receipt')
    parser.add_argument('--ee-receipt-signature')
    parser.add_argument('--ee-receipt-key')
    args = parser.parse_args()
    if not re.fullmatch(r'\d+\.\d+\.\d+(?:-rc\.\d+)?', args.version) or not re.fullmatch(r'[0-9a-f]{40}', args.commit):
        raise ValueError('Exact version and source commit required')
    for value in (args.app_digest, args.web_digest, args.postgres_digest, args.redis_digest):
        if not re.fullmatch(r'sha256:[0-9a-f]{64}', value):
            raise ValueError('Every image must use an immutable OCI digest')
    images = {role: repo + '@' + getattr(args, role + '_digest')
              for role, repo in build_image_repositories(args.version).items()}
    allowed = json.loads(args.allowed_from)
    compatible_ee = json.loads(args.compatible_ee_versions)
    if not isinstance(compatible_ee, list) or not all(re.fullmatch(r'\d+\.\d+\.\d+(?:-rc\.\d+)?', item) for item in compatible_ee):
        raise ValueError('EE versions must be exact')
    stage = args.version.split('-')[0]
    if stage == '3.11.0' and args.adoption_receipt:
        verify_installer(args, allowed, images)
        acceptance_name, acceptance_file = 'adoption_acceptance', args.adoption_receipt
    elif stage in ARCHIVE_PREDECESSORS:
        verify_archive_upgrade(args, allowed, images, compatible_ee)
        acceptance_name, acceptance_file = 'archive_upgrade_acceptance', args.ee_receipt
    elif args.version == '3.13.0':
        verify_preservation_acceptance(args, allowed, images, compatible_ee)
        acceptance_name, acceptance_file = 'preservation_acceptance', args.ee_receipt
    elif stage == '3.13.0':
        verify_preservation_candidate(args, allowed, images, compatible_ee)
        acceptance_name, acceptance_file = 'preservation_qualification', args.ee_receipt
    else:
        raise ValueError('A qualified release stage and its matching acceptance evidence are required.')
    if compatible_ee:
        if not all((args.ee_receipt, args.ee_receipt_signature, args.ee_receipt_key)):
            raise ValueError('A signed exact-pair acceptance receipt is required before declaring EE compatibility')
        if sha256(args.ee_receipt_key) != EE_ACCEPTANCE_KEY_SHA256:
            raise ValueError('The EE acceptance key fingerprint differs from the pinned project key.')
        subprocess.run(['openssl', 'pkeyutl', '-verify', '-pubin', '-inkey', args.ee_receipt_key,
                        '-rawin', '-in', args.ee_receipt, '-sigfile', args.ee_receipt_signature], check=True)
        receipt = json.loads(Path(args.ee_receipt).read_text())
        if receipt.get('ce_version') != args.version or receipt.get('ce_commit') != args.commit or receipt.get('status') != 'passed' or receipt.get('boundary_contract') != '1.0.0' or sorted(receipt.get('ee_versions', [])) != sorted(compatible_ee):
            raise ValueError('EE receipt does not prove these exact CE/EE pairs')
    base = f'https://github.com/Scanix/Gaeld/releases/download/v{args.version}/'
    result = {'schema': 1, 'version': args.version, 'commit': args.commit, 'edition': 'ce',
              'boundary_contract': '1.0.0', 'minimum_version': min(allowed, key=version_order), 'allowed_from': allowed,
              'migration_policy': 'forward-only', 'compatible_ee_versions': compatible_ee, 'postgres_major': 16, 'redis_major': 7,
              'images': images,
              'source': {'url': base + Path(args.source).name, 'sha256': sha256(args.source)},
              'provenance': {'url': base + Path(args.provenance).name, 'sha256': sha256(args.provenance)},
              'sbom': {'url': base + Path(args.sbom).name, 'sha256': sha256(args.sbom)},
              acceptance_name: {'url': base + Path(acceptance_file).name, 'sha256': sha256(acceptance_file)}}
    if supports_managed_redis(args.version):
        result['redis_distribution'] = 'gaeld'
    if supports_managed_postgres(args.version):
        result['postgres_distribution'] = 'gaeld'
    if compatible_ee:
        result['ee_acceptance'] = {'url': base + Path(args.ee_receipt).name, 'sha256': sha256(args.ee_receipt)}
    Path(args.output).write_text(json.dumps(result, sort_keys=True, indent=2) + '\n')


if __name__ == '__main__':
    main()
