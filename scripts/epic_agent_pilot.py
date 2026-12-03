"""Fail-closed document-only publisher contract for the #1221 pilot."""
import base64
import json
import os
from pathlib import Path
import sys

HEADING = "# Epic #1202 — Приглашения: матрица E2E-приёмки"
BRANCH = "agent/1202-qa-matrix"
MAX_DOCUMENT_BYTES = 20_000
MAX_OUTPUT_BYTES = 60_000


def build_payload(raw: str) -> dict:
    if len(raw.encode("utf-8")) > MAX_OUTPUT_BYTES:
        raise ValueError("Output exceeds pilot limit")
    data = json.loads(raw)
    if not isinstance(data, dict) or set(data) != {"document"}:
        raise ValueError("Unexpected output schema")
    document = data["document"]
    if not isinstance(document, str):
        raise ValueError("Document must be text")
    document = document.replace("\r\n", "\n").rstrip() + "\n"
    if not document.startswith(HEADING + "\n"):
        raise ValueError("Unexpected document heading")
    if any(ord(char) < 32 and char not in "\n\t" for char in document):
        raise ValueError("Control characters in document")
    encoded = document.encode("utf-8")
    if not 250 <= len(encoded) <= MAX_DOCUMENT_BYTES:
        raise ValueError("Document outside pilot size bounds")
    return {
        "message": "docs(#1204): propose invitation E2E acceptance matrix",
        "branch": BRANCH,
        "content": base64.b64encode(encoded).decode("ascii"),
    }


def main() -> int:
    if len(sys.argv) != 2:
        return 2
    try:
        payload = build_payload(os.environ.get("AGENT_OUTPUT", ""))
        Path(sys.argv[1]).write_text(json.dumps(payload), encoding="utf-8")
    except (ValueError, OSError, UnicodeError):
        print("Invalid agent document; publication aborted.", file=sys.stderr)
        return 1
    return 0


if __name__ == "__main__":
    raise SystemExit(main())
