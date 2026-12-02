import base64
import json
import unittest

from epic_agent_pilot import BRANCH, HEADING, build_payload


class EpicAgentPilotTest(unittest.TestCase):
    def setUp(self):
        self.document = HEADING + "\n\n" + ("Сценарий проверки. " * 25)

    def test_valid_document_is_encoded_for_fixed_branch(self):
        payload = build_payload(json.dumps({"document": self.document}))
        self.assertEqual(BRANCH, payload["branch"])
        self.assertEqual(self.document.rstrip() + "\n", base64.b64decode(payload["content"]).decode())

    def test_agent_cannot_choose_branch_or_path(self):
        for extra in ("branch", "path", "command", "sha"):
            with self.subTest(extra=extra), self.assertRaises(ValueError):
                build_payload(json.dumps({"document": self.document, extra: "main"}))

    def test_wrong_heading_and_empty_document_are_rejected(self):
        for text in ("", "other\n" + self.document, HEADING + "\n"):
            with self.subTest(text=text[:30]), self.assertRaises(ValueError):
                build_payload(json.dumps({"document": text}))

    def test_invalid_json_and_non_text_are_rejected(self):
        for raw in ("", "{invalid", "[]", '{"document":null}', '{"document":123}'):
            with self.subTest(raw=raw), self.assertRaises(ValueError):
                build_payload(raw)

    def test_oversized_and_control_character_documents_are_rejected(self):
        for text in (self.document + "x" * 20000, self.document + "\x00", self.document + "\x1b"):
            with self.subTest(), self.assertRaises(ValueError):
                build_payload(json.dumps({"document": text}))
