#!/usr/bin/env python3
"""Managed CE/EE installations. Host-side, Python 3.10+, no pip packages required."""

import argparse
import base64
import contextlib
import datetime
import fcntl
import getpass
import hashlib
import json
import os
from pathlib import Path
import platform
import re
import secrets
import shutil
import stat
import subprocess
import sys
import tarfile
import tempfile
import time
import urllib.error
import urllib.parse
import urllib.request


class OperationError(RuntimeError):
    def __init__(self, message, diagnostics=None):
        super().__init__(message)
        self.diagnostics = diagnostics


def valid_backup_recipient(recipient):
    """Allow one native age recipient. age-keygen -y confirms the matching identity."""
    # age 1.4 generates hybrid recipients by default. Keep existing X25519 backups usable.
    return isinstance(recipient, str) and re.fullmatch(
        r'age1(?:[02-9ac-hj-np-z]{58}|pq1[02-9ac-hj-np-z]{1952})', recipient
    ) is not None


def run(command, *, cwd=None, env=None, output=None, capture=False, input_file=None, accepted_exit_codes=(0,)):
    with contextlib.ExitStack() as stack:
        source = stack.enter_context(Path(input_file).open('rb')) if input_file else None
        result = subprocess.run(command, cwd=cwd, env={**os.environ, **(env or {})}, stdin=source,
                                stdout=output if output else (subprocess.PIPE if capture else None),
                                stderr=subprocess.PIPE, text=not bool(output or source))
    if result.returncode not in accepted_exit_codes:
        # Process output can contain database credentials; keep diagnostics local.
        details = result.stderr.decode(errors='replace') if isinstance(result.stderr, bytes) else result.stderr
        for name in ('DB_PASSWORD', 'PGPASSWORD'):
            value = (env or {}).get(name)
            if value and details:
                details = details.replace(value, '[redacted]')
        raise OperationError(f"{Path(command[0]).name} failed (exit {result.returncode}). Installation remains stopped; inspect the protected diagnostic log.", details)
    return result.stdout if capture else None


def digest(path):
    with Path(path).open('rb') as stream:
        return hashlib.file_digest(stream, 'sha256').hexdigest() if hasattr(hashlib, 'file_digest') else _digest(stream)


def _digest(stream):
    hasher = hashlib.sha256()
    for block in iter(lambda: stream.read(1024 * 1024), b''):
        hasher.update(block)
    return hasher.hexdigest()


def dump_creates_public_schema(rendered):
    # pg_dump can list the default public schema to restore its comment while
    # leaving creation to initdb. Inspect only its pre-data schema definition.
    with rendered.open('rb') as source:
        in_public_schema = False
        for line in source:
            if line.startswith(b'-- Data for Name:'):
                break
            if line.startswith(b'-- Name: '):
                if in_public_schema:
                    break
                in_public_schema = line.startswith(b'-- Name: public; Type: SCHEMA; Schema: -;')
            elif in_public_schema and line.rstrip() == b'CREATE SCHEMA public;':
                return True
    return False


def write_private_file(path, contents):
    """Publish complete owner-only bytes, including when replacing an older file."""
    path = Path(path)
    handle, temporary = tempfile.mkstemp(dir=path.parent, prefix='.' + path.name + '-')
    try:
        with os.fdopen(handle, 'wb') as stream:
            try:
                previous = path.lstat()
            except FileNotFoundError:
                previous = None
            if previous and stat.S_ISREG(previous.st_mode):
                owner = os.fstat(handle)
                if (owner.st_uid, owner.st_gid) != (previous.st_uid, previous.st_gid):
                    os.fchown(handle, previous.st_uid, previous.st_gid)
            stream.write(contents)
            stream.flush()
            os.fsync(stream.fileno())
        os.replace(temporary, path)
    finally:
        Path(temporary).unlink(missing_ok=True)
    directory = os.open(path.parent, os.O_RDONLY)
    try:
        os.fsync(directory)
    finally:
        os.close(directory)


def write_json(path, value):
    path = Path(path)
    path.parent.mkdir(parents=True, exist_ok=True, mode=0o700)
    write_private_file(path, json.dumps(value, indent=2, sort_keys=True).encode())



def read_json(path):
    with Path(path).open() as stream:
        return json.load(stream)


def version(value):
    if not re.fullmatch(r'\d+\.\d+\.\d+(?:-rc\.\d+)?', value):
        raise OperationError('Use an exact release version, for example 3.9.0; floating tags are not supported.')
    numbers = value.split('-')[0].split('.')
    prerelease = value.split('-rc.', 1)
    return (*map(int, numbers), 0 if len(prerelease) == 2 else 1, int(prerelease[1]) if len(prerelease) == 2 else 0)


def download(url, destination, allowed_origin=None):
    if urllib.parse.urlparse(url).scheme != 'https':
        raise OperationError('Release downloads must use HTTPS.')
    if allowed_origin and origin(url) != allowed_origin:
        raise OperationError('Release download is outside the operator-approved distribution origin.')
    request = urllib.request.Request(url, headers={'User-Agent': 'Gaeld-Installer/1'})
    with urllib.request.urlopen(request, timeout=60) as source:
        if urllib.parse.urlparse(source.url).scheme != 'https':
            raise OperationError('Insecure download redirect refused.')
        if allowed_origin and origin(source.url) != allowed_origin:
            raise OperationError('Download redirect left the operator-approved distribution origin.')
        with Path(destination).open('wb') as target:
            shutil.copyfileobj(source, target)


def extract_tar(archive, destination):
    """Do not trust paths, links, devices or duplicate entries, even in a signed archive."""
    with tarfile.open(archive, 'r:*') as tar:
        seen = set()
        members = tar.getmembers()
        for item in members:
            path = Path(item.name)
            if path.is_absolute() or '..' in path.parts or item.name in seen or not (item.isfile() or item.isdir()):
                raise OperationError('Unsafe archive member refused.')
            seen.add(item.name)
        for item in members:
            target = Path(destination) / item.name
            if item.isdir():
                target.mkdir(parents=True, exist_ok=True, mode=0o755)
                os.chmod(target, 0o755)
            else:
                target.parent.mkdir(parents=True, exist_ok=True, mode=0o755)
                with tar.extractfile(item) as source, target.open('xb') as output:
                    shutil.copyfileobj(source, output)
                os.chmod(target, 0o644 | (item.mode & 0o111))


def env_values(path):
    """Read the restricted managed env format without shell evaluation."""
    values = {}
    for line in Path(path).read_text().splitlines():
        if not line.strip() or line.lstrip().startswith('#'):
            continue
        key, separator, value = line.partition('=')
        if not separator or not re.fullmatch(r'[A-Z][A-Z0-9_]*', key):
            raise OperationError('Invalid managed .env line.')
        value = value.strip()
        if len(value) >= 2 and value[0] in ("'", '"') and value[-1] == value[0]:
            value = value[1:-1]
        values[key] = value
    return values


def record_diagnostics(installation, error, *environment_files):
    if not isinstance(error, OperationError) or not error.diagnostics or not installation.meta.is_dir():
        return
    detail = error.diagnostics
    for path in (installation.shared / '.env', *environment_files):
        if not path.is_file():
            continue
        try:
            fields = env_values(path)
        except (OperationError, OSError, UnicodeError):
            detail = 'Diagnostic detail withheld because the environment could not be read safely.'
            break
        for name, value in fields.items():
            if value and (name == 'APP_KEY' or name.endswith(('_PASSWORD', '_SECRET', '_TOKEN'))):
                detail = detail.replace(value, '[redacted]')
    write_private_file(installation.meta / 'last-error.log', detail[-65536:].encode())


