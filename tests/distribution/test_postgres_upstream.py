"""A mirror must supply the pinned PostgreSQL index and the exact upstream executables."""
from pathlib import Path
import re
import subprocess
import sys
import unittest
from unittest.mock import patch

sys.path.insert(0, str(Path(__file__).resolve().parents[2] / "scripts/distribution"))
import qualify_native as native
sys.path.pop(0)


class PostgresUpstreamTest(unittest.TestCase):
    def verify(self, mirror_available, changed=False):
        hashes = "".join("a" * 64 + "  " + path + "\n" for path in native.POSTGRES_BINARIES)
        packages = "\n".join(f"{k} {v}" for k, v in native.POSTGRES_SECURITY_PACKAGES.items())
        failure = None if mirror_available else subprocess.CalledProcessError(1, ["docker", "pull"])
        with patch.object(native, "run", side_effect=failure) as pull, patch.object(
            native, "output", side_effect=[hashes, hashes.replace("aaa", "bbb") if changed else hashes, packages]
        ) as output:
            receipt = native.verify_postgres_image("candidate", "arm64")
        mirror = native.POSTGRES_BASE.replace("docker.io/", "mirror.gcr.io/", 1)
        pull.assert_called_once_with("docker", "pull", "--platform", "linux/arm64", mirror)
        expected = mirror if mirror_available else native.POSTGRES_BASE
        self.assertEqual(output.call_args_list[1].args[-4:], (expected, *native.POSTGRES_BINARIES))
        self.assertEqual(receipt["upstream"], native.POSTGRES_BASE)

    def test_security_packages_follow_the_install_arguments(self):
        recipe = (native.ROOT / "docker/production/postgres.Dockerfile").read_text()
        arguments = recipe.split("set --", 1)[1].split(";", 1)[0]
        selected = re.findall(r"'([a-z0-9-]+)=([0-9][^']*)'", arguments)
        self.assertEqual(len(selected), len(native.POSTGRES_SECURITY_PACKAGES))
        self.assertEqual(dict(selected), native.POSTGRES_SECURITY_PACKAGES)
        self.assertIn('--only-upgrade "$@"', recipe)
        self.assertIn(r"""printf '%s\n' "$@" | cut -d= -f1 > /tmp/packages.allowed""", recipe)
        self.assertIn("for phase in before after", recipe)
        self.assertIn("cmp /tmp/unchanged.before /tmp/unchanged.after", recipe)

    def test_stale_account_packages_are_rejected_on_each_architecture(self):
        hashes = "".join("a" * 64 + "  " + path + "\n" for path in native.POSTGRES_BINARIES)
        for arch in native.HOSTS:
            for name in ("login", "passwd"):
                with self.subTest(arch=arch, name=name):
                    stale = {**native.POSTGRES_SECURITY_PACKAGES, name: "1:4.13.1+dfsg1-0"}
                    installed = "\n".join(f"{key} {value}" for key, value in stale.items())
                    with patch.object(native, "run"), patch.object(
                        native, "output", side_effect=[hashes, hashes, installed]
                    ):
                        with self.assertRaisesRegex(ValueError, "security packages"):
                            native.verify_postgres_image("candidate", arch)

    def test_pinned_mirror_and_official_fallback(self):
        for available in (True, False):
            with self.subTest(mirror=available):
                self.verify(available)

    def test_binary_mismatch_remains_fatal(self):
        for available in (True, False):
            with self.subTest(mirror=available), self.assertRaisesRegex(ValueError, "executables differ"):
                self.verify(available, changed=True)
