#!/usr/bin/env python3
"""Fail-closed DEV deploy gate; never emit configuration or secret values."""
import hmac
import ipaddress
import json
import os
from pathlib import Path
import re
import stat
import sys

KEYS = {
    "APP_ENV", "APP_URL", "TELEGRAM_UPDATES_TRANSPORT", "TELEGRAM_BOT_TOKEN",
    "TELEGRAM_BOT_USERNAME", "TELEGRAM_MAIN_CHAT_ID", "TELEGRAM_WEBHOOK_SECRET",
    "TELEGRAM_DEV_BOT_ID", "TELEGRAM_DEV_ALLOWED_CHAT_IDS",
    "TELEGRAM_API_BASE_URL", "TELEGRAM_API_IP", "TELEGRAM_HTTP_PROXY",
    "TELEGRAM_QUEUE_CONNECTION", "TELEGRAM_QUEUE_INBOUND", "TELEGRAM_QUEUE_BACKGROUND",
}
ID = re.compile(r"-?[1-9][0-9]*")

def require(condition):
    if not condition:
        raise ValueError("invalid DEV Telegram deployment configuration")

def protected(path):
    info = path.lstat()
    require(stat.S_ISREG(info.st_mode) and stat.S_IMODE(info.st_mode) == 0o600
            and info.st_uid == os.getuid())
    return path.read_text(encoding="utf-8")

def env_values(path):
    values = {}
    for line in path.read_text(encoding="utf-8").splitlines():
        match = re.match(r"^\s*(?:export\s+)?([A-Za-z_][A-Za-z0-9_]*)\s*=(.*)$", line)
        if not match or match[1] not in KEYS:
            continue
        key, value = match.groups()
        require(key not in values)
        # Activation writes canonical, unquoted values. Do not interpret shell syntax.
        values[key] = value.strip()
    return values

def validate(env_path, approval_dir):
    env = env_values(env_path)
    require(env.get("APP_ENV") == "staging" and env.get("APP_URL") == "https://dev.mskba.ru")
    mode = env.get("TELEGRAM_UPDATES_TRANSPORT")
    if mode == "disabled":
        return "disabled"
    require(mode == "webhook")
    approval = json.loads(protected(approval_dir / "telegram-approval.json"))
    require(isinstance(approval, dict) and set(approval) == {"bot_id", "allowed_chat_ids"})
    bot_id = approval["bot_id"]
    require(isinstance(bot_id, str) and re.fullmatch(r"[1-9][0-9]*", bot_id))
    require(env.get("TELEGRAM_DEV_BOT_ID") == bot_id)
    token = env.get("TELEGRAM_BOT_TOKEN", "")
    require(re.fullmatch(r"[0-9]+:[A-Za-z0-9_-]+", token) and token.startswith(bot_id + ":"))
    require(hmac.compare_digest(token, protected(approval_dir / "telegram-token").strip()))
    require(env.get("TELEGRAM_BOT_USERNAME", "").lower() == "mskba_dev_bot")
    ids = approval["allowed_chat_ids"]
    require(isinstance(ids, list) and all(isinstance(i, str) and ID.fullmatch(i) for i in ids))
    require(len(ids) == len(set(ids)) and any(i.startswith("-") for i in ids)
            and any(not i.startswith("-") for i in ids))
    actual = [i.strip() for i in env.get("TELEGRAM_DEV_ALLOWED_CHAT_IDS", "").split(",")]
    require(len(actual) == len(ids) and set(actual) == set(ids))
    main_chat = env.get("TELEGRAM_MAIN_CHAT_ID", "")
    require(main_chat.startswith("-") and main_chat in ids)
    require(re.fullmatch(r"[A-Za-z0-9_-]{32,256}", env.get("TELEGRAM_WEBHOOK_SECRET", "")))
    require(env.get("TELEGRAM_API_BASE_URL", "https://api.telegram.org") == "https://api.telegram.org")
    require(not env.get("TELEGRAM_HTTP_PROXY"))
    pin = ipaddress.ip_address(env.get("TELEGRAM_API_IP", ""))
    require(pin.version == 4 and pin.is_global)
    # Never drain the historical Telegram queues when enabling a fresh DEV bot.
    require(env.get("TELEGRAM_QUEUE_CONNECTION") == "telegram_dev")
    require(env.get("TELEGRAM_QUEUE_INBOUND") == "telegram-dev-inbound")
    require(env.get("TELEGRAM_QUEUE_BACKGROUND") == "telegram-dev-background")
    return "approved webhook"

if __name__ == "__main__":
    try:
        if len(sys.argv) != 3:
            raise ValueError("arguments")
        mode = validate(Path(sys.argv[1]), Path(sys.argv[2]))
    except (OSError, ValueError, TypeError, UnicodeError, KeyError):
        print("DEV Telegram transport: REJECTED", file=sys.stderr)
        sys.exit(1)
    print("DEV Telegram transport: " + mode)