def valid_application_key(value):
    try:
        decoded = base64.b64decode(value[7:], validate=True) if value.startswith('base64:') else value.encode()
        return len(decoded) == 32
    except (ValueError, TypeError):
        return False


RELEASE_KEY_SHA256 = 'a8fc25a937ba95210f64d75ae361ce20ed30c828b3712990c958f93224a3653c'
EE_ACCEPTANCE_KEY_SHA256 = '81c9d5e200e21fd0d6f0df020a5be0f97b31215d6237899e29e708fb56bf8f4c'


OFFICIAL_IMAGES = {'app': 'ghcr.io/scanix/gaeld', 'web': 'ghcr.io/scanix/gaeld-web',
                   'postgres': 'docker.io/library/postgres', 'redis': 'docker.io/library/redis'}
MANAGED_REDIS_REPOSITORY = 'ghcr.io/scanix/gaeld-redis'
MANAGED_POSTGRES_REPOSITORY = 'ghcr.io/scanix/gaeld-postgres'


def supports_managed_redis(release_version):
    requested = version(release_version)
    if requested[:3] == (3, 13, 0):
        return requested >= version('3.13.0-rc.11')
    return requested >= version('3.12.1-rc.4')


def supports_managed_postgres(release_version):
    number = version(release_version)
    if number[:2] == (3, 13):
        return number >= version('3.13.0-rc.13')
    return number[:2] == (3, 14) or (number[:2] == (3, 12) and number >= version('3.12.2-rc.2'))


def build_image_repositories(release_version):
    repositories = dict(OFFICIAL_IMAGES)
    if supports_managed_redis(release_version):
        repositories['redis'] = MANAGED_REDIS_REPOSITORY
    if supports_managed_postgres(release_version):
        repositories['postgres'] = MANAGED_POSTGRES_REPOSITORY
    return repositories


def origin(url):
    parsed = urllib.parse.urlparse(url)
    return parsed.scheme + '://' + parsed.netloc


def distribution_policy(path):
    policy = read_json(path)
    if policy.get('schema') != 1 or policy.get('channel') != 'rehearsal':
        raise OperationError('An explicit rehearsal distribution policy must use schema 1 and channel rehearsal.')
    location = policy.get('release_origin', '')
    parsed = urllib.parse.urlparse(location)
    if parsed.scheme != 'https' or not parsed.hostname or parsed.username or parsed.password or location != origin(location):
        raise OperationError('The rehearsal release origin must be an exact HTTPS origin without credentials or a path.')
    if not re.fullmatch(r'[a-f0-9]{64}', policy.get('release_key_sha256', '')):
        raise OperationError('The rehearsal policy must pin its independently supplied release key.')
    images = policy.get('images', {})
    if set(images) != set(OFFICIAL_IMAGES) or any(not isinstance(value, str) or not re.fullmatch(r'[a-z0-9.-]+(?::[0-9]+)?/[a-z0-9._/-]+', value) or '..' in value for value in images.values()):
        raise OperationError('The rehearsal policy must specify one exact OCI repository per service.')
    repositories = set(images.values())
    if len(repositories) != 4:
        raise OperationError('The four rehearsal image repositories must be distinct.')
    for role in ('redis', 'postgres'):
        key = f'managed_{role}_repository'
        if key in policy:
            value = policy[key]
            if (not isinstance(value, str) or not re.fullmatch(r'[a-z0-9.-]+(?::[0-9]+)?/[a-z0-9._/-]+', value)
                    or '..' in value or value in repositories):
                raise OperationError(f'Pin a distinct, exact repository for managed {role} in the rehearsal policy.')
            repositories.add(value)
    return policy


def verify_release(directory, expected_version, trust_key, policy=None):
    pem = Path(trust_key).read_text()
    try:
        der = base64.b64decode(''.join(line for line in pem.splitlines() if not line.startswith('---')), validate=True)
    except ValueError as error:
        raise OperationError('Invalid release verification key.') from error
    if len(der) != 44 or not der.startswith(bytes.fromhex('302a300506032b6570032100')):
        raise OperationError('The independently configured release key must be Ed25519.')
    run(['openssl', 'pkeyutl', '-verify', '-pubin', '-inkey', str(trust_key),
         '-rawin', '-in', str(directory / 'release.json'), '-sigfile', str(directory / 'release.json.sig')], capture=True)
    release = read_json(directory / 'release.json')
    if release.get('schema') != 1 or release.get('version') != expected_version:
        raise OperationError('Signed release does not match the requested version/schema.')
    version(expected_version)
    if not re.fullmatch(r'[a-f0-9]{40}', release.get('commit', '')):
        raise OperationError('Release must identify its exact source commit.')
    repositories = policy['images'] if policy else OFFICIAL_IMAGES
    if policy:
        if release.get('channel') != 'rehearsal' or digest(trust_key) != policy['release_key_sha256']:
            raise OperationError('A rehearsal requires an explicitly identified rehearsal manifest and its pinned test key.')
    elif release.get('channel', 'public') != 'public':
        raise OperationError('A rehearsal release requires an independently supplied distribution policy.')
    elif digest(trust_key) != RELEASE_KEY_SHA256:
        raise OperationError('The public release signing key fingerprint differs from the pinned project key.')
    if 'redis_distribution' in release:
        if release['redis_distribution'] != 'gaeld' or not supports_managed_redis(expected_version):
            raise OperationError('Unsupported Redis distribution for the requested release.')
        if policy and not policy.get('managed_redis_repository'):
            raise OperationError('The installed rehearsal policy must pin the managed Redis repository.')
        repositories = {**repositories, 'redis': policy['managed_redis_repository'] if policy else MANAGED_REDIS_REPOSITORY}
    if supports_managed_postgres(expected_version):
        if release.get('postgres_distribution') != 'gaeld':
            raise OperationError('The requested release requires the managed PostgreSQL distribution.')
        if policy and not policy.get('managed_postgres_repository'):
            raise OperationError('The installed rehearsal policy must pin the managed PostgreSQL repository.')
        repositories = {**repositories, 'postgres': policy['managed_postgres_repository'] if policy else MANAGED_POSTGRES_REPOSITORY}
    elif 'postgres_distribution' in release:
        raise OperationError('Unsupported PostgreSQL distribution for the requested release.')
    for image, repository in repositories.items():
        if not re.fullmatch(re.escape(repository) + r'@sha256:[a-f0-9]{64}', release.get('images', {}).get(image, '')):
            raise OperationError('Release image repository or immutable digest does not match the operator trust policy: ' + image)
    if release.get('postgres_major') != 16 or release.get('redis_major') != 7:
        raise OperationError('Database major-version upgrades require a separate migration procedure.')
    source = release.get('source', {})
    if not re.fullmatch(r'[a-f0-9]{64}', source.get('sha256', '')):
        raise OperationError('Release source digest is missing.')
    if release.get('boundary_contract') != '1.0.0' or release.get('minimum_version') is None:
        raise OperationError('Release compatibility contract is missing or unsupported.')
    version(release['minimum_version'])
    if not isinstance(release.get('allowed_from'), list) or not release['allowed_from']:
        raise OperationError('Release must declare the exact supported upgrade paths.')
    for previous in release['allowed_from']:
        version(previous)
    if release.get('edition') != 'ce' or release.get('migration_policy') != 'forward-only':
        raise OperationError('Unsupported release edition or migration policy.')
    for name in ('provenance', 'sbom'):
        if not re.fullmatch(r'[a-f0-9]{64}', release.get(name, {}).get('sha256', '')):
            raise OperationError('Release provenance and SBOM must be present and immutable.')
    return release


