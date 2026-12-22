"""Keep the development and production build tools aligned with the lockfile."""
import json
from pathlib import Path
import re
import unittest

ROOT = Path(__file__).resolve().parents[2]


class FrontendImageTest(unittest.TestCase):
    def test_images_and_ci_use_the_package_manager_version_from_the_project(self):
        manager = json.loads((ROOT / "package.json").read_text())["packageManager"]
        self.assertRegex(manager, r"^pnpm@\d+\.\d+\.\d+$")
        for path, command in [
            ("docker/php/Dockerfile", "npm install -g"),
            ("docker/production/Dockerfile", "corepack prepare"),
            (".github/workflows/ci.yml", "corepack prepare"),
        ]:
            with self.subTest(path=path):
                tools = re.findall(re.escape(command) + r"\s+(pnpm\S*)", (ROOT / path).read_text())
                self.assertTrue(tools)
                self.assertEqual(set(tools), {manager})

    def test_image_build_suppresses_maps_and_rejects_leftovers(self):
        recipe = (ROOT / "docker/production/Dockerfile").read_text()
        frontend = recipe.split("FROM php:", 1)[0]
        self.assertIn("SENTRY_AUTH_TOKEN='' pnpm build --sourcemap false", frontend)
        self.assertIn("find public/build -iname '*.map'", frontend)
        self.assertIn('test -z "$maps"', frontend)
        for name in ("nginx.conf", "nginx-native.conf"):
            web = (ROOT / "docker/production" / name).read_text()
            self.assertIn(r"location ~* ^/build/.*\.map$ { return 404; }", web)
