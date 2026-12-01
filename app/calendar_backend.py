"""Calendar backends.

`LocalCalendar` is a self-contained SQLite calendar so the project runs out of
the box. To use the business's real system (Google Calendar, Cal.com, a
practice-management system, a CRM), write a class with the same four methods,
either calling that system's API or an existing MCP server for it, and pass it
to `Assistant`. The tools in tools.py only talk to this interface, so the
safety checks there (slot must have been offered, hold-then-confirm) keep
working whatever backend sits behind it.

All times are naive local datetimes in the business timezone.
"""
from __future__ import annotations

import datetime as dt
import sqlite3
import threading
import uuid
from typing import Callable, Protocol

WEEKDAY_KEYS = ["mon", "tue", "wed", "thu", "fri", "sat", "sun"]


class SlotUnavailable(Exception):
    pass


class HoldError(Exception):
    pass


class CalendarBackend(Protocol):
    def find_slots(self, service_id: str, start_date: dt.date, end_date: dt.date,
                   part_of_day: str = "any") -> list[dt.datetime]: ...

    def create_hold(self, *, session_id: str, service_id: str, start: dt.datetime,
                    name: str, phone: str, email: str | None, notes: str | None) -> dict: ...

    def confirm_hold(self, hold_id: str, session_id: str) -> dict: ...

    def release_hold(self, hold_id: str, session_id: str) -> None: ...


class LocalCalendar:
    def __init__(self, db_path: str, config: dict, now_fn: Callable[[], dt.datetime]):
        self.cfg = config
        self.now_fn = now_fn  # returns naive local time
        self.services = {s["id"]: s for s in config["services"]}
        self._lock = threading.Lock()
        self.db = sqlite3.connect(db_path, check_same_thread=False)
        self.db.row_factory = sqlite3.Row
        self.db.execute("""
            CREATE TABLE IF NOT EXISTS appointments (
                id TEXT PRIMARY KEY, service_id TEXT NOT NULL,
                start TEXT NOT NULL, end TEXT NOT NULL,
                status TEXT NOT NULL,          -- held | confirmed | released
                hold_expires TEXT, session_id TEXT,
                name TEXT, phone TEXT, email TEXT, notes TEXT,
                created TEXT NOT NULL
            )""")
        self.db.commit()

    # ---- schedule rules -------------------------------------------------
    def _opening(self, day: dt.date) -> tuple[dt.datetime, dt.datetime] | None:
        if day.isoformat() in self.cfg.get("closed_dates", []):
            return None
        span = self.cfg["hours"].get(WEEKDAY_KEYS[day.weekday()])
        if not span:
            return None
        o = dt.datetime.combine(day, dt.time.fromisoformat(span[0]))
        c = dt.datetime.combine(day, dt.time.fromisoformat(span[1]))
        return o, c

    def _busy(self, start: dt.datetime, end: dt.datetime) -> list[tuple[dt.datetime, dt.datetime]]:
        now = self.now_fn().isoformat(timespec="minutes")
        rows = self.db.execute(
            """SELECT start, end FROM appointments
               WHERE start < ? AND end > ?
                 AND (status = 'confirmed' OR (status = 'held' AND hold_expires > ?))""",
            (end.isoformat(timespec="minutes"), start.isoformat(timespec="minutes"), now),
        ).fetchall()
        return [(dt.datetime.fromisoformat(r["start"]), dt.datetime.fromisoformat(r["end"])) for r in rows]

    def _is_free(self, start: dt.datetime, duration: dt.timedelta) -> bool:
        b = self.cfg["booking"]
        now = self.now_fn()
        if start < now + dt.timedelta(hours=b["min_notice_hours"]):
            return False
        if start.date() > (now + dt.timedelta(days=b["horizon_days"])).date():
            return False
        if start.minute % b["slot_step_minutes"]:
            return False
        opening = self._opening(start.date())
        if not opening or start < opening[0] or start + duration > opening[1]:
            return False
        end = start + duration
        return not any(s < end and start < e for s, e in self._busy(start, end))

    # ---- interface ------------------------------------------------------
    def find_slots(self, service_id, start_date, end_date, part_of_day="any"):
        svc = self.services[service_id]
        duration = dt.timedelta(minutes=svc["duration_min"])
        step = dt.timedelta(minutes=self.cfg["booking"]["slot_step_minutes"])
        per_day = self.cfg["booking"]["max_slots_per_day_shown"]
        out: list[dt.datetime] = []
        day = start_date
        while day <= end_date and len(out) < 12:
            opening = self._opening(day)
            if opening:
                t, found = opening[0], 0
                while t + duration <= opening[1] and found < per_day:
                    if _matches_part(t, part_of_day) and self._is_free(t, duration):
                        out.append(t)
                        found += 1
                    t += step
            day += dt.timedelta(days=1)
        return out

    def create_hold(self, *, session_id, service_id, start, name, phone, email, notes):
        svc = self.services[service_id]
        duration = dt.timedelta(minutes=svc["duration_min"])
        with self._lock:
            if not self._is_free(start, duration):
                raise SlotUnavailable("That time is no longer available.")
            # one open hold per conversation: drop any earlier one
            self.db.execute("UPDATE appointments SET status='released' WHERE session_id=? AND status='held'",
                            (session_id,))
            hold_id = "H-" + uuid.uuid4().hex[:8].upper()
            expires = self.now_fn() + dt.timedelta(minutes=self.cfg["booking"]["hold_minutes"])
            self.db.execute(
                "INSERT INTO appointments VALUES (?,?,?,?,?,?,?,?,?,?,?,?)",
                (hold_id, service_id, start.isoformat(timespec="minutes"),
                 (start + duration).isoformat(timespec="minutes"), "held",
                 expires.isoformat(timespec="minutes"), session_id, name, phone, email, notes,
                 self.now_fn().isoformat(timespec="seconds")),
            )
            self.db.commit()
        return self._row(hold_id)

    def confirm_hold(self, hold_id, session_id):
        with self._lock:
            row = self._row(hold_id)
            if not row or row["session_id"] != session_id:
                raise HoldError("No such booking request in this conversation.")
            if row["status"] == "confirmed":
                return row
            if row["status"] != "held" or row["hold_expires"] <= self.now_fn().isoformat(timespec="minutes"):
                raise HoldError("This hold has expired. Please ask for the time again.")
            self.db.execute("UPDATE appointments SET status='confirmed', hold_expires=NULL WHERE id=?", (hold_id,))
            self.db.commit()
        return self._row(hold_id)

    def release_hold(self, hold_id, session_id):
        with self._lock:
            self.db.execute("UPDATE appointments SET status='released' WHERE id=? AND session_id=? AND status='held'",
                            (hold_id, session_id))
            self.db.commit()

    def _row(self, appt_id: str) -> dict | None:
        r = self.db.execute("SELECT * FROM appointments WHERE id=?", (appt_id,)).fetchone()
        return dict(r) if r else None


def _matches_part(t: dt.datetime, part: str) -> bool:
    if part == "morning":
        return t.hour < 12
    if part == "afternoon":
        return 12 <= t.hour < 17
    if part == "evening":
        return t.hour >= 17
    return True