class Installation:
    def __init__(self, root, runner=run):
        self.root = Path(root).resolve()
        if any(character in str(self.root) for character in ('\n', '\r', ':', '$')):
            raise OperationError('Choose an installation path without newline, colon or dollar characters.')
        self.meta = self.root / '.gaeld'
        self.shared = self.root / 'shared'
        self.runner = runner
        self.identity_file = None
        self.admin_secret_file = None
        self.state = read_json(self.meta / 'state.json') if (self.meta / 'state.json').exists() else {}
        self.policy_path = None

    def release_policy(self, trust_key=None):
        recorded = self.state.get('distribution_policy_sha256')
        path = Path(self.policy_path) if self.policy_path else self.meta / 'distribution-policy.json'
        if not self.policy_path and not recorded:
            return None
        if not path.is_file() or recorded and digest(path) != recorded:
            raise OperationError('The recorded distribution policy changed or is missing; trust cannot change during recovery or update.')
        policy = distribution_policy(path)
        if trust_key and digest(trust_key) != policy['release_key_sha256']:
            raise OperationError('The release key does not match the independently supplied distribution policy.')
        return policy

    def pin_release_policy(self):
        if self.policy_path:
            source = Path(self.policy_path).resolve()
            destination = self.meta / 'distribution-policy.json'
            if source != destination:
                shutil.copy2(source, destination)
            os.chmod(destination, 0o600)
            self.state['distribution_policy_sha256'] = digest(destination)
            self.policy_path = None

    @contextlib.contextmanager
    def lock(self):
        self.meta.mkdir(parents=True, exist_ok=True, mode=0o700)
        with (self.meta / 'lock').open('a') as handle:
            try:
                fcntl.flock(handle, fcntl.LOCK_EX | fcntl.LOCK_NB)
            except BlockingIOError:
                raise OperationError('Another installation operation is already running.')
            # Earlier managers duplicated the application password in this generated file.
            compose_env = self.meta / 'compose.env'
            if compose_env.is_file():
                lines = compose_env.read_bytes().splitlines(keepends=True)
                metadata = [line for line in lines if not line.startswith(b'DB_PASSWORD=')]
                if len(metadata) != len(lines):
                    write_private_file(compose_env, b''.join(metadata))
            yield

    def save(self, status, **values):
        self.state.update(values, status=status, updated_at=datetime.datetime.now(datetime.timezone.utc).isoformat())
        write_json(self.meta / 'state.json', self.state)
        with (self.meta / 'operations.jsonl').open('a') as stream:
            stream.write(json.dumps({'at': self.state['updated_at'], 'status': status,
                                     'version': self.state.get('version'), 'target': self.state.get('target')}) + '\n')
            stream.flush()
            os.fsync(stream.fileno())

    def release_dir(self, target=None):
        return self.root / 'releases' / (target or self.state['version'])

    def compose(self, *arguments, target=None, **kwargs):
        directory = self.release_dir(target)
        process_env = dict(kwargs.pop('env', {}), DB_PASSWORD=env_values(self.shared / '.env')['DB_PASSWORD'])
        return self.runner(['docker', 'compose', '--project-name', self.state['project'],
                            '--env-file', str(self.meta / 'compose.env'), '-f',
                            str(directory / 'docker/production/compose.yml'), *arguments], env=process_env, **kwargs)

    def artisan(self, *arguments, target=None, secret_file=None, **kwargs):
        if self.state['mode'] == 'docker':
            options = ['run', '--rm', '--no-deps', '-T']
            if secret_file:
                options += ['--user', 'root', '--volume', str(Path(secret_file).resolve()) + ':/run/gaeld-admin.json:ro']
            return self.compose(*options, 'app', 'php', 'artisan', *arguments, target=target, **kwargs)
        command = ['php', 'artisan', *arguments]
        if os.geteuid() == 0 and not secret_file:
            command = ['runuser', '-u', 'www-data', '--', *command]
        return self.runner(command, cwd=self.release_dir(target), **kwargs)

    def require_ready(self):
        if self.state.get('status') != 'ready':
            raise OperationError('Installation is not ready. Run doctor; after a failed update restore the recorded backup or use resume.')

    def source_inventory(self, directory):
        result = {}
        for path in Path(directory).rglob('*'):
            relative = path.relative_to(directory)
            if relative.parts[0] in ('storage', 'node_modules', '.env') or relative.parts[:2] == ('bootstrap', 'cache') or relative.parts[:2] == ('public', 'storage'):
                continue
            if path.is_file():
                if not path.resolve().is_relative_to(Path(directory).resolve()):
                    raise OperationError('Release source contains an external symlink.')
                result[str(relative)] = digest(path)
        return result

    def verify_source_tree(self):
        receipt = self.meta / 'releases' / (self.state['version'] + '.files.json')
        if not receipt.is_file() or read_json(receipt) != self.source_inventory(self.release_dir()):
            raise OperationError('Installed release files differ from their verified staging inventory. Preserve local changes and restore a clean release before upgrading.')

    def stage(self, target, release_url, trust_key):
        version(target)
        trust_key = Path(trust_key).resolve()
        if not trust_key.is_file():
            raise OperationError('An independently obtained release verification public key is required.')
        trusted = digest(trust_key)
        if self.state.get('trust_key_sha256', trusted) != trusted:
            raise OperationError('Release trust key changed. Key rotation requires a separate reviewed procedure.')
        if self.state.get('version') and version(target) <= version(self.state['version']):
            raise OperationError('Updates must move forward; use restore for recovery to an older release.')
        with tempfile.TemporaryDirectory(prefix='release-', dir=self.meta) as temporary:
            staging = Path(temporary)
            base = release_url.rstrip('/') + '/v' + target
            policy = self.release_policy(trust_key)
            allowed_origin = policy['release_origin'] if policy else None
            for name in ('release.json', 'release.json.sig'):
                download(base + '/' + name, staging / name, allowed_origin)
            release = verify_release(staging, target, trust_key, policy)
            for name in ('provenance', 'sbom'):
                download(release[name]['url'], staging / (name + '.json'), allowed_origin)
                if digest(staging / (name + '.json')) != release[name]['sha256']:
                    raise OperationError('Release ' + name + ' checksum mismatch.')
                read_json(staging / (name + '.json'))
            if self.state.get('version') and version(self.state['version']) < version(release['minimum_version']):
                raise OperationError('An intermediate release is required before this upgrade.')
            if self.state.get('version') and self.state['version'] not in release['allowed_from']:
                raise OperationError('This exact upgrade path has not been validated. Install the next supported release first.')
            if self.state.get('ee_version') and self.state['ee_version'] not in release.get('compatible_ee_versions', []):
                raise OperationError('This release has not been validated against the installed EE version.')
            if self.state.get('ee_version'):
                raise OperationError('The public CE updater cannot replace a private EE deployment. Use the validated private paired deployment workflow.')
            archive = staging / 'source.tar.gz'
            download(release['source']['url'], archive, allowed_origin)
            if digest(archive) != release['source']['sha256']:
                raise OperationError('Source artifact checksum mismatch.')
            content = staging / 'content'
            content.mkdir()
            extract_tar(archive, content)
            for required in ('artisan', 'vendor/autoload.php', 'public/build/manifest.json', 'docker/production/compose.yml'):
                if not (content / required).is_file():
                    raise OperationError('Release artifact is incomplete: ' + required)
            if self.state.get('mode') == 'native':
                shutil.rmtree(content / 'vendor')
                self.runner(['composer', 'install', '--no-dev', '--prefer-dist', '--no-interaction', '--optimize-autoloader'],
                            cwd=content, env={'COMPOSER_ALLOW_SUPERUSER': '1', 'SENTRY_AUTH_TOKEN': ''})
                self.runner(['pnpm', 'install', '--frozen-lockfile'], cwd=content, env={'SENTRY_AUTH_TOKEN': ''})
                self.runner(['pnpm', 'build'], cwd=content, env={'SENTRY_AUTH_TOKEN': ''})
                shutil.rmtree(content / 'node_modules')
                for path in content.rglob('*'):
                    if not path.is_symlink():
                        os.chmod(path, 0o755 if path.is_dir() else 0o644 | (path.stat().st_mode & 0o111))
            destination = self.release_dir(target)
            if destination.exists():
                raise OperationError('Target release directory already exists. Preserve it for diagnosis before retrying.')
            destination.parent.mkdir(parents=True, exist_ok=True)
            os.chmod(destination.parent, 0o755)
            os.chmod(content, 0o755)
            shutil.copy2(staging / 'release.json', content / 'release.json')
            shutil.copy2(staging / 'release.json.sig', content / 'release.json.sig')
            for name in ('provenance', 'sbom'):
                shutil.copy2(staging / (name + '.json'), content / ('release-' + name + '.json'))
            content.rename(destination)
            write_json(self.meta / 'releases' / (target + '.files.json'), self.source_inventory(destination))
            self.state['trust_key_sha256'] = trusted
            self.state['release_url'] = release_url
            if policy:
                self.pin_release_policy()
            if trust_key != self.meta / 'release.pub':
                shutil.copy2(trust_key, self.meta / 'release.pub')
            return release

    def configure_runtime(self, release):
        if self.state['mode'] == 'docker':
            config = {'GAELD_ROOT': str(self.root), 'GAELD_IMAGE': release['images']['app'],
                      'GAELD_WEB_IMAGE': release['images']['web'], 'GAELD_PORT': str(self.state.get('port', 8080)),
                      'GAELD_POSTGRES_IMAGE': release['images']['postgres'], 'GAELD_REDIS_IMAGE': release['images']['redis'],
                      'GAELD_VERSION': release['version']}
            text = ''.join(f'{key}={value}\n' for key, value in config.items())
            write_private_file(self.meta / 'compose.env', text.encode())
            for directory in (self.meta / 'runtime', self.meta / 'cache' / release['version']):
                directory.mkdir(parents=True, exist_ok=True)
        else:
            directory = self.release_dir(release['version'])
            for name, path in (('.env', self.shared / '.env'), ('storage', self.shared / 'storage')):
                existing = directory / name
                if existing.is_dir() and not existing.is_symlink():
                    shutil.rmtree(existing)
                elif existing.exists() or existing.is_symlink():
                    existing.unlink()
                existing.symlink_to(path, target_is_directory=name == 'storage')
            public_storage = directory / 'public/storage'
            if not public_storage.exists():
                public_storage.symlink_to(self.shared / 'storage/app/public', target_is_directory=True)
            self.runner(['php', 'vendor/composer/platform_check.php'], cwd=directory)

    def activate(self, target):
        link = self.root / 'current.new'
        link.unlink(missing_ok=True)
        link.symlink_to(self.release_dir(target), target_is_directory=True)
        link.replace(self.root / 'current')

    def stop_writers(self):
        self.artisan('down', '--retry=60')
        self.save('draining')
        if self.state['mode'] == 'docker':
            # Docker stop waits for SIGTERM, then kills at timeout. A killed writer
            # must not be mistaken for a successfully drained installation.
            ids = (self.compose('ps', '-q', 'app', 'web', 'horizon', 'scheduler', capture=True) or '').split()
            self.compose('stop', '--timeout', '2100', 'web', 'scheduler', 'horizon', 'app')
            for container in ids:
                status = json.loads(self.runner(['docker', 'inspect', '--format', '{{json .State}}', container], capture=True))
                if status.get('OOMKilled') or status.get('ExitCode') not in (0, 143):
                    raise OperationError('A writer did not stop cleanly. Backup/update refused.')
        else:
            self.runner(['systemctl', 'stop', 'gaeld-web', 'gaeld-scheduler', 'gaeld-horizon', 'gaeld-fpm'])
            for service in ('gaeld-web', 'gaeld-scheduler', 'gaeld-horizon', 'gaeld-fpm'):
                if self.runner(['systemctl', 'show', service, '--property=Result', '--value'], capture=True).strip() != 'success':
                    raise OperationError('A native writer did not stop cleanly.')
        self.save('stopped')

    def start(self, target=None):
        if self.state['mode'] == 'docker':
            (self.meta / 'runtime/scheduler').unlink(missing_ok=True)
            self.compose('up', '-d', '--wait', '--wait-timeout', '120', 'app', 'web', 'horizon', 'scheduler', target=target)
        else:
            self.configure_native_web(target)
            self.runner(['systemctl', 'start', 'gaeld-fpm', 'gaeld-web', 'gaeld-horizon', 'gaeld-scheduler'])
            for service in ('gaeld-fpm', 'gaeld-web', 'gaeld-horizon', 'gaeld-scheduler'):
                self.runner(['systemctl', 'is-active', '--quiet', service])
            self.verify_native_socket()
            for attempt in range(10):
                if Path('/run/gaeld/scheduler').exists():
                    break
                time.sleep(1)
        self.artisan('gaeld:doctor', target=target)
        self.artisan('up', target=target)
        url = f'http://127.0.0.1:{self.state.get("port", 8080)}/up'
        deadline = time.monotonic() + 30
        while True:
            try:
                with urllib.request.urlopen(url, timeout=5) as response:
                    if response.status != 200:
                        raise OperationError('Application HTTP health check failed.')
                return
            except OSError as error:
                transient = not isinstance(error, urllib.error.HTTPError) or error.code in (502, 503, 504)
                if not transient or time.monotonic() >= deadline:
                    raise OperationError('Application HTTP health check failed; services remain stopped.') from error
                time.sleep(1)

    def fail_closed(self, status='failed'):
        self.save(status)
        try:
            self.stop_runtime()
        except (OperationError, OSError):
            self.save(status, service_stop_failed=True)

    def postgres(self, command, *arguments, connect=True, **kwargs):
        environment = env_values(self.shared / '.env')
        for key in ('DB_DATABASE', 'DB_USERNAME'):
            if not re.fullmatch(r'[a-zA-Z0-9_][a-zA-Z0-9_.-]*', environment.get(key, '')):
                raise OperationError('Managed recovery requires literal database and role identifiers.')
        if environment['DB_DATABASE'].lower() in ('postgres', 'template0', 'template1'):
            raise OperationError('Managed recovery never targets PostgreSQL system or template databases.')
        args = [command, *arguments]
        if connect:
            args += ['--username=' + environment['DB_USERNAME'], '--dbname=' + environment['DB_DATABASE']]
        if self.state['mode'] == 'docker':
            return self.compose('exec', '-T', 'pgsql', *args, **kwargs)
        if connect:
            args += ['--host=' + environment['DB_HOST'], '--port=' + environment.get('DB_PORT', '5432')]
        return self.runner(args, env={'PGPASSWORD': environment['DB_PASSWORD']}, **kwargs)

    def database(self, command, *, output=None, archive=None):
        if command == 'pg_dump':
            return self.artisan('gaeld:database-snapshot', output=output)
        if command != 'pg_restore' or not archive:
            raise OperationError('Unsupported managed database operation.')
        self.restore_database(Path(archive))

    def restore_database(self, archive):
        if self.state.get('status') not in ('stopped', 'restoring', 'restore-failed', 'adoption-restoring'):
            raise OperationError('Stop all writers before replacing the recovery database.')
        environment = env_values(self.shared / '.env')
        listing = self.postgres('pg_restore', '--list', connect=False, input_file=archive, capture=True)
        if isinstance(listing, bytes):
            listing = listing.decode('utf-8')
        schemas = []
        for line in listing.splitlines():
            match = re.match(r'^\d+; \d+ \d+ SCHEMA - (.+) \S+$', line)
            if match:
                schemas.append(match.group(1))
        if any(schema != 'public' for schema in schemas) or len(schemas) > 1:
            raise OperationError('Recovery supports only the dedicated public application schema; review other schemas separately.')
        # --clean only drops objects present in the old archive. Newer migrations
        # can leave dependent tables behind. Replace the whole application schema
        # and replay the dump in ONE transaction, retaining the original database.
        expected_database = environment['DB_DATABASE'].replace("'", "''")
        guard = """DO $gaeld_restore_guard$
BEGIN
    IF current_database() IN ('postgres', 'template0', 'template1')
       OR current_database() <> '%s' OR pg_is_in_recovery()
       OR current_setting('server_version_num')::integer / 10000 <> 16 THEN
        RAISE EXCEPTION 'Recovery target is not the expected writable PostgreSQL 16 database';
    END IF;
    IF NOT EXISTS (SELECT 1 FROM pg_database WHERE datname = current_database()
                   AND pg_has_role(datdba, 'USAGE')) THEN
        RAISE EXCEPTION 'Recovery requires ownership of the dedicated application database';
    END IF;
    IF EXISTS (SELECT 1 FROM pg_namespace WHERE nspname !~ '^pg_'
               AND nspname NOT IN ('public', 'information_schema')) THEN
        RAISE EXCEPTION 'Recovery refuses a database containing other application schemas';
    END IF;
    IF EXISTS (SELECT 1 FROM pg_namespace WHERE nspname = 'public'
               AND NOT pg_has_role(nspowner, 'USAGE')) THEN
        RAISE EXCEPTION 'Recovery requires ownership of the public application schema';
    END IF;
    IF EXISTS (SELECT 1 FROM pg_stat_activity WHERE datname = current_database()
               AND pid <> pg_backend_pid() AND backend_type = 'client backend') THEN
        RAISE EXCEPTION 'Recovery refuses while other database clients remain connected';
    END IF;
END
$gaeld_restore_guard$;
""" % expected_database
        with tempfile.TemporaryDirectory(prefix='database-restore-', dir=self.meta) as temporary:
            temporary = Path(temporary)
            preflight = temporary / 'preflight.sql'
            preflight.write_text(guard)
            self.postgres('psql', '--no-psqlrc', '--set=ON_ERROR_STOP=1', '--file=-', input_file=preflight)
            rendered = temporary / 'restored.sql'
            with rendered.open('wb') as stream:
                self.postgres('pg_restore', '--no-owner', '--no-acl', '--file=-', connect=False, input_file=archive, output=stream)
            script = temporary / 'transaction.sql'
            with script.open('wb') as stream:
                stream.write(guard.encode())
                stream.write(b'DROP SCHEMA IF EXISTS public CASCADE;\n')
                if not schemas or not dump_creates_public_schema(rendered):
                    stream.write(b'CREATE SCHEMA public AUTHORIZATION CURRENT_USER;\n')
                with rendered.open('rb') as source:
                    shutil.copyfileobj(source, stream)
            self.postgres('psql', '--no-psqlrc', '--set=ON_ERROR_STOP=1', '--single-transaction', '--file=-', input_file=script)

    def backup_stopped(self, *, identity=None):
        if self.state.get('status') != 'stopped':
            raise OperationError('All writers must be stopped before a recovery backup.')
        if env_values(self.shared / '.env').get('FILESYSTEM_DISK', 'local') not in ('local', 'public'):
            raise OperationError('Remote document storage requires a verified backup adapter before managed backups or updates.')
        recipient = self.state.get('backup_recipient', '')
        if not valid_backup_recipient(recipient):
            raise OperationError('Configure a native age recipient and store the recovery identity separately.')
        identity = identity or self.identity_file or self.state.get('recovery_identity')
        if not identity or not Path(identity).is_file():
            raise OperationError('A recovery identity file is required to decrypt and verify the backup before continuing.')
        if Path(identity).resolve().is_relative_to(self.root):
            raise OperationError('The recovery identity must remain outside the installation and its backups.')
        backup_dir = self.root / 'backups'
        backup_dir.mkdir(mode=0o700, exist_ok=True)
        with tempfile.TemporaryDirectory(prefix='backup-', dir=self.meta) as temporary:
            staging = Path(temporary)
            # Report the start of the coherent capture, even for a long dump.
            created_at = datetime.datetime.now(datetime.timezone.utc).isoformat()
            with (staging / 'database.dump').open('wb') as output:
                self.database('pg_dump', output=output)
            if (staging / 'database.dump').stat().st_size < 5:
                raise OperationError('Database dump is empty.')
            write_private_file(staging / 'environment', (self.shared / '.env').read_bytes())
            release_metadata = staging / 'release'
            release_metadata.mkdir()
            for name in ('release.json', 'release.json.sig', 'release-provenance.json', 'release-sbom.json'):
                if (self.release_dir() / name).is_file():
                    shutil.copy2(self.release_dir() / name, release_metadata / name)
            redis_snapshot = self.artisan('gaeld:redis-snapshot', 'export', '--path=-', capture=True)
            write_json(staging / 'redis.json', json.loads(redis_snapshot))
            shutil.copytree(self.shared / 'storage/app', staging / 'files', symlinks=True)
            secrets_directory = self.shared / 'secrets'
            if secrets_directory.exists():
                shutil.copytree(secrets_directory, staging / 'secrets', symlinks=True)
            else:
                (staging / 'secrets').mkdir()
            manifest = {'schema': 1, 'version': self.state['version'], 'ee_version': self.state.get('ee_version'),
                        'created_at': created_at, 'files': {}}
            for path in staging.rglob('*'):
                if path.is_symlink():
                    raise OperationError('Backup contains symlinks; external storage requires an explicit backup adapter.')
                if path.is_file():
                    manifest['files'][str(path.relative_to(staging))] = digest(path)
            write_json(staging / 'manifest.json', manifest)
            archive = staging / 'backup.tar'
            with tarfile.open(archive, 'w') as tar:
                for name in ('database.dump', 'environment', 'redis.json', 'files', 'secrets', 'release', 'manifest.json'):
                    tar.add(staging / name, arcname=name)
            filename = datetime.datetime.now(datetime.timezone.utc).strftime('%Y%m%dT%H%M%S') + '-' + secrets.token_hex(4) + '.tar.age'
            temporary_archive = backup_dir / (filename + '.partial')
            self.runner(['age', '--encrypt', '--recipient', recipient, '--output', str(temporary_archive), str(archive)])
            if not temporary_archive.is_file() or temporary_archive.stat().st_size == 0:
                raise OperationError('Encrypted backup was not produced.')
            verification = staging / 'verification'
            verification.mkdir()
            verified_manifest, _ = self.verify_backup(temporary_archive, Path(identity), verification)
            if verified_manifest != manifest:
                raise OperationError('Encrypted backup contents do not match the captured recovery snapshot.')
            temporary_archive.rename(backup_dir / filename)
            result = {'path': str(backup_dir / filename), 'sha256': digest(backup_dir / filename),
                      'version': self.state['version'], 'created_at': manifest['created_at'],
                      'verified_at': datetime.datetime.now(datetime.timezone.utc).isoformat()}
            self.save('stopped', backup=result)
            write_json(backup_dir / (filename + '.json'), result)
            return result

    def migrate(self, target):
        self.save('migrating')
        if self.state.get('ee_version'):
            self.artisan('edition:verify', '--ee-version=' + self.state['ee_version'], target=target)
        elif env_values(self.shared / '.env').get('PLUGINS_ENABLED', 'false').lower() not in ('false', '0', ''):
            raise OperationError('A CE migration requires PLUGINS_ENABLED=false; a private edition must retain its validated release pair.')
        self.artisan('migrate', '--force', '--no-interaction', target=target)
        for command in ('config:cache', 'route:cache', 'view:cache', 'event:cache'):
            self.artisan(command, target=target)

    def update(self, target, release_url, trust_key):
        self.require_ready()
        self.verify_source_tree()
        key_hash = digest(self.shared / '.env')
        release = self.stage(target, release_url, trust_key)
        self.save('prepared', target=target, previous_version=self.state['version'])
        try:
            self.stop_writers()
            self.backup_stopped()
            self.configure_runtime(release)
            if self.state['mode'] == 'docker':
                self.compose('pull', 'app', 'web', 'horizon', 'scheduler', target=target)
            self.fix_permissions(target)
            self.migrate(target)
            if digest(self.shared / '.env') != key_hash:
                raise OperationError('Environment changed during update. Restore the recovery backup before continuing.')
            self.activate(target)
            self.start(target)
            self.save('ready', version=target, target=None, previous_version=None)
        except BaseException:
            self.fail_closed()
            raise

    def backup(self):
        self.require_ready()
        try:
            self.stop_writers()
            backup = self.backup_stopped()
            self.start()
            self.save('ready')
            return backup
        except BaseException:
            self.fail_closed()
            raise

    def verify_backup(self, archive, identity, destination):
        plaintext = destination / 'backup.tar'
        self.runner(['age', '--decrypt', '--identity', str(identity), '--output', str(plaintext), str(archive)])
        content = destination / 'verified'
        content.mkdir()
        extract_tar(plaintext, content)
        manifest = read_json(content / 'manifest.json')
        if manifest.get('schema') != 1 or not manifest.get('files'):
            raise OperationError('Unsupported recovery backup.')
        actual = {str(p.relative_to(content)): digest(p) for p in content.rglob('*') if p.is_file() and p != content / 'manifest.json'}
        if manifest['files'] != actual or not {'database.dump', 'environment', 'redis.json'}.issubset(actual):
            raise OperationError('Backup integrity or completeness check failed.')
        if not (content / 'files').is_dir() or not (content / 'secrets').is_dir():
            raise OperationError('Backup document or signing-secret directories are missing.')
        if not valid_application_key(env_values(content / 'environment').get('APP_KEY', '')):
            raise OperationError('Backup is missing its original application key.')
        return manifest, content

    def safety_backup_identity(self, source_identity):
        # A separate drill installation normally has its own recovery recipient.
        # Also allow an operator to supply a relocated copy of the original key.
        recipient = self.state.get('backup_recipient')
        for candidate in (self.state.get('recovery_identity'), source_identity):
            if not candidate:
                continue
            path = Path(candidate).resolve()
            if not path.is_file() or path.is_relative_to(self.root):
                continue
            if self.runner(['age-keygen', '-y', str(path)], capture=True).strip() == recipient:
                return path
        raise OperationError('The destination recovery identity is required to verify its pre-restore backup.')

    def restore(self, archive, identity, confirm, *, preview=False, expected_sha256=None):
        if confirm and preview:
            raise OperationError('Choose either --preview or --confirm-replace-data.')
        if not confirm and not preview:
            raise OperationError('Restoring replaces current database/files. Review the backup then pass --confirm-replace-data.')
        if not self.state.get('version'):
            raise OperationError('Restore requires an initialized managed installation with the original release available.')
        with tempfile.TemporaryDirectory(prefix='restore-', dir=self.meta) as temporary:
            if preview or expected_sha256 is not None:
                # Pin the bytes we actually decrypt, even if the input path changes.
                pinned = Path(temporary) / 'selected.age'
                shutil.copyfile(archive, pinned)
                archive = pinned
                checksum = digest(archive)
                if expected_sha256 is not None and checksum != expected_sha256:
                    raise OperationError('Selected recovery point SHA-256 does not match the archive.')
            manifest, content = self.verify_backup(archive, identity, Path(temporary))
            target = manifest['version']
            version(target)
            release = verify_release(self.release_dir(target), target, self.meta / 'release.pub', self.release_policy(self.meta / 'release.pub'))
            if manifest.get('ee_version') != self.state.get('ee_version'):
                raise OperationError('Restore requires the exact EE package from the recovery backup.')
            needs_backup = self.state.get('status') == 'ready' or self.state.get('safety_backup_pending')
            safety_key = self.safety_backup_identity(identity) if needs_backup else None
            if preview:
                environment = env_values(self.shared / '.env')
                return {
                    'recovery_point': {'sha256': checksum, 'created_at': manifest['created_at'],
                                       'version': target, 'ee_version': manifest.get('ee_version')},
                    'destination': {'root': str(self.root), 'mode': self.state['mode'], 'status': self.state['status'],
                                    'version': self.state['version'], 'db_host': environment.get('DB_HOST'),
                                    'database': environment.get('DB_DATABASE'), 'schema': 'public'},
                    'replaces': ['public schema', 'storage/app', 'secrets', 'environment and application key',
                                 'Redis snapshot', 'active release'],
                    'pre_restore_backup': safety_key is not None,
                    'warning': 'Every organization in this installation is affected. Later writes will be lost.',
                }
            try:
                # Preserve current files before any destructive restoration. An existing failed
                # migration may not boot Artisan, so a stopped failed install is handled directly.
                if safety_key is not None:
                    # A failed or interrupted safety backup must still run on retry.
                    self.save('draining', safety_backup_pending=True)
                    self.stop_writers()
                    self.backup_stopped(identity=safety_key)
                else:
                    self.stop_runtime()
                self.save('restoring', safety_backup_pending=False)
                self.database('pg_restore', archive=content / 'database.dump')
                infrastructure = {'DB_HOST', 'DB_PORT', 'DB_DATABASE', 'DB_USERNAME', 'DB_PASSWORD',
                                  'REDIS_HOST', 'REDIS_PORT', 'REDIS_PASSWORD', 'REDIS_DB', 'REDIS_CACHE_DB'}
                current_lines = {line.partition('=')[0]: line for line in (self.shared / '.env').read_text().splitlines()
                                 if line.partition('=')[0] in infrastructure}
                restored_lines = [current_lines.get(line.partition('=')[0], line) for line in (content / 'environment').read_text().splitlines()]
                write_private_file(self.shared / '.env', ('\n'.join(restored_lines) + '\n').encode())
                self.configure_runtime(release)
                old_files = self.shared / ('files-before-restore-' + secrets.token_hex(4))
                (self.shared / 'storage/app').rename(old_files)
                shutil.copytree(content / 'files', self.shared / 'storage/app')
                if (self.shared / 'secrets').exists():
                    (self.shared / 'secrets').rename(self.shared / ('secrets-before-restore-' + secrets.token_hex(4)))
                shutil.copytree(content / 'secrets', self.shared / 'secrets')
                self.fix_permissions(target)
                self.activate(target)
                for command in ('config:cache', 'route:cache', 'view:cache', 'event:cache'):
                    self.artisan(command, target=target)
                self.artisan('gaeld:redis-snapshot', 'restore', '--path=-', target=target, input_file=content / 'redis.json')
                self.start(target)
                self.save('ready', version=target, target=None, previous_version=None)
            except BaseException:
                self.fail_closed('restore-failed')
                raise

    def stop_runtime(self):
        if self.state['mode'] == 'docker':
            self.compose('stop', '--timeout', '2100', 'web', 'scheduler', 'horizon', 'app', target=self.state.get('target'))
        else:
            self.runner(['systemctl', 'stop', 'gaeld-web', 'gaeld-scheduler', 'gaeld-horizon', 'gaeld-fpm'])

    def resume(self):
        if self.state.get('status') != 'failed' or self.state.get('target'):
            raise OperationError('Only a failed backup can be resumed. A failed update requires restore; migration replay is never automatic.')
        try:
            self.start()
            self.save('ready')
        except BaseException:
            self.fail_closed()
            raise

    def doctor(self):
        for binary in ('openssl', 'age', 'docker' if self.state.get('mode', 'docker') == 'docker' else 'php'):
            if not shutil.which(binary):
                raise OperationError('Missing required executable: ' + binary)
        if not self.state:
            raise OperationError('No managed installation found at this path.')
        print(json.dumps({key: self.state.get(key) for key in ('status', 'mode', 'version', 'ee_version', 'target', 'backup')}, indent=2))
        if self.state.get('status') != 'ready':
            raise OperationError('An incomplete operation is recorded. Services must remain stopped until recovery.')
        self.verify_source_tree()
        self.artisan('gaeld:doctor')
        if self.state['mode'] == 'docker':
            self.compose('ps', '--all')
        else:
            self.verify_native_socket()

    def install(self, target, release_url, trust_key, mode, recipient, url, port, environment_file=None):
        if self.state or (self.shared / '.env').exists():
            raise OperationError('Existing installation detected. APP_KEY and data will not be replaced.')
        if platform.system() == 'Linux' and os.geteuid() != 0:
            raise OperationError('Run managed Linux operations as root so recovery can read all application-owned files. macOS Docker uses the logged-in operator account.')
        if mode == 'native':
            self.preflight_native_services()
        if not self.admin_secret_file or not Path(self.admin_secret_file).is_file():
            raise OperationError('An administrator secret file is required; no generic production administrator is created.')
        admin = read_json(self.admin_secret_file)
        if not all(isinstance(admin.get(field), str) and admin[field] for field in ('name', 'email', 'password', 'organization', 'currency', 'locale')):
            raise OperationError('Administrator secret file is incomplete.')
        if len(admin['password']) < 12 or '@' not in admin['email']:
            raise OperationError('Administrator credentials require a valid email and a password of at least 12 characters.')
        if mode == 'native' and (platform.system() != 'Linux' or os.geteuid() != 0):
            raise OperationError('Native installation supports Linux with systemd and requires root for dedicated services.')
        if not valid_backup_recipient(recipient):
            raise OperationError('An age recovery recipient is required before installation.')
        if not self.identity_file or not Path(self.identity_file).is_file():
            raise OperationError('--identity-file is required to verify encrypted backups. Keep a separate off-site copy of this key.')
        identity = Path(self.identity_file).resolve()
        if identity.is_relative_to(self.root):
            raise OperationError('Keep the recovery identity outside the installation and backup directories.')
        if self.runner(['age-keygen', '-y', str(identity)], capture=True).strip() != recipient:
            raise OperationError('The recovery identity does not match the backup recipient.')
        if not re.fullmatch(r'https?://[^\s\"\x27$`]+', url):
            raise OperationError('Provide a valid application URL.')
        if mode == 'native' and not environment_file:
            raise OperationError('Native installation requires --environment-file with PostgreSQL/Redis credentials and APP_KEY.')
        if environment_file:
            provided_environment = env_values(environment_file)
            if provided_environment.get('PLUGINS_ENABLED', 'false').lower() not in ('false', '0', ''):
                raise OperationError('The public installer requires PLUGINS_ENABLED=false. Private EE deployments use their paired deployment workflow.')
            if provided_environment.get('APP_ENV') != 'production' or provided_environment.get('APP_DEBUG', 'false').lower() not in ('false', '0'):
                raise OperationError('A managed environment file must use APP_ENV=production and APP_DEBUG=false.')
        self.state = {'mode': mode, 'project': 'gaeld-' + secrets.token_hex(5), 'port': port,
                      'backup_recipient': recipient, 'recovery_identity': str(identity), 'version': target, 'ee_version': None}
        # A fresh installation has no previous release to compare.
        del self.state['version']
        release = self.stage(target, release_url, trust_key)
        self.state['version'] = target
        self.shared.mkdir(mode=0o700, exist_ok=True)
        (self.shared / 'secrets').mkdir(mode=0o700, exist_ok=True)
        for name in ('app/private', 'app/public', 'framework/cache/data', 'framework/sessions', 'framework/views', 'logs'):
            (self.shared / 'storage' / name).mkdir(parents=True, exist_ok=True)
        if environment_file:
            write_private_file(self.shared / '.env', Path(environment_file).read_bytes())
            env = env_values(self.shared / '.env')
            if not valid_application_key(env.get('APP_KEY', '')):
                raise OperationError('Environment file requires an existing valid APP_KEY.')
        else:
            env = {'APP_NAME': 'Gaeld', 'APP_ENV': 'production', 'APP_DEBUG': 'false', 'APP_URL': url,
                   'APP_KEY': 'base64:' + base64.b64encode(secrets.token_bytes(32)).decode(),
                   'APP_MAINTENANCE_DRIVER': 'file', 'DB_CONNECTION': 'pgsql', 'DB_HOST': 'pgsql',
                   'DB_PORT': '5432', 'DB_DATABASE': 'gaeld', 'DB_USERNAME': 'gaeld', 'DB_PASSWORD': secrets.token_hex(32),
                   'REDIS_HOST': 'redis', 'CACHE_STORE': 'redis', 'QUEUE_CONNECTION': 'redis', 'SESSION_DRIVER': 'redis',
                   'SESSION_ENCRYPT': 'true', 'MAIL_MAILER': 'log', 'SCOUT_DRIVER': 'null', 'PLUGINS_ENABLED': 'false',
                   'GAELD_MANAGED_INSTALLATION': 'true', 'LOG_CHANNEL': 'stderr'}
            env['SESSION_SECURE_COOKIE'] = 'true' if url.startswith('https://') else 'false'
            env['REDIS_PREFIX'] = self.state['project'] + '-database-'
            env['HORIZON_PREFIX'] = self.state['project'] + '-horizon:'
            write_private_file(self.shared / '.env', ''.join(f'{key}={value}\n' for key, value in env.items()).encode())
        os.chmod(self.root, 0o755)
        self.save('installing')
        try:
            self.configure_runtime(release)
            self.activate(target)
            if mode == 'docker':
                self.compose('pull')
                self.compose('up', '-d', '--wait', 'pgsql', 'redis')
                self.fix_permissions(target)
            else:
                self.install_native_services()
            secret_path = '/run/gaeld-admin.json' if mode == 'docker' else str(Path(self.admin_secret_file).resolve())
            self.artisan('gaeld:install', '--admin-secret-file=' + secret_path, '--no-interaction', secret_file=self.admin_secret_file)
            self.fix_permissions(target)
            self.artisan('down', '--retry=60')
            self.start()
            self.save('ready')
        except BaseException:
            self.fail_closed('install-failed')
            raise

    def fix_permissions(self, target):
        if self.state['mode'] == 'docker':
            self.compose('run', '--rm', '--no-deps', '-T', '--user', 'root', '--volume',
                         str(self.shared / 'secrets') + ':/run/gaeld-secrets-admin:rw', 'app', 'sh', '-c',
                         'chown -R www-data:www-data storage bootstrap/cache /run/gaeld /run/gaeld-secrets-admin', target=target)
        else:
            self.runner(['chown', '-R', 'www-data:www-data', str(self.shared / 'storage'), str(self.release_dir(target) / 'bootstrap/cache')])

    def preflight_native_services(self):
        for service in ('fpm', 'web', 'horizon', 'scheduler'):
            unit = 'gaeld-' + service + '.service'
            result = self.runner(['systemctl', 'show', unit, '--property=LoadState', '--property=FragmentPath', '--property=DropInPaths'], capture=True, accepted_exit_codes=(0, 1))
            properties = dict(line.split('=', 1) for line in result.splitlines() if '=' in line)
            if properties.get('LoadState') == 'not-found' and not properties.get('FragmentPath') and not properties.get('DropInPaths'):
                continue
            fragment = Path(properties.get('FragmentPath', ''))
            if not fragment.is_file():
                raise OperationError('An existing native service cannot be attributed safely: ' + unit)
            content = {line.strip() for line in fragment.read_text().splitlines() if not line.lstrip().startswith('#')}
            expected = ('WorkingDirectory=' + str(self.root) + '/current' if service in ('horizon', 'scheduler')
                        else ('ExecStart=/usr/sbin/php-fpm8.4 --fpm-config ' + str(self.root) + '/.gaeld/fpm.conf --nodaemonize'
                              if service == 'fpm' else 'ExecStart=/usr/sbin/nginx -c ' + str(self.root) + '/.gaeld/nginx-native.conf'))
            if expected not in content or properties.get('DropInPaths'):
                raise OperationError('Native service ' + unit + ' belongs to another installation. Use a dedicated host; existing services will not be overwritten.')

    def configure_native_web(self, target):
        self.preflight_native_services()
        release = self.release_dir(target)
        inventory = read_json(self.meta / 'releases' / (release.name + '.files.json'))
        configs = {}
        for name in ('fpm.conf', 'nginx-native.conf'):
            relative = 'docker/production/' + name
            content = (release / relative).read_bytes()
            if hashlib.sha256(content).hexdigest() != inventory.get(relative):
                raise OperationError('Native service configuration differs from the verified release: ' + name)
            configs[name] = content.decode().replace('@ROOT@', str(self.root)).replace('@PORT@', str(self.state.get('port', 8080)))
        fpm, nginx = configs['fpm.conf'], configs['nginx-native.conf']

        # Backups can restore an earlier signed release whose templates use loopback.
        legacy_listener = 'listen = 127.0.0.1:9074'
        if legacy_listener in fpm.splitlines():
            fpm = fpm.replace(legacy_listener, 'listen = /run/gaeld-fpm.sock\nlisten.owner = www-data\nlisten.group = www-data\nlisten.mode = 0600')
            nginx = nginx.replace('fastcgi_pass 127.0.0.1:9074;', 'fastcgi_pass unix:/run/gaeld-fpm.sock;')

        write_private_file(self.meta / 'fpm.conf', fpm.encode())
        write_private_file(self.meta / 'nginx-native.conf', nginx.encode())

    def verify_native_socket(self):
        import pwd

        try:
            status = Path('/run/gaeld-fpm.sock').lstat()
        except FileNotFoundError as error:
            raise OperationError('Managed PHP-FPM socket is missing.') from error
        if not stat.S_ISSOCK(status.st_mode) or stat.S_IMODE(status.st_mode) != 0o600 or status.st_uid != pwd.getpwnam('www-data').pw_uid:
            raise OperationError('Managed PHP-FPM socket must be owned by www-data with mode 0600.')

    def install_native_services(self):
        self.preflight_native_services()
        self.runner(['id', 'www-data'])
        self.runner(['chown', '-R', 'www-data:www-data', str(self.shared), str(self.release_dir() / 'bootstrap/cache')])
        for service in ('fpm', 'web', 'horizon', 'scheduler'):
            template = (self.release_dir() / f'docker/production/gaeld-{service}.service').read_text()
            content = template.replace('@ROOT@', str(self.root))
            Path(f'/etc/systemd/system/gaeld-{service}.service').write_text(content)
        self.runner(['systemctl', 'daemon-reload'])
        self.runner(['systemctl', 'enable', 'gaeld-fpm', 'gaeld-web', 'gaeld-horizon', 'gaeld-scheduler'])


