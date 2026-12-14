#!/usr/bin/env python3
"""Schedule one managed capture and track verified rclone copies in a private operator catalog."""

import argparse
import datetime
import json
import os
from pathlib import Path
import re
import shutil
import subprocess
import sys
import tempfile
import time

from manage import Installation, OperationError, digest, read_json, write_json


def transfer(source, destination):
    # Use a named remote. Credentials belong in the operator's rclone configuration.
    subprocess.run(['rclone', 'copyto', '--immutable', '--', str(source), str(destination)], check=True)


def download(point, directory):
    name = point['archive']
    if not re.fullmatch(r'\d{8}T\d{6}-[0-9a-f]{8}\.tar\.age', name):
        raise OperationError('Invalid managed archive name.')
    for suffix, key in (('', 'sha256'), ('.json', 'receipt_sha256')):
        destination = directory / (name + suffix)
        transfer(point['remote'] + '/' + name + suffix, destination)
        if digest(destination) != point[key]:
            raise OperationError('Off-site readback failed. Check the destination and retry the capture.')
    return directory / name


def publish(backup, remote, catalog, elapsed):
    archive = Path(backup['path'])
    receipt = Path(str(archive) + '.json')
    if read_json(receipt) != backup or digest(archive) != backup['sha256']:
        raise OperationError('Local recovery archive or receipt changed.')
    point = {key: backup[key] for key in ('created_at', 'verified_at', 'sha256', 'version')}
    point.update(remote=remote, archive=archive.name, receipt_sha256=digest(receipt), backup_seconds=elapsed)
    for source in (archive, receipt):
        transfer(source, remote + '/' + source.name)
    with tempfile.TemporaryDirectory() as temporary:
        download(point, Path(temporary))
    point['copy_verified_at'] = datetime.datetime.now(datetime.timezone.utc).isoformat()
    write_json(catalog / (backup['sha256'] + '.json'), point)
    return point


def status(catalog, remote):
    points = [read_json(path) for path in catalog.glob('*.json') if re.fullmatch(r'[0-9a-f]{64}', path.stem)]
    points = [point for point in points if point['remote'] == remote]
    if not points:
        raise OperationError('No verified off-site copies recorded for this remote.')

    def latest(key):
        return max(points, key=lambda point: datetime.datetime.fromisoformat(point[key]))

    return {'newest_capture': latest('created_at'), 'last_verified_copy': latest('copy_verified_at')}


def main():
    parser = argparse.ArgumentParser(description=__doc__)
    parser.add_argument('--catalog', required=True, type=Path, help='Private, trusted, independently backed up directory')
    parser.add_argument('--remote', required=True, help='Named rclone destination such as vault:bucket/gaeld')
    commands = parser.add_subparsers(dest='command', required=True)
    capture = commands.add_parser('capture', help='Pause writers for a fresh managed backup, then copy after restart')
    capture.add_argument('--root', required=True, type=Path)
    commands.add_parser('status', help='Show the newest recorded recovery point and last verified transfer')
    fetch = commands.add_parser('fetch', help='Fetch and verify one selected copy without restoring it')
    fetch.add_argument('--sha256', required=True)
    fetch.add_argument('--directory', required=True, type=Path)
    args = parser.parse_args()
    os.umask(0o077)
    remote = args.remote.rstrip('/')
    if not re.fullmatch(r'[a-zA-Z0-9][a-zA-Z0-9_.-]*:[a-zA-Z0-9][a-zA-Z0-9/_.-]*', remote) or '..' in remote:
        parser.error('Use a configured rclone remote and a dedicated bucket or prefix.')
    try:
        if args.command != 'status' and not shutil.which('rclone'):
            raise OperationError('Install rclone before copying or fetching a recovery archive.')
        if args.command == 'capture':
            if not (args.root / '.gaeld/state.json').is_file():
                raise OperationError('Choose an initialized managed installation.')
            if not args.catalog.is_dir() or not os.access(args.catalog, os.W_OK):
                raise OperationError('Mount the private recovery catalog before capturing a backup.')
            installation = Installation(args.root)
            with installation.lock():
                installation.release_policy()
                started = time.monotonic()
                backup = installation.backup()
                elapsed = round(time.monotonic() - started, 3)
            result = publish(backup, remote, args.catalog, elapsed)
        elif args.command == 'status':
            result = status(args.catalog, remote)
        else:
            if not re.fullmatch(r'[a-f0-9]{64}', args.sha256):
                parser.error('Select an exact archive SHA-256 from the trusted catalog.')
            point = read_json(args.catalog / (args.sha256 + '.json'))
            if point['remote'] != remote or point['sha256'] != args.sha256:
                raise OperationError('The catalog entry differs from the selected recovery point.')
            args.directory.mkdir(mode=0o700)
            archive = download(point, args.directory.resolve())
            result = {'path': str(archive), 'sha256': point['sha256'], 'created_at': point['created_at']}
        print(json.dumps(result, indent=2))
        return 0
    except (OSError, ValueError, KeyError, OperationError, subprocess.CalledProcessError) as error:
        print(f'Gäld off-site backup: {error}', file=sys.stderr)
        return 1


if __name__ == '__main__':
    sys.exit(main())
