"""CS role-model overlay (no network, no secrets)."""
from __future__ import annotations

import json
import sys
import tempfile
import unittest
from pathlib import Path

sys.path.insert(0, str(Path(__file__).resolve().parents[1]))

from ebay.role_settings import apply_to_env, load  # noqa: E402


class CsRoleSettingsTest(unittest.TestCase):
    def setUp(self) -> None:
        self.dir = tempfile.TemporaryDirectory()
        self.path = Path(self.dir.name) / "role-models.json"

    def tearDown(self) -> None:
        self.dir.cleanup()

    def test_cs_overlay(self) -> None:
        self.path.write_text(
            json.dumps({"version": 1, "roles": {"cs": {"provider": "devin", "model": "fast"}}}),
            encoding="utf-8",
        )
        env: dict = {}
        self.assertEqual(apply_to_env("cs", env, str(self.path)), {"provider": "devin", "model": "fast"})
        self.assertEqual(env["BUYER_CS_PROVIDER"], "devin")
        self.assertEqual(env["DEVIN_CS_MODE"], "fast")

    def test_cs_claude_overlay(self) -> None:
        self.path.write_text(
            json.dumps({"version": 1, "roles": {"cs": {"provider": "anthropic", "model": "claude-test"}}}),
            encoding="utf-8",
        )
        env: dict = {}
        self.assertEqual(
            apply_to_env("cs", env, str(self.path)),
            {"provider": "anthropic", "model": "claude-test"},
        )
        self.assertEqual(env["BUYER_CS_PROVIDER"], "anthropic")
        self.assertEqual(env["ANTHROPIC_CS_MODEL"], "claude-test")
        self.assertNotIn("DEVIN_CS_MODE", env)

    def test_cs_gemini_overlay(self) -> None:
        self.path.write_text(
            json.dumps({"version": 1, "roles": {"cs": {"provider": "gemini", "model": "gemini-cs"}}}),
            encoding="utf-8",
        )
        env: dict = {}
        apply_to_env("cs", env, str(self.path))
        self.assertEqual(env["BUYER_CS_PROVIDER"], "gemini")
        self.assertEqual(env["GEMINI_CS_MODEL"], "gemini-cs")
        self.assertNotIn("DEVIN_CS_MODE", env)

    def test_missing_file(self) -> None:
        self.assertIsNone(load(str(self.path)))
        self.assertEqual(apply_to_env("cs", {}, str(self.path)), {})


if __name__ == "__main__":
    unittest.main()
