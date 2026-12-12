import importlib.util
import json
from pathlib import Path
import tempfile
import unittest

spec = importlib.util.spec_from_file_location("gate", Path(__file__).with_name("check-dev-telegram-transport.py"))
gate = importlib.util.module_from_spec(spec)
spec.loader.exec_module(gate)

class DevTelegramTransportTest(unittest.TestCase):
    def setUp(self):
        self.temp = tempfile.TemporaryDirectory()
        self.addCleanup(self.temp.cleanup)
        self.root = Path(self.temp.name)
        self.env = self.root / ".env"
        self.values = {
            "APP_ENV": "staging", "APP_URL": "https://dev.mskba.ru",
            "TELEGRAM_UPDATES_TRANSPORT": "webhook",
            "TELEGRAM_BOT_TOKEN": "123456:example-token",
            "TELEGRAM_BOT_USERNAME": "mskba_dev_bot",
            "TELEGRAM_DEV_BOT_ID": "123456",
            "TELEGRAM_DEV_ALLOWED_CHAT_IDS": "-100123,777",
            "TELEGRAM_MAIN_CHAT_ID": "-100123",
            "TELEGRAM_WEBHOOK_SECRET": "x" * 40,
            "TELEGRAM_API_IP": "149.154.167.220",
            "TELEGRAM_QUEUE_CONNECTION": "telegram_dev",
            "TELEGRAM_QUEUE_INBOUND": "telegram-dev-inbound",
            "TELEGRAM_QUEUE_BACKGROUND": "telegram-dev-background",
        }
        self.protected("telegram-token", "123456:example-token")
        self.protected("telegram-approval.json", json.dumps(
            {"bot_id": "123456", "allowed_chat_ids": ["-100123", "777"]}))

    def protected(self, name, content):
        path = self.root / name
        path.write_text(content)
        path.chmod(0o600)

    def validate(self, **overrides):
        values = self.values | overrides
        self.env.write_text("\n".join(f"{key}={value}" for key, value in values.items()))
        return gate.validate(self.env, self.root)

    def test_disabled_needs_no_approval(self):
        (self.root / "telegram-approval.json").unlink()
        self.assertEqual(self.validate(TELEGRAM_UPDATES_TRANSPORT="disabled"), "disabled")

    def test_approved_webhook(self):
        self.assertEqual(self.validate(), "approved webhook")

    def test_reject_unsafe_configuration(self):
        for overrides in [
            {"TELEGRAM_UPDATES_TRANSPORT": "polling"},
            {"APP_ENV": "production"},
            {"APP_URL": "https://mskba.ru"},
            {"TELEGRAM_BOT_TOKEN": "123456:other-token"},
            {"TELEGRAM_BOT_TOKEN": "987654:other-token"},
            {"TELEGRAM_DEV_BOT_ID": "987654"},
            {"TELEGRAM_DEV_ALLOWED_CHAT_IDS": "-100123,777,888"},
            {"TELEGRAM_DEV_ALLOWED_CHAT_IDS": "-100123"},
            {"TELEGRAM_MAIN_CHAT_ID": "-100999"},
            {"TELEGRAM_WEBHOOK_SECRET": ""},
            {"TELEGRAM_API_BASE_URL": "https://example.com"},
            {"TELEGRAM_API_IP": "127.0.0.1"},
            {"TELEGRAM_QUEUE_CONNECTION": "redis"},
            {"TELEGRAM_QUEUE_INBOUND": "telegram-inbound"},
            {"TELEGRAM_QUEUE_BACKGROUND": "telegram-background"},
        ]:
            with self.subTest(field=next(iter(overrides))), self.assertRaises(ValueError):
                self.validate(**overrides)

    def test_reject_missing_or_unprotected_approval(self):
        approval = self.root / "telegram-approval.json"
        approval.chmod(0o644)
        with self.assertRaises(ValueError):
            self.validate()
        approval.unlink()
        with self.assertRaises(OSError):
            self.validate()

    def test_duplicate_transport_rejected(self):
        self.validate()
        with self.env.open("a") as out:
            out.write("\nTELEGRAM_UPDATES_TRANSPORT=disabled\n")
        with self.assertRaises(ValueError):
            gate.validate(self.env, self.root)
