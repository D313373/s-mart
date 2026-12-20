"""Claude CS client (offline; fake Messages API)."""

from __future__ import annotations

import json
import sys
import unittest
from pathlib import Path

sys.path.insert(0, str(Path(__file__).resolve().parents[1]))

from ebay import buyer_cs  # noqa: E402


class AnthropicCsTest(unittest.TestCase):
    def test_create_parses_structured_reply(self) -> None:
        calls = []

        def fake(method, url, body):
            calls.append((method, url, body))
            return 200, {
                "content": [
                    {
                        "type": "text",
                        "text": json.dumps(
                            {
                                "category": "routine",
                                "send": True,
                                "reply": "Yes, it is compatible.",
                                "reason": "spec question",
                            }
                        ),
                    }
                ]
            }

        client = buyer_cs.AnthropicClient("key", "claude-test", "https://api.test", http=fake)
        sid = client.create("prompt", "title", {"ANTHROPIC_CS_MODEL": "claude-test"})
        self.assertTrue(sid.startswith("anthropic-"))
        outcome, out = client.result(sid)
        self.assertEqual(outcome, "done")
        self.assertEqual(out, {"category": "routine", "send": True, "reply": "Yes, it is compatible.", "reason": "spec question"})
        self.assertEqual(calls[0][0], "POST")
        self.assertTrue(calls[0][1].endswith("/v1/messages"))
        self.assertEqual(calls[0][2]["model"], "claude-test")
        self.assertIn("Return ONLY one JSON object", calls[0][2]["messages"][0]["content"])
        client.archive(sid)
        self.assertEqual(client.result(sid)[0], "failed")

    def test_json_fence_and_unknown_category(self) -> None:
        out = buyer_cs._extract_json_object('```json\n{"category":"not-a-category","send":false,"reply":"x","reason":"y"}\n```')
        self.assertEqual(out["category"], "other_needs_human")
        self.assertFalse(out["send"])

    def test_bad_reply_raises(self) -> None:
        client = buyer_cs.AnthropicClient("key", "m", "https://api.test", http=lambda *a: (200, {"content": [{"type": "text", "text": "no json"}]}))
        with self.assertRaises(ValueError):
            client.create("p", "t", {})

    def test_http_error_raises_without_leaking_key(self) -> None:
        client = buyer_cs.AnthropicClient("secret-key", "m", "https://api.test", http=lambda *a: (401, {"detail": "unauthorized"}))
        with self.assertRaises(RuntimeError) as cm:
            client.create("p", "t", {})
        self.assertIn("401", str(cm.exception))
        self.assertNotIn("secret-key", str(cm.exception))


class GeminiCsTest(unittest.TestCase):
    def test_create_parses_structured_reply(self) -> None:
        calls = []

        def fake(method, url, body):
            calls.append((method, url, body))
            return 200, {
                "candidates": [
                    {
                        "content": {
                            "parts": [
                                {
                                    "text": json.dumps(
                                        {
                                            "category": "haggle",
                                            "send": True,
                                            "reply": "I can do $80.",
                                            "reason": "counter",
                                        }
                                    )
                                }
                            ]
                        }
                    }
                ]
            }

        client = buyer_cs.GeminiClient("gkey", "gemini-test", "https://api.test", http=fake)
        sid = client.create("prompt", "title", {"GEMINI_CS_MODEL": "gemini-test"})
        self.assertTrue(sid.startswith("gemini-"))
        outcome, out = client.result(sid)
        self.assertEqual(outcome, "done")
        self.assertEqual(out["category"], "haggle")
        self.assertTrue(out["send"])
        self.assertIn("generateContent", calls[0][1])
        self.assertEqual(calls[0][2]["contents"][0]["parts"][0]["text"][:10], "prompt\n\nRe")
        client.archive(sid)
        self.assertEqual(client.result(sid)[0], "failed")

    def test_bad_reply_raises(self) -> None:
        client = buyer_cs.GeminiClient("k", "m", "https://api.test", http=lambda *a: (200, {"candidates": [{"content": {"parts": [{"text": "no json"}]}}]}))
        with self.assertRaises(ValueError):
            client.create("p", "t", {})


class ClineCsTest(unittest.TestCase):
    def test_create_parses_structured_reply(self) -> None:
        calls = []

        def fake(method, url, body):
            calls.append((method, url, body))
            return 200, {
                "choices": [
                    {
                        "message": {
                            "content": json.dumps(
                                {
                                    "category": "shipping_restricted",
                                    "send": True,
                                    "reply": "We only ship to US addresses.",
                                    "reason": "freight forwarder",
                                }
                            )
                        }
                    }
                ]
            }

        client = buyer_cs.ClineClient("ckey", "anthropic/claude-sonnet-4-6", "https://api.test/api/v1", http=fake)
        sid = client.create("prompt", "title", {"CLINE_CS_MODEL": "openai/gpt-4o"})
        self.assertTrue(sid.startswith("cline-"))
        self.assertEqual(client.result(sid), ("done", {
            "category": "shipping_restricted", "send": True,
            "reply": "We only ship to US addresses.", "reason": "freight forwarder",
        }))
        self.assertTrue(calls[0][1].endswith("/chat/completions"))
        self.assertEqual(calls[0][2]["model"], "openai/gpt-4o")
        self.assertFalse(calls[0][2]["stream"])

    def test_bad_reply_raises(self) -> None:
        client = buyer_cs.ClineClient("k", "m", "https://api.test/api/v1", http=lambda *a: (200, {"choices": [{"message": {"content": "not json"}}]}))
        with self.assertRaises(ValueError):
            client.create("p", "t", {})


class ClineCliCsTest(unittest.TestCase):
    def test_create_parses_structured_reply(self) -> None:
        def fake_run(prompt: str, model: str = "", timeout_s: float = 300.0) -> str:
            self.assertIn("Return ONLY one JSON object", prompt)
            return json.dumps({"category": "routine", "send": True, "reply": "Yes, it fits.", "reason": "spec"})

        client = buyer_cs.ClineCliClient(binary="cline", run=fake_run)
        sid = client.create("prompt", "title", {"CLINE_CLI_CS_MODEL": "openai/gpt-4o"})
        self.assertTrue(sid.startswith("cline_cli-"))
        self.assertEqual(
            client.result(sid),
            ("done", {"category": "routine", "send": True, "reply": "Yes, it fits.", "reason": "spec"}),
        )
        client.archive(sid)
        self.assertEqual(client.result(sid)[0], "failed")

    def test_bad_reply_raises(self) -> None:
        client = buyer_cs.ClineCliClient(binary="cline", run=lambda p, model="", timeout_s=300.0: "not json")
        with self.assertRaises(ValueError):
            client.create("p", "t", {})


if __name__ == "__main__":
    unittest.main()
