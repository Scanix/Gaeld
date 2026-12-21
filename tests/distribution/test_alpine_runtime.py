"""Distribution runs must check Alpine's branch-specific security updates on the installed images."""
from pathlib import Path
import re
import subprocess
import sys
import unittest
from unittest.mock import patch

sys.path.insert(0, str(Path(__file__).resolve().parents[2] / "scripts/distribution"))
import qualify_native as native
sys.path.pop(0)


class AlpineRuntimeTest(unittest.TestCase):
    def test_redis_packages_match_the_signed_package_recipe(self):
        recipe = (native.ROOT / "docker/production/redis.Dockerfile").read_text()
        entries = re.findall(r"\./([a-z0-9_-]+)-([0-9][0-9.a-z-]+)\.apk\b", recipe)
        self.assertEqual(len(entries), 6)
        self.assertEqual(dict(entries), native.REDIS_SECURITY_PACKAGES)
        for name in ("busybox", "busybox-binsh", "ssl_client"):
            self.assertEqual(dict(entries)[name], "1.37.0-r24")
        for arch, version in (("amd64", "3.22.8"), ("arm64", "3.22.8")):
            with self.subTest(arch=arch), patch.object(native, "output", return_value=version), patch.object(native, "run") as run:
                native.verify_alpine_packages("candidate", arch, "redis")
                self.assertEqual(set(run.call_args.args[-6:]), {f"{k}={v}" for k, v in entries})
                self.assertIn("linux/" + arch, run.call_args.args)

    def test_nginx_requires_the_correct_minimum_for_the_web_image(self):
        with patch.object(native, "output", return_value="3.24.4"), patch.object(native, "run") as run:
            native.verify_alpine_packages("candidate", "arm64", "web")
            self.assertEqual(run.call_args.args[-3:], (
                "busybox>=1.37.0-r35", "busybox-binsh>=1.37.0-r35", "ssl_client>=1.37.0-r35",
            ))

    def test_wrong_branch_or_missing_fix_fails_qualification(self):
        for role, branch, other in (("redis", "3.22.8", "3.24.4"), ("web", "3.24.4", "3.22.8")):
            with self.subTest(role=role), patch.object(native, "output", return_value=other), patch.object(native, "run") as run:
                with self.assertRaisesRegex(ValueError, "Alpine release"):
                    native.verify_alpine_packages("candidate", "amd64", role)
                run.assert_not_called()
            missing = subprocess.CalledProcessError(1, ["apk", "info"])
            with self.subTest(role=role), patch.object(native, "output", return_value=branch), patch.object(native, "run", side_effect=missing):
                with self.assertRaises(subprocess.CalledProcessError):
                    native.verify_alpine_packages("candidate", "arm64", role)

    def test_unrecognized_image_is_rejected_before_running_docker(self):
        with patch.object(native, "output") as output, patch.object(native, "run") as run:
            with self.assertRaisesRegex(ValueError, "Unknown Alpine image"):
                native.verify_alpine_packages("candidate", "arm64", "app")
            output.assert_not_called()
            run.assert_not_called()