def main():
    parser = argparse.ArgumentParser(description='Gäld managed installation and recovery')
    parser.add_argument('command', choices=['install', 'update', 'backup', 'restore', 'doctor', 'resume'])
    parser.add_argument('--root', default=os.environ.get('GAELD_ROOT', os.getcwd()))
    parser.add_argument('--to')
    parser.add_argument('--mode', choices=['docker', 'native'], default='docker')
    parser.add_argument('--release-url', default='https://github.com/Scanix/Gaeld/releases/download')
    parser.add_argument('--trust-key')
    parser.add_argument('--distribution-policy', help='Explicit operator-supplied policy for isolated RC rehearsals; never loaded from a release')
    parser.add_argument('--backup-recipient')
    parser.add_argument('--environment-file')
    parser.add_argument('--admin-secret-file')
    parser.add_argument('--url', default='http://localhost:8080')
    parser.add_argument('--port', type=int, default=8080)
    parser.add_argument('--archive')
    parser.add_argument('--identity-file')
    parser.add_argument('--expected-sha256', help='Only restore the selected encrypted archive digest')
    action = parser.add_mutually_exclusive_group()
    action.add_argument('--preview', action='store_true', help='Verify and describe a restore without stopping writers')
    action.add_argument('--confirm-replace-data', action='store_true')
    args = parser.parse_args()
    if args.command != 'restore' and (args.preview or args.expected_sha256 is not None or args.confirm_replace_data):
        parser.error('--preview, --expected-sha256 and --confirm-replace-data only apply to restore')
    os.umask(0o077)
    installation = Installation(args.root)
    installation.policy_path = args.distribution_policy
    installation.identity_file = args.identity_file
    temporary_admin = None
    try:
        if args.command == 'install' and args.mode == 'native':
            if platform.system() != 'Linux' or os.geteuid() != 0:
                raise OperationError('Native installation supports Linux with systemd and requires root for dedicated services.')
            installation.preflight_native_services()
        installation.admin_secret_file = args.admin_secret_file
        if args.command == 'install' and not args.admin_secret_file:
            if not sys.stdin.isatty():
                raise OperationError('Non-interactive installation requires --admin-secret-file.')
            admin = {'name': input('Administrator name: ').strip(), 'email': input('Administrator email: ').strip(),
                     'organization': input('First company name: ').strip(), 'currency': 'CHF',
                     'locale': input('Language (en/fr/de/it): ').strip()}
            admin['password'] = getpass.getpass('Administrator password (at least 12 characters): ')
            if admin['password'] != getpass.getpass('Confirm password: '):
                raise OperationError('Passwords do not match.')
            handle, temporary_admin = tempfile.mkstemp(prefix='gaeld-admin-', suffix='.json')
            with os.fdopen(handle, 'w') as output:
                json.dump(admin, output)
            os.chmod(temporary_admin, 0o400)
            installation.admin_secret_file = temporary_admin
        with installation.lock():
            installation.release_policy()
            if args.command in ('install', 'update') and not args.to:
                raise OperationError('--to must identify an immutable release.')
            if args.command == 'install':
                installation.install(args.to, args.release_url, args.trust_key or '', args.mode,
                                     args.backup_recipient or '', args.url, args.port, args.environment_file)
            elif args.command == 'update':
                installation.update(args.to, args.release_url, args.trust_key or installation.meta / 'release.pub')
            elif args.command == 'backup':
                print(json.dumps(installation.backup(), indent=2))
            elif args.command == 'restore':
                if not args.archive or not args.identity_file:
                    raise OperationError('Restore requires --archive and --identity-file.')
                plan = installation.restore(Path(args.archive), Path(args.identity_file), args.confirm_replace_data,
                                            preview=args.preview, expected_sha256=args.expected_sha256)
                if args.preview:
                    print(json.dumps(plan, indent=2))
            elif args.command == 'resume':
                installation.resume()
            else:
                installation.doctor()
    except (OperationError, OSError, ValueError) as error:
        record_diagnostics(installation, error)
        print('Gäld: ' + str(error), file=sys.stderr)
        return 1
    finally:
        if temporary_admin:
            Path(temporary_admin).unlink(missing_ok=True)
    return 0


if __name__ == '__main__':
    sys.exit(main())
