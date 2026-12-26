import importlib.util
import io
import json
import os
from pathlib import Path
import shutil
import socket
import subprocess
import sys
import tarfile
import tempfile
import unittest
from unittest.mock import patch

from age_fixture import generate_age_identity

MODULE = Path(__file__).resolve().parents[2] / 'scripts/distribution/manage.py'
spec = importlib.util.spec_from_file_location('manager', MODULE)
manager = importlib.util.module_from_spec(spec)
spec.loader.exec_module(manager)


class ManagerTest(unittest.TestCase):
    def setUp(self):
        self.temporary = tempfile.TemporaryDirectory()
        self.addCleanup(self.temporary.cleanup)
        self.root = Path(self.temporary.name)
        self.installation = manager.Installation(self.root)
        self.installation.meta.mkdir()
        self.installation.shared.mkdir()
        (self.installation.shared / '.env').write_text('APP_KEY=base64:' + 'A' * 43 + '=\nDB_DATABASE=test\nDB_USERNAME=test\nDB_PASSWORD=test\nDB_HOST=localhost\n')
        (self.installation.shared / 'storage/app').mkdir(parents=True)
        (self.installation.shared / 'storage/app/invoice.pdf').write_bytes(b'%PDF preserved original')
        self.installation.state = {'mode': 'native', 'version': '3.9.0', 'status': 'ready',
                                   'backup_recipient': 'age1' + 'a' * 58, 'ee_version': None}
        self.operations = []

    def test_docker_settings_migrate_old_password_and_use_the_shared_credential(self):
        self.installation.state.update(mode='docker', project='gaeld-security-fixture')
        release = self.release(self.installation.state['version'])
        canonical = "fixture $ amount # literal=ok"
        environment = self.installation.shared / '.env'
        manager.write_private_file(environment, ("DB_PASSWORD='" + canonical + "'\n").encode())
        self.installation.configure_runtime(release)
        settings = self.installation.meta / 'compose.env'
        metadata = settings.read_bytes()
        self.assertNotIn(b'DB_PASSWORD', metadata)
        settings.write_bytes(metadata + b'DB_PASSWORD=previous-fixture-value\n')
        with self.installation.lock(), patch.dict(os.environ, {'DB_PASSWORD': 'unrelated-shell-fixture'}):
            self.assertEqual(metadata, settings.read_bytes())
            self.assertEqual(0o600, settings.stat().st_mode & 0o777)
            self.installation.runner = lambda args, **kwargs: (args, kwargs)
            command, options = self.installation.compose('ps')
            self.assertEqual(canonical, options['env']['DB_PASSWORD'])
            self.assertNotIn(canonical, ' '.join(command))
        with self.installation.lock():
            self.assertEqual(metadata, settings.read_bytes())

    def test_manager_and_adoption_diagnostics_remove_credentials_before_storage(self):
        legacy = self.root / 'legacy-env'
        legacy.write_text('DB_PASSWORD="legacy = # value"\n')
        current = self.installation.shared / '.env'
        current.write_text('DB_PASSWORD=managed-fixture\nAPP_KEY=fixture-key\n')
        failure = manager.OperationError('Failed', 'db: legacy = # value / managed-fixture / fixture-key')
        manager.record_diagnostics(self.installation, failure, legacy)
        log = self.installation.meta / 'last-error.log'
        self.assertEqual('db: [redacted] / [redacted] / [redacted]', log.read_text())
        self.assertEqual(0o600, log.stat().st_mode & 0o777)

    def test_private_settings_are_owner_only_before_the_first_byte(self):
        path = self.installation.shared / 'permissions-test'
        descriptor_open = os.fdopen
        modes = []
        def observe(fd, mode):
            modes.append(os.fstat(fd).st_mode & 0o777)
            return descriptor_open(fd, mode)
        original_mask = os.umask(0)
        try:
            with patch.object(manager.os, 'fdopen', side_effect=observe):
                manager.write_private_file(path, b'first')
                path.chmod(0o644)
                manager.write_private_file(path, b'second')
        finally:
            os.umask(original_mask)
        self.assertEqual([0o600, 0o600], modes)
        self.assertEqual(0o600, path.stat().st_mode & 0o777)
        self.assertEqual(b'second', path.read_bytes())

    def test_credential_supplied_to_subprocess_is_redacted_in_diagnostics(self):
        credential = 'example # = $ ()'
        script = "import os,sys; print('database: ' + os.environ['DB_PASSWORD'], file=sys.stderr); sys.exit(2)"
        with self.assertRaises(manager.OperationError) as observed:
            manager.run([sys.executable, '-c', script], env={'DB_PASSWORD': credential}, capture=True)
        self.assertNotIn(credential, str(observed.exception))
        self.assertEqual('database: [redacted]\n', observed.exception.diagnostics)

    def release(self, version='3.10.0'):
        return {'schema': 1, 'version': version, 'commit': 'a' * 40, 'edition': 'ce',
                'minimum_version': '3.8.28', 'allowed_from': ['3.8.28', '3.9.0'], 'boundary_contract': '1.0.0', 'migration_policy': 'forward-only', 'postgres_major': 16, 'redis_major': 7,
                'compatible_ee_versions': [], 'images': {'app': 'ghcr.io/scanix/gaeld@sha256:' + 'a' * 64,
                                                       'web': 'ghcr.io/scanix/gaeld-web@sha256:' + 'b' * 64,
                                                       'postgres': 'docker.io/library/postgres@sha256:' + 'c' * 64,
                                                       'redis': 'docker.io/library/redis@sha256:' + 'd' * 64},
                'source': {'url': 'https://example.test/source.tar.gz', 'sha256': 'c' * 64},
                'provenance': {'url': 'https://example.test/provenance.json', 'sha256': 'd' * 64},
                'sbom': {'url': 'https://example.test/sbom.json', 'sha256': 'e' * 64}}

    def test_rejects_floating_targets(self):
        for target in ['latest', 'stable', 'v3.9.0', '../3.9.0', '3.9', '3.9.0;id']:
            with self.subTest(target=target), self.assertRaises(manager.OperationError):
                manager.version(target)

    def test_release_candidates_can_progress_to_the_stable_release(self):
        self.assertLess(manager.version('3.9.0-rc.1'), manager.version('3.9.0-rc.2'))
        self.assertLess(manager.version('3.9.0-rc.2'), manager.version('3.9.0'))

    def test_rejects_archive_traversal_links_and_duplicate_paths(self):
        for kind in ['path', 'link', 'duplicate']:
            archive = self.root / (kind + '.tar')
            with tarfile.open(archive, 'w') as tar:
                entry = tarfile.TarInfo('../escape' if kind == 'path' else 'file')
                if kind == 'link':
                    entry.type = tarfile.SYMTYPE
                    entry.linkname = '/etc/passwd'
                tar.addfile(entry)
                if kind == 'duplicate':
                    tar.addfile(entry)
            with self.subTest(kind=kind), self.assertRaises(manager.OperationError):
                manager.extract_tar(archive, self.root / 'extracted')
        self.assertFalse((self.root.parent / 'escape').exists())

    def test_rejects_concurrent_operations(self):
        with self.installation.lock():
            other = manager.Installation(self.root)
            with self.assertRaises(manager.OperationError), other.lock():
                self.fail('Second operator acquired the lock')

    def test_rehearsal_policy_is_explicit_and_pinned_for_recovery(self):
        policy = {'schema': 1, 'channel': 'rehearsal', 'release_origin': 'https://localhost:4443',
                  'release_key_sha256': 'a' * 64,
                  'images': {role: 'registry.gaeld.test:5000/' + role for role in manager.OFFICIAL_IMAGES}}
        path = self.root / 'operator-policy.json'
        manager.write_json(path, policy)
        self.assertIsNone(self.installation.release_policy())
        self.installation.policy_path = path
        self.assertEqual(policy, self.installation.release_policy())
        # Operators may pass the same original file on resume. Preserve its bytes,
        # including formatting/newlines, instead of pinning a rewritten document.
        path.write_text(json.dumps(policy) + '\n')
        self.installation.pin_release_policy()
        self.assertEqual(path.read_bytes(), (self.installation.meta / 'distribution-policy.json').read_bytes())
        self.installation.policy_path = path
        self.assertEqual(policy, self.installation.release_policy())
        policy['images']['app'] = 'another.test/app'
        manager.write_json(path, policy)
        with self.assertRaisesRegex(manager.OperationError, 'policy changed'):
            self.installation.release_policy()

    def test_rehearsal_origin_is_enforced_before_network_io(self):
        with patch.object(manager.urllib.request, 'urlopen') as request:
            with self.assertRaisesRegex(manager.OperationError, 'origin'):
                manager.download('https://other.test/release.json', self.root / 'out', 'https://localhost:4443')
            request.assert_not_called()

    @unittest.skipUnless(shutil.which('openssl'), 'OpenSSL is required')
    def test_real_signature_does_not_override_registry_role_or_test_channel(self):
        private = self.root / 'private.pem'
        public = self.root / 'release.pub'
        subprocess.run(['openssl', 'genpkey', '-algorithm', 'ED25519', '-out', str(private)], check=True, capture_output=True)
        subprocess.run(['openssl', 'pkey', '-in', str(private), '-pubout', '-out', str(public)], check=True, capture_output=True)
        release = self.release('3.9.0-rc.1')
        def sign():
            manager.write_json(self.root / 'release.json', release)
            subprocess.run(['openssl', 'pkeyutl', '-sign', '-inkey', str(private), '-rawin', '-in',
                            str(self.root / 'release.json'), '-out', str(self.root / 'release.json.sig')], check=True)
        release['images']['app'] = release['images']['web']
        sign()
        with patch.object(manager, 'RELEASE_KEY_SHA256', manager.digest(public)):
            with self.assertRaisesRegex(manager.OperationError, 'trust policy'):
                manager.verify_release(self.root, release['version'], public)
        policy = {'schema': 1, 'channel': 'rehearsal', 'release_origin': 'https://localhost:4443',
                  'release_key_sha256': manager.digest(public),
                  'images': {role: 'registry.gaeld.test:5000/' + role for role in manager.OFFICIAL_IMAGES}}
        release['images'] = {role: repository + '@sha256:' + 'a' * 64 for role, repository in policy['images'].items()}
        release['channel'] = 'rehearsal'
        sign()
        with self.assertRaisesRegex(manager.OperationError, 'independently supplied'):
            manager.verify_release(self.root, release['version'], public)
        self.assertEqual(release, manager.verify_release(self.root, release['version'], public, policy))
        policy['release_key_sha256'] = 'b' * 64
        with self.assertRaisesRegex(manager.OperationError, 'test key'):
            manager.verify_release(self.root, release['version'], public, policy)

    @unittest.skipUnless(shutil.which('openssl'), 'OpenSSL is required')
    def test_redis_transition_preserves_signed_predecessors_and_operator_repositories(self):
        private = self.root / 'signing.key'
        public = self.root / 'signing.pub'
        subprocess.run(['openssl', 'genpkey', '-algorithm', 'ED25519', '-out', private], check=True, capture_output=True)
        subprocess.run(['openssl', 'pkey', '-in', private, '-pubout', '-out', public], check=True, capture_output=True)
        def verify(release, policy=None):
            manager.write_json(self.root / 'release.json', release)
            subprocess.run(['openssl', 'pkeyutl', '-sign', '-inkey', private, '-rawin', '-in', self.root / 'release.json',
                            '-out', self.root / 'release.json.sig'], check=True, capture_output=True)
            return manager.verify_release(self.root, release['version'], public, policy)

        historical = self.release('3.12.0')
        current = self.release('3.12.1-rc.4')
        fingerprint = '@sha256:' + 'd' * 64
        current['images']['redis'] = manager.MANAGED_REDIS_REPOSITORY + fingerprint
        with patch.object(manager, 'RELEASE_KEY_SHA256', manager.digest(public)):
            self.assertEqual(historical, verify(historical))
            with self.assertRaisesRegex(manager.OperationError, 'trust policy'):
                verify(current)
            current['redis_distribution'] = 'gaeld'
            self.assertEqual(current, verify(current))
            historical['redis_distribution'] = 'gaeld'
            with self.assertRaisesRegex(manager.OperationError, 'Unsupported Redis'):
                verify(historical)
            current['images']['redis'] = 'other.test/redis' + fingerprint
            with self.assertRaisesRegex(manager.OperationError, 'trust policy'):
                verify(current)

        policy = {'schema': 1, 'channel': 'rehearsal', 'release_origin': 'https://example.test',
                  'release_key_sha256': manager.digest(public), 'images': dict(manager.OFFICIAL_IMAGES)}
        current['channel'] = 'rehearsal'
        with self.assertRaisesRegex(manager.OperationError, 'must pin'):
            verify(current, policy)
        policy['managed_redis_repository'] = 'local.test/gaeld-redis'
        manager.write_json(self.root / 'policy.json', policy)
        self.assertEqual(policy, manager.distribution_policy(self.root / 'policy.json'))
        current['images']['redis'] = policy['managed_redis_repository'] + fingerprint
        self.assertEqual(current, verify(current, policy))
        historical.pop('redis_distribution')
        historical['channel'] = 'rehearsal'
        self.assertEqual(historical, verify(historical, policy))
        policy['managed_redis_repository'] = policy['images']['web']
        manager.write_json(self.root / 'policy.json', policy)
        with self.assertRaisesRegex(manager.OperationError, 'distinct'):
            manager.distribution_policy(self.root / 'policy.json')

    def test_signed_postgres_transition_uses_the_enrolled_repository_and_keeps_prior_manifests_valid(self):
        private = self.root / 'signing.key'
        public = self.root / 'signing.pub'
        subprocess.run(['openssl', 'genpkey', '-algorithm', 'ED25519', '-out', private], check=True, capture_output=True)
        subprocess.run(['openssl', 'pkey', '-in', private, '-pubout', '-out', public], check=True, capture_output=True)
        def verify(release, policy=None):
            manager.write_json(self.root / 'release.json', release)
            subprocess.run(['openssl', 'pkeyutl', '-sign', '-inkey', private, '-rawin', '-in', self.root / 'release.json',
                            '-out', self.root / 'release.json.sig'], check=True, capture_output=True)
            return manager.verify_release(self.root, release['version'], public, policy)

        release = self.release('3.12.2-rc.2')
        suffix = '@sha256:' + 'b' * 64
        with patch.object(manager, 'RELEASE_KEY_SHA256', manager.digest(public)):
            for name in ('3.11.0', '3.12.0', '3.12.1', '3.12.2-rc.1', '3.13.0-rc.12'):
                old = self.release(name)
                self.assertEqual(verify(old), old)
                old['postgres_distribution'] = 'gaeld'
                with self.assertRaisesRegex(manager.OperationError, 'Unsupported PostgreSQL'):
                    verify(old)
            for name in ('3.12.2-rc.2', '3.12.4', '3.12.5', '3.13.0-rc.13', '3.13.0-rc.19', '3.13.0-rc.20', '3.13.0', '3.14.0-rc.1', '3.14.0'):
                with self.subTest(name=name):
                    managed = self.release(name)
                    with self.assertRaisesRegex(manager.OperationError, 'requires the managed PostgreSQL'):
                        verify(managed)
                    managed['postgres_distribution'] = 'gaeld'
                    with self.assertRaisesRegex(manager.OperationError, 'trust policy'):
                        verify(managed)
                    managed['images']['postgres'] = manager.MANAGED_POSTGRES_REPOSITORY + suffix
                    self.assertEqual(verify(managed), managed)

        release['postgres_distribution'] = 'gaeld'

        policy = {'schema': 1, 'channel': 'rehearsal', 'release_origin': 'https://example.test',
                  'release_key_sha256': manager.digest(public), 'images': dict(manager.OFFICIAL_IMAGES)}
        release['channel'] = 'rehearsal'
        with self.assertRaisesRegex(manager.OperationError, 'must pin'):
            verify(release, policy)
        policy['managed_postgres_repository'] = 'local.test/postgres'
        release['images']['postgres'] = policy['managed_postgres_repository'] + suffix
        self.assertEqual(verify(release, policy), release)
        policy['managed_redis_repository'] = policy['managed_postgres_repository']
        manager.write_json(self.root / 'policy.json', policy)
        with self.assertRaisesRegex(manager.OperationError, 'distinct'):
            manager.distribution_policy(self.root / 'policy.json')

    def test_rejects_insecure_download_without_request(self):
        with patch.object(manager.urllib.request, 'urlopen') as request:
            with self.assertRaises(manager.OperationError):
                manager.download('http://example.test/release.json', self.root / 'out')
            request.assert_not_called()

    @unittest.skipUnless(shutil.which('openssl'), 'OpenSSL is required')
    def test_actual_ed25519_signature_checks_manifest_version_and_tampering(self):
        private = self.root / 'private.pem'
        public = self.root / 'release.pub'
        subprocess.run(['openssl', 'genpkey', '-algorithm', 'ED25519', '-out', str(private)], check=True, capture_output=True)
        subprocess.run(['openssl', 'pkey', '-in', str(private), '-pubout', '-out', str(public)], check=True, capture_output=True)
        manager.write_json(self.root / 'release.json', self.release())
        subprocess.run(['openssl', 'pkeyutl', '-sign', '-inkey', str(private), '-rawin', '-in',
                        str(self.root / 'release.json'), '-out', str(self.root / 'release.json.sig')], check=True)
        with self.assertRaisesRegex(manager.OperationError, 'fingerprint'):
            manager.verify_release(self.root, '3.10.0', public)
        with patch.object(manager, 'RELEASE_KEY_SHA256', manager.digest(public)):
            self.assertEqual('3.10.0', manager.verify_release(self.root, '3.10.0', public)['version'])
            with self.assertRaises(manager.OperationError):
                manager.verify_release(self.root, '3.11.0', public)
            (self.root / 'release.json').write_text(json.dumps(self.release('3.11.0')))
            with self.assertRaises(manager.OperationError):
                manager.verify_release(self.root, '3.11.0', public)

    def instrument_update(self, fail=None):
        self.installation.verify_source_tree = lambda: None
        def step(name, result=None):
            def execute(*args, **kwargs):
                self.operations.append(name)
                if name == fail:
                    raise manager.OperationError('Injected ' + name + ' failure')
                return result
            return execute
        self.installation.stage = step('verify', self.release())
        self.installation.stop_writers = step('drain')
        self.installation.backup_stopped = step('backup', {'path': 'encrypted.age'})
        self.installation.configure_runtime = step('configure')
        self.installation.fix_permissions = step('permissions')
        self.installation.migrate = step('migrate')
        self.installation.activate = step('activate')
        self.installation.start = step('start')
        self.installation.stop_runtime = step('stop')

    def test_update_requires_backup_before_migration_and_preserves_key(self):
        before = (self.installation.shared / '.env').read_bytes()
        self.instrument_update()
        self.installation.update('3.10.0', 'https://example.test', 'trust.pub')
        self.assertLess(self.operations.index('backup'), self.operations.index('migrate'))
        self.assertLess(self.operations.index('drain'), self.operations.index('backup'))
        self.assertEqual('ready', manager.read_json(self.installation.meta / 'state.json')['status'])
        self.assertEqual('3.10.0', self.installation.state['version'])
        self.assertEqual(before, (self.installation.shared / '.env').read_bytes())

    def test_backup_failure_never_migrates_or_reopens_application(self):
        self.instrument_update(fail='backup')
        with self.assertRaises(manager.OperationError):
            self.installation.update('3.10.0', 'https://example.test', 'trust.pub')
        self.assertNotIn('migrate', self.operations)
        self.assertNotIn('start', self.operations)
        self.assertEqual('stop', self.operations[-1])
        self.assertEqual('failed', self.installation.state['status'])
        self.assertEqual('3.9.0', self.installation.state['version'])

    def test_failed_migration_is_recorded_and_never_automatically_rolled_back(self):
        self.instrument_update(fail='migrate')
        with self.assertRaises(manager.OperationError):
            self.installation.update('3.10.0', 'https://example.test', 'trust.pub')
        self.assertNotIn('activate', self.operations)
        self.assertNotIn('start', self.operations)
        self.assertEqual('3.10.0', self.installation.state['target'])
        with self.assertRaises(manager.OperationError):
            self.installation.resume()

    def test_health_failure_stops_all_services(self):
        self.instrument_update(fail='start')
        with self.assertRaises(manager.OperationError):
            self.installation.update('3.10.0', 'https://example.test', 'trust.pub')
        self.assertEqual('stop', self.operations[-1])
        self.assertEqual('failed', self.installation.state['status'])

    def test_backup_failure_resume_starts_services_before_health_checks(self):
        self.installation.state['status'] = 'failed'
        with patch.object(self.installation, 'start') as start, patch.object(self.installation, 'artisan') as artisan:
            self.installation.resume()
            start.assert_called_once_with()
            artisan.assert_not_called()
        self.assertEqual('ready', self.installation.state['status'])

    def test_resume_health_failure_keeps_the_installation_stopped(self):
        self.installation.state['status'] = 'failed'
        with patch.object(self.installation, 'start', side_effect=manager.OperationError('Unhealthy')), patch.object(self.installation, 'stop_runtime') as stop:
            with self.assertRaises(manager.OperationError):
                self.installation.resume()
            stop.assert_called_once_with()
        self.assertEqual('failed', self.installation.state['status'])

    def test_ce_migrations_do_not_require_an_absent_ee_plugin(self):
        with patch.object(self.installation, 'artisan') as artisan:
            self.installation.migrate('3.9.0-rc.1')
        self.assertEqual(('migrate', '--force', '--no-interaction'), artisan.call_args_list[0].args)
        self.assertFalse(any(call.args[0] == 'edition:verify' for call in artisan.call_args_list))

    def test_ee_migration_verifies_the_exact_pair_before_touching_the_database(self):
        self.installation.state['ee_version'] = '2.9.31'
        with patch.object(self.installation, 'artisan', side_effect=manager.OperationError('Pair rejected')) as artisan:
            with self.assertRaises(manager.OperationError):
                self.installation.migrate('3.9.0-rc.1')
        artisan.assert_called_once_with('edition:verify', '--ee-version=2.9.31', target='3.9.0-rc.1')

    def test_ce_migration_refuses_an_enabled_private_plugin_configuration(self):
        with (self.installation.shared / '.env').open('a') as environment:
            environment.write('PLUGINS_ENABLED=true\n')
        with patch.object(self.installation, 'artisan') as artisan:
            with self.assertRaisesRegex(manager.OperationError, 'PLUGINS_ENABLED'):
                self.installation.migrate('3.9.0-rc.1')
        artisan.assert_not_called()

    def test_restore_never_connects_to_system_or_template_databases(self):
        for name in ('postgres', 'template0', 'template1'):
            (self.installation.shared / '.env').write_text('DB_DATABASE=' + name + '\nDB_USERNAME=test\nDB_PASSWORD=test\nDB_HOST=localhost\n')
            with self.subTest(database=name), patch.object(self.installation, 'runner') as runner:
                with self.assertRaisesRegex(manager.OperationError, 'system or template'):
                    self.installation.postgres('psql')
                runner.assert_not_called()

    def test_native_restart_renders_the_same_private_socket_for_new_and_restored_legacy_releases(self):
        templates = MODULE.parents[2] / 'docker/production'
        expected_fpm = (templates / 'fpm.conf').read_text()
        expected_nginx = (templates / 'nginx-native.conf').read_text()
        private_listener = 'listen = /run/gaeld-fpm.sock\nlisten.owner = www-data\nlisten.group = www-data\nlisten.mode = 0600'
        self.assertIn(private_listener, expected_fpm)
        self.assertIn('fastcgi_pass unix:/run/gaeld-fpm.sock;', expected_nginx)
        self.installation.state['port'] = 18281
        with patch.object(self.installation, 'preflight_native_services'):
            for target in ('3.12.1', '3.11.0'):
                with self.subTest(target=target):
                    directory = self.installation.release_dir(target) / 'docker/production'
                    directory.mkdir(parents=True)
                    fpm, nginx = expected_fpm, expected_nginx
                    if target == '3.11.0':
                        fpm = fpm.replace(private_listener, 'listen = 127.0.0.1:9074')
                        nginx = nginx.replace('unix:/run/gaeld-fpm.sock', '127.0.0.1:9074')
                    (directory / 'fpm.conf').write_text(fpm)
                    (directory / 'nginx-native.conf').write_text(nginx)
                    inventory = self.installation.source_inventory(self.installation.release_dir(target))
                    manager.write_json(self.installation.meta / 'releases' / (target + '.files.json'), inventory)
                    self.installation.configure_native_web(target)
                    self.assertEqual(expected_fpm.replace('@ROOT@', str(self.installation.root)), (self.installation.meta / 'fpm.conf').read_text())
                    self.assertEqual(expected_nginx.replace('@ROOT@', str(self.installation.root)).replace('@PORT@', '18281'),
                                     (self.installation.meta / 'nginx-native.conf').read_text())
                    (directory / 'nginx-native.conf').write_text('modified')
                    with self.assertRaisesRegex(manager.OperationError, 'differs from the verified release'):
                        self.installation.configure_native_web(target)

    def test_native_socket_health_checks_type_owner_and_permissions(self):
        import pwd
        from types import SimpleNamespace
        path = self.root / 'fpm.sock'
        with socket.socket(socket.AF_UNIX) as listener, patch.object(manager, 'Path', return_value=path), \
                patch.object(pwd, 'getpwnam', return_value=SimpleNamespace(pw_uid=os.getuid())):
            with self.assertRaisesRegex(manager.OperationError, 'missing'):
                self.installation.verify_native_socket()
            path.touch(mode=0o600)
            with self.assertRaisesRegex(manager.OperationError, 'mode 0600'):
                self.installation.verify_native_socket()
            path.unlink()
            listener.bind(str(path))
            path.chmod(0o600)
            self.installation.verify_native_socket()
            path.chmod(0o660)
            with self.assertRaisesRegex(manager.OperationError, 'mode 0600'):
                self.installation.verify_native_socket()
            path.chmod(0o600)
            with patch.object(pwd, 'getpwnam', return_value=SimpleNamespace(pw_uid=os.getuid()+1)):
                with self.assertRaisesRegex(manager.OperationError, 'owned by www-data'):
                    self.installation.verify_native_socket()

    def test_native_empty_host_accepts_explicit_not_found_with_exit_one(self):
        completed = subprocess.CompletedProcess([], 1, stdout='LoadState=not-found\nFragmentPath=\nDropInPaths=\n', stderr='')
        with patch.object(manager.subprocess, 'run', return_value=completed) as process:
            self.installation.preflight_native_services()
            self.assertEqual(4, process.call_count)

    def test_restore_refuses_when_writers_are_not_stopped(self):
        with patch.object(self.installation, 'postgres') as postgres:
            with self.assertRaisesRegex(manager.OperationError, 'Stop all writers'):
                self.installation.database('pg_restore', archive=self.root / 'dump')
            postgres.assert_not_called()

    def test_native_install_refuses_foreign_units_before_secrets_or_source_changes(self):
        fresh = manager.Installation(self.root / 'new-installation')
        unit = self.root / 'foreign.service'
        unit.write_text('WorkingDirectory=/srv/other-gaeld/current\n')
        fresh.runner = lambda *args, **kwargs: 'LoadState=loaded\nFragmentPath=' + str(unit) + '\nDropInPaths=\n'
        with patch.object(manager.platform, 'system', return_value='Linux'), patch.object(manager.os, 'geteuid', return_value=0):
            with self.assertRaisesRegex(manager.OperationError, 'another installation'):
                fresh.install('3.9.0-rc.2', 'https://example.test', '', 'native', '', 'http://localhost:8080', 8080)
        self.assertFalse(fresh.meta.exists())
        self.assertFalse(fresh.state)

    def test_native_cli_collision_is_checked_before_prompt_or_temporary_secret(self):
        with patch.object(manager.sys, 'argv', ['gaeld', 'install', '--mode', 'native', '--root', str(self.root / 'new')]), \
             patch.object(manager.platform, 'system', return_value='Linux'), patch.object(manager.os, 'geteuid', return_value=0), \
             patch.object(manager.Installation, 'preflight_native_services', side_effect=manager.OperationError('Foreign service')), \
             patch('builtins.input') as prompt, patch.object(manager.tempfile, 'mkstemp') as secret:
            self.assertEqual(1, manager.main())
            prompt.assert_not_called()
            secret.assert_not_called()
        self.assertFalse((self.root / 'new').exists())

    def test_native_preflight_accepts_only_attributable_units_without_overrides(self):
        def existing_unit(command, **kwargs):
            name = command[2].split('.')[0]
            unit = self.root / (name + '.service')
            service = name.removeprefix('gaeld-')
            lines = {'fpm': 'ExecStart=/usr/sbin/php-fpm8.4 --fpm-config ' + str(self.installation.root) + '/.gaeld/fpm.conf --nodaemonize',
                     'web': 'ExecStart=/usr/sbin/nginx -c ' + str(self.installation.root) + '/.gaeld/nginx-native.conf',
                     'horizon': 'WorkingDirectory=' + str(self.installation.root) + '/current',
                     'scheduler': 'WorkingDirectory=' + str(self.installation.root) + '/current'}
            unit.write_text(lines[service] + '\n')
            return 'LoadState=loaded\nFragmentPath=' + str(unit) + '\nDropInPaths=\n'
        self.installation.runner = existing_unit
        self.installation.preflight_native_services()
        self.installation.runner = lambda command, **kwargs: existing_unit(command, **kwargs) + 'DropInPaths=/etc/systemd/system/foreign.conf\n'
        with self.assertRaises(manager.OperationError):
            self.installation.preflight_native_services()

    def test_restore_requires_explicit_confirmation_before_any_io(self):
        with self.assertRaises(manager.OperationError):
            self.installation.restore(self.root / 'missing', self.root / 'missing-key', False)
        self.assertEqual('ready', self.installation.state['status'])

    def test_restore_preview_and_confirmation_are_mutually_exclusive(self):
        with self.assertRaisesRegex(manager.OperationError, 'Choose either'):
            self.installation.restore(self.root / 'missing', self.root / 'missing-key', True, preview=True)
        self.assertEqual('ready', self.installation.state['status'])

    def test_restore_pins_ciphertext_before_validation_or_stopping_writers(self):
        selected = self.root / 'selected.age'
        selected.write_bytes(b'wrong recovery point')
        with patch.object(self.installation, 'verify_backup') as verify, \
                patch.object(self.installation, 'stop_writers') as stop:
            with self.assertRaisesRegex(manager.OperationError, 'SHA-256'):
                self.installation.restore(selected, self.root / 'identity', True, expected_sha256='e' * 64)
            verify.assert_not_called()
            stop.assert_not_called()
        self.assertEqual('ready', self.installation.state['status'])

    def test_restore_verifies_destination_safety_backup_with_its_own_key(self):
        source = self.root.parent / (self.root.name + '-source.key')
        target = self.root.parent / (self.root.name + '-target.key')
        for key in (source, target):
            key.touch()
            self.addCleanup(key.unlink, missing_ok=True)
        self.installation.state['recovery_identity'] = str(target)
        self.installation.identity_file = source
        target_recipient = self.installation.state['backup_recipient']
        self.installation.runner = lambda args, **kwargs: target_recipient if Path(args[-1]) == target.resolve() else 'other'
        with patch.object(self.installation, 'verify_backup', return_value=({'version': '3.9.0'}, self.root)), \
                patch.object(manager, 'verify_release', return_value=self.release('3.9.0')), \
                patch.object(self.installation, 'stop_writers') as stop, \
                patch.object(self.installation, 'backup_stopped', side_effect=manager.OperationError('test stop')) as backup, \
                patch.object(self.installation, 'stop_runtime') as closed:
            target.unlink()
            with self.assertRaisesRegex(manager.OperationError, 'destination recovery identity'):
                self.installation.restore(self.root / 'backup.age', source, True)
            stop.assert_not_called()
            backup.assert_not_called()
            target.touch()
            with self.assertRaisesRegex(manager.OperationError, 'test stop'):
                self.installation.restore(self.root / 'backup.age', source, True)
            backup.assert_called_once_with(identity=target.resolve())
            self.installation.state = manager.read_json(self.installation.meta / 'state.json')
            self.assertEqual('restore-failed', self.installation.state['status'])
            self.assertTrue(self.installation.state['safety_backup_pending'])
            closed.assert_called_once_with()
            with self.assertRaisesRegex(manager.OperationError, 'test stop'):
                self.installation.restore(self.root / 'backup.age', source, True)
            self.assertEqual(2, backup.call_count)
            backup.assert_called_with(identity=target.resolve())

    def test_local_source_edits_block_updates_without_touching_data(self):
        directory = self.installation.release_dir()
        directory.mkdir(parents=True)
        source = directory / 'artisan'
        source.write_text('original')
        manager.write_json(self.installation.meta / 'releases/3.9.0.files.json', self.installation.source_inventory(directory))
        self.installation.verify_source_tree()
        source.write_text('local modification')
        with self.assertRaises(manager.OperationError):
            self.installation.update('3.10.0', 'https://example.test', 'trust.pub')
        self.assertEqual('ready', self.installation.state['status'])

    def test_failed_database_restore_never_activates_or_reopens_services(self):
        self.installation.state['status'] = 'failed'
        self.installation.verify_backup = lambda *args: ({'version': '3.9.0', 'ee_version': None}, self.root)
        self.installation.stop_runtime = lambda: self.operations.append('stop')
        self.installation.activate = lambda target: self.operations.append('activate')
        self.installation.start = lambda target: self.operations.append('start')
        def fail_database(*args, **kwargs):
            raise manager.OperationError('Injected pg_restore failure')
        self.installation.database = fail_database
        before = (self.installation.shared / '.env').read_bytes()
        with patch.object(manager, 'verify_release', return_value=self.release('3.9.0')):
            with self.assertRaises(manager.OperationError):
                self.installation.restore(self.root / 'backup.age', self.root / 'identity', True)
        self.assertEqual(['stop', 'stop'], self.operations)
        self.assertEqual('restore-failed', self.installation.state['status'])
        self.assertEqual(before, (self.installation.shared / '.env').read_bytes())

    def test_only_a_single_native_age_backup_recipient_is_accepted(self):
        classic = 'age1' + 'a' * 58
        hybrid = 'age1pq1' + 'q' * 1952
        for recipient in (classic, hybrid):
            self.assertTrue(manager.valid_backup_recipient(recipient))
            for bad in (recipient[:-1], recipient + 'x', recipient + '\n', recipient + '\n' + classic):
                self.assertFalse(manager.valid_backup_recipient(bad))
        for bad in (None, '', 'age1pq1' + 'q' * 55, 'age1plugin1' + 'q' * 1948, 'ssh-ed25519 AAAA'):
            self.assertFalse(manager.valid_backup_recipient(bad))

    def test_backup_rejects_truncated_hybrid_recipients_before_writing_files(self):
        self.installation.state.update(status='stopped', backup_recipient='age1pq1' + 'a' * 1900)
        with self.assertRaisesRegex(manager.OperationError, 'native age recipient'):
            self.installation.backup_stopped()
        self.assertFalse((self.root / 'backups').exists())

    def recovery_key(self, name):
        identity = self.root.parent / (self.root.name + '-' + name + '.agekey')
        self.addCleanup(identity.unlink, missing_ok=True)
        generate_age_identity(identity)
        return identity, manager.run(['age-keygen', '-y', str(identity)], capture=True).strip()

    @unittest.skipUnless(shutil.which('age') and shutil.which('age-keygen'), 'age is required for real encryption round-trip')
    def test_restore_keeps_the_destinations_independently_encrypted_backup(self):
        source, source_recipient = self.recovery_key('source')
        destination, destination_recipient = self.recovery_key('destination')
        install = self.installation
        install.state.update(status='stopped', backup_recipient=source_recipient)
        install.identity_file = source
        install.artisan = lambda *args, **kwargs: json.dumps({'schema': 1, 'connections': {}})
        install.database = lambda command, output=None, **kwargs: output.write(b'PGDMP source')
        archive = Path(install.backup_stopped()['path'])
        document = install.shared / 'storage/app/invoice.pdf'
        document.write_bytes(b'%PDF destination')
        install.save('ready', backup_recipient=destination_recipient, recovery_identity=str(destination))

        def database(command, output=None, archive=None):
            self.operations.append(command)
            if command == 'pg_dump':
                output.write(b'PGDMP destination')
            else:
                self.assertFalse(install.state['safety_backup_pending'])
                self.assertEqual(b'PGDMP source', archive.read_bytes())
                self.assertTrue(Path(install.state['backup']['path']).is_file())

        install.database = database
        with patch.object(manager, 'verify_release', return_value=self.release('3.9.0')), \
                patch.object(install, 'stop_writers', side_effect=lambda: install.save('stopped')), \
                patch.object(install, 'stop_runtime'), patch.object(install, 'configure_runtime'), \
                patch.object(install, 'fix_permissions'), patch.object(install, 'activate'), patch.object(install, 'start'):
            install.restore(archive, source, True)
        self.assertEqual(['pg_dump', 'pg_restore'], self.operations)
        self.assertEqual('ready', install.state['status'])
        self.assertEqual(b'%PDF preserved original', document.read_bytes())
        safety = Path(install.state['backup']['path'])
        self.assertNotEqual(archive, safety)
        verify = self.root / 'verify-safety'
        verify.mkdir()
        _, content = install.verify_backup(safety, destination, verify)
        self.assertEqual(b'PGDMP destination', (content / 'database.dump').read_bytes())
        self.assertEqual(b'%PDF destination', (content / 'files/invoice.pdf').read_bytes())
        with self.assertRaises(manager.OperationError):
            install.verify_backup(safety, source, self.root)
        install.state['recovery_identity'] = str(self.root / 'missing')
        self.assertEqual(destination.resolve(), install.safety_backup_identity(destination))

    @unittest.skipUnless(shutil.which('age') and shutil.which('age-keygen'), 'age is required for real encryption round-trip')
    def test_real_encrypted_backup_restores_manifest_database_and_documents(self):
        # Exercise the installed age default. The two-identity restore test covers classic keys.
        identity = self.root.parent / (self.root.name + '-default.agekey')
        self.addCleanup(identity.unlink, missing_ok=True)
        subprocess.run(['age-keygen', '-o', str(identity)], check=True, capture_output=True)
        recipient = manager.run(['age-keygen', '-y', str(identity)], capture=True).strip()
        self.installation.state.update(status='stopped', backup_recipient=recipient)
        self.installation.identity_file = identity
        self.installation.database = lambda command, output=None, **kwargs: output.write(b'PGDMP real fixture')
        self.installation.artisan = lambda *args, **kwargs: json.dumps({'schema': 1, 'connections': {}})
        backup = self.installation.backup_stopped()
        self.assertTrue(Path(backup['path']).read_bytes().startswith(b'age-encryption.org/v1'))
        self.assertNotIn(b'APP_KEY', Path(backup['path']).read_bytes())
        verify = self.root / 'verify'
        verify.mkdir()
        manifest, content = self.installation.verify_backup(Path(backup['path']), identity, verify)
        self.assertEqual('3.9.0', manifest['version'])
        self.assertEqual(b'PGDMP real fixture', (content / 'database.dump').read_bytes())
        self.assertEqual(b'%PDF preserved original', (content / 'files/invoice.pdf').read_bytes())
        self.installation.state['status'] = 'ready'
        with patch.object(manager, 'verify_release', return_value=self.release('3.9.0')) as signed, \
                patch.object(self.installation, 'stop_writers') as stop:
            plan = self.installation.restore(Path(backup['path']), identity, False, preview=True,
                                             expected_sha256=backup['sha256'])
            signed.assert_called_once()
            stop.assert_not_called()
        self.assertEqual(backup['sha256'], plan['recovery_point']['sha256'])
        self.assertEqual(backup['created_at'], plan['recovery_point']['created_at'])
        self.assertEqual('test', plan['destination']['database'])
        self.assertTrue(plan['pre_restore_backup'])
        self.assertNotIn('APP_KEY', json.dumps(plan))
        self.assertEqual('ready', self.installation.state['status'])
        self.assertFalse(list(self.installation.meta.glob('restore-*')))
        tampered = bytearray(Path(backup['path']).read_bytes())
        tampered[-1] ^= 1
        Path(backup['path']).write_bytes(tampered)
        verify_bad = self.root / 'bad'
        verify_bad.mkdir()
        with self.assertRaises(manager.OperationError):
            self.installation.verify_backup(Path(backup['path']), identity, verify_bad)


if __name__ == '__main__':
    unittest.main()
