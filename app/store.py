"""Conversation logs (JSONL, one file per day) and callback requests (handover queue).

Logs are what the weekly review reads. They contain personal data (names,
phone numbers), so keep the data/ directory private and set a retention period
that matches the business's privacy obligations.
"""
from __future__ import annotations

import datetime as dt
import json
import os
import sqlite3
import threading
import urllib.request
import uuid
from pathlib import Path


class Store:
    def __init__(self, data_dir: str):
        self.dir = Path(data_dir)
        (self.dir / "logs").mkdir(parents=True, exist_ok=True)
        self._lock = threading.Lock()
        self.db = sqlite3.connect(self.dir / "callbacks.db", check_same_thread=False)
        self.db.execute("""CREATE TABLE IF NOT EXISTS callbacks (
            id TEXT PRIMARY KEY, created TEXT, session_id TEXT, name TEXT, phone TEXT,
            reason TEXT, urgency TEXT, preferred_time TEXT, status TEXT DEFAULT 'open')""")
        self.db.commit()
        self.webhook = os.environ.get("HANDOVER_WEBHOOK_URL")  # e.g. a Slack/Teams incoming webhook

    def log(self, session_id: str, event: str, **data) -> None:
        now = dt.datetime.now(dt.timezone.utc)
        rec = {"ts": now.isoformat(timespec="seconds"), "session_id": session_id, "event": event, **data}
        with self._lock, open(self.dir / "logs" / f"{now.date().isoformat()}.jsonl", "a") as f:
            f.write(json.dumps(rec, default=str) + "\n")

    def add_callback(self, session_id: str, name: str, phone: str, reason: str,
                     urgency: str, preferred_time: str | None) -> str:
        cb_id = "CB-" + uuid.uuid4().hex[:6].upper()
        with self._lock:
            self.db.execute("INSERT INTO callbacks (id, created, session_id, name, phone, reason, urgency, preferred_time)"
                            " VALUES (?,?,?,?,?,?,?,?)",
                            (cb_id, dt.datetime.now(dt.timezone.utc).isoformat(timespec="seconds"),
                             session_id, name, phone, reason, urgency, preferred_time))
            self.db.commit()
        self._notify(f"Callback {cb_id} ({urgency}): {name} {phone}: {reason}"
                     + (f" | prefers {preferred_time}" if preferred_time else ""))
        return cb_id

    def open_callbacks(self) -> list[dict]:
        cur = self.db.execute("SELECT * FROM callbacks WHERE status='open' ORDER BY created")
        cols = [c[0] for c in cur.description]
        return [dict(zip(cols, r)) for r in cur.fetchall()]

    def _notify(self, text: str) -> None:
        if not self.webhook:
            return
        try:
            req = urllib.request.Request(self.webhook, data=json.dumps({"text": text}).encode(),
                                         headers={"Content-Type": "application/json"})
            urllib.request.urlopen(req, timeout=5)
        except Exception as e:  # never let a notification failure break the chat
            self.log("-", "webhook_error", error=str(e))
