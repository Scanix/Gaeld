import contextlib
import datetime
import importlib.util
import io
import json
import os
from pathlib import Path
import shutil
import sys
import tempfile
import unittest
from unittest.mock import patch

MODULE = Path(__file__).resolve().parents[2] / 'scripts/distribution/offsite.py'
spec = importlib.util.spec_from_file_location('offsite', MODULE)
offsite = importlib.util.module_from_spec(spec)
with patch.object(sys, 'path', [str(MODULE.parent), *sys.path]):
    spec.loader.exec_module(offsite)


class OffsiteTest(unittest.TestCase):
    def setUp(self):
        self.temporary = tempfile.TemporaryDirectory()
        self.addCleanup(self.temporary.cleanup)
        self.root = Path(self.temporary.name)
        self.remote = 'fixture:bucket/archive'
        self.catalog = self.root / 'points'
        self.catalog.mkdir()
        self.store = self.root / 'store'
        self.store.mkdir()
        self.archive = self.root / '20261210T070000-deadbeef.tar.age'
        self.archive.write_bytes(b'encrypted fixture')
        self.backup = {'path': str(self.archive), 'sha256': offsite.digest(self.archive), 'version': '3.12.3',
                       'created_at': '2026-12-10T07:00:00+00:00', 'verified_at': '2026-12-10T07:02:00+00:00'}
        self.receipt = Path(str(self.archive) + '.json')
        self.receipt.write_text(json.dumps(self.backup))

    def transfer(self, source, destination):
        for name in (source, destination):
            if isinstance(name, str):
                self.assertTrue(name.startswith(self.remote + '/'))
        source = self.store / Path(source).name if isinstance(source, str) else source
        destination = self.store / Path(destination).name if isinstance(destination, str) else destination
        shutil.copyfile(source, destination)

    def test_delayed_copy_does_not_advance_the_recovery_point(self):
        with patch.object(offsite, 'transfer', side_effect=self.transfer):
            older = offsite.publish(self.backup, self.remote, self.catalog, 2.5)
        newer = {**older, 'created_at': '2026-12-11T07:00:00+00:00', 'sha256': 'a' * 64,
                 'copy_verified_at': (datetime.datetime.fromisoformat(older['copy_verified_at'])
                                      - datetime.timedelta(seconds=1)).isoformat()}
        (self.catalog / (newer['sha256'] + '.json')).write_text(json.dumps(newer))
        report = offsite.status(self.catalog, self.remote)
        self.assertEqual(newer, report['newest_capture'])
        self.assertEqual(older, report['last_verified_copy'])
        with self.assertRaisesRegex(offsite.OperationError, 'No verified'):
            offsite.status(self.catalog, 'different:bucket')

    def test_corrupt_or_partial_round_trip_cannot_publish_success(self):
        for corrupt in (self.archive.name, self.receipt.name):
            def corrupt_readback(source, destination):
                self.transfer(source, destination)
                if isinstance(source, str) and source.endswith(corrupt):
                    destination.write_text('truncated')

            with patch.object(offsite, 'transfer', side_effect=corrupt_readback):
                with self.assertRaisesRegex(offsite.OperationError, 'readback failed'):
                    offsite.publish(self.backup, self.remote, self.catalog, 3)
            self.assertEqual([], list(self.catalog.iterdir()))

    def test_modified_local_receipt_is_never_uploaded(self):
        self.receipt.write_text('{}')
        with patch.object(offsite, 'transfer') as transfer:
            with self.assertRaisesRegex(offsite.OperationError, 'Local'):
                offsite.publish(self.backup, self.remote, self.catalog, 1)
            transfer.assert_not_called()

    def test_failed_fresh_capture_never_copies_an_older_backup(self):
        meta = self.root / '.gaeld'
        meta.mkdir()
        (meta / 'state.json').write_text(json.dumps({'backup': self.backup}))
        args = ['offsite', '--remote', self.remote, '--catalog', str(self.catalog), 'capture', '--root', str(self.root)]
        previous = os.umask(0o077)
        self.addCleanup(os.umask, previous)
        with patch.object(sys, 'argv', args), patch.object(shutil, 'which', return_value='/bin/rclone'), \
                patch.object(offsite.Installation, 'backup', side_effect=offsite.OperationError('capture failed')), \
                patch.object(offsite, 'publish') as publish, contextlib.redirect_stderr(io.StringIO()):
            self.assertEqual(1, offsite.main())
            publish.assert_not_called()

    @unittest.skipUnless(shutil.which('rclone'), 'Requires rclone for a real local round trip')
    def test_real_rclone_copy_and_explicit_fetch_use_both_digests(self):
        config = self.root / 'rclone.conf'
        config.write_text(f'[fixture]\ntype = alias\nremote = {self.store}\n')
        target = self.root / 'restore'
        args = ['offsite', '--remote', self.remote, '--catalog', str(self.catalog), 'fetch',
                '--sha256', self.backup['sha256'], '--directory', str(target)]
        previous = os.umask(0o077)
        self.addCleanup(os.umask, previous)
        with patch.dict(os.environ, {'RCLONE_CONFIG': str(config)}, clear=False):
            point = offsite.publish(self.backup, self.remote, self.catalog, 3)
            with patch.object(sys, 'argv', args), contextlib.redirect_stdout(io.StringIO()) as result:
                self.assertEqual(0, offsite.main())
            self.assertEqual(self.archive.read_bytes(), Path(json.loads(result.getvalue())['path']).read_bytes())
            self.assertEqual(point['receipt_sha256'], offsite.digest(target / self.receipt.name))
