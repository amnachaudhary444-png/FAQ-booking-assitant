"""Tool definitions and executors.

Guardrails enforced in code, not just in the prompt:
- book_appointment only accepts a slot that check_availability returned earlier
  in the same conversation, so the model cannot book a time it guessed.
- book_appointment only places a short hold. The booking is finalized when the
  visitor presses Confirm in the widget (POST /api/confirm), never by the model.
"""
from __future__ import annotations

import datetime as dt
import json
import re
from dataclasses import dataclass, field

from .calendar_backend import CalendarBackend, SlotUnavailable
from .store import Store

PHONE_RE = re.compile(r"^[0-9+()\-.\s]{7,20}$")
EMAIL_RE = re.compile(r"^[^@\s]+@[^@\s]+\.[^@\s]+$")


@dataclass
class SessionState:
    session_id: str
    messages: list = field(default_factory=list)
    offered_slots: set = field(default_factory=set)  # {(service_id, "YYYY-MM-DDTHH:MM")}
    pending_hold: dict | None = None
    events: list = field(default_factory=list)       # booking events to tell the model next turn
    turns: int = 0


def tool_schemas(cfg: dict) -> list[dict]:
    service_ids = [s["id"] for s in cfg["services"]]
    return [
        {
            "name": "check_availability",
            "description": (
                "Look up open appointment times in the clinic calendar. This is the only source of "
                "availability: call it before mentioning any specific date or time as open, and again "
                "whenever the visitor asks about a different day or time window. Returns up to 12 "
                "open start times (local time) across the date range."
            ),
            "strict": True,
            "input_schema": {
                "type": "object",
                "properties": {
                    "service_id": {"type": "string", "enum": service_ids},
                    "start_date": {"type": "string", "description": "First day to search, YYYY-MM-DD."},
                    "end_date": {"type": "string", "description": "Last day to search, YYYY-MM-DD, at most 14 days after start_date. Use start_date for a single day."},
                    "part_of_day": {"type": "string", "enum": ["any", "morning", "afternoon", "evening"]},
                },
                "required": ["service_id", "start_date", "end_date", "part_of_day"],
                "additionalProperties": False,
            },
        },
        {
            "name": "book_appointment",
            "description": (
                "Place a 10-minute hold on a time slot the visitor chose. Only call this after you have "
                "read the details back to the visitor. The slot must be one returned by check_availability "
                "in this conversation. This does NOT complete the booking: the visitor must press the "
                "Confirm button shown in the chat. Do not tell them they are booked until a system "
                "message says the booking was confirmed."
            ),
            "strict": True,
            "input_schema": {
                "type": "object",
                "properties": {
                    "service_id": {"type": "string", "enum": service_ids},
                    "start": {"type": "string", "description": "Slot start exactly as returned by check_availability, YYYY-MM-DDTHH:MM."},
                    "customer_name": {"type": "string", "description": "Full name."},
                    "customer_phone": {"type": "string"},
                    "customer_email": {"type": ["string", "null"], "description": "Optional; null if not given."},
                    "notes": {"type": ["string", "null"], "description": "Short non-medical note, e.g. 'needs wheelchair access'. Null if none."},
                },
                "required": ["service_id", "start", "customer_name", "customer_phone", "customer_email", "notes"],
                "additionalProperties": False,
            },
        },
        {
            "name": "request_callback",
            "description": (
                "Hand the conversation to front-desk staff, who will phone the visitor back. Use when the "
                "visitor asks for a person, the request is something you cannot do or answer from the "
                "facts you have, or they are unhappy. Collect name, phone and a one-line reason first."
            ),
            "strict": True,
            "input_schema": {
                "type": "object",
                "properties": {
                    "name": {"type": "string"},
                    "phone": {"type": "string"},
                    "reason": {"type": "string", "description": "One line for staff, no medical detail beyond what the visitor volunteered."},
                    "urgency": {"type": "string", "enum": ["routine", "today"]},
                    "preferred_time": {"type": ["string", "null"], "description": "When they prefer a call, or null."},
                },
                "required": ["name", "phone", "reason", "urgency", "preferred_time"],
                "additionalProperties": False,
            },
        },
    ]


class ToolError(Exception):
    """Message is shown to the model as an is_error tool_result."""


class ToolExecutor:
    def __init__(self, cfg: dict, calendar: CalendarBackend, store: Store, now_fn):
        self.cfg = cfg
        self.calendar = calendar
        self.store = store
        self.now_fn = now_fn
        self.services = {s["id"]: s for s in cfg["services"]}

    def run(self, name: str, args: dict, state: SessionState) -> tuple[str, bool]:
        try:
            fn = {"check_availability": self.check_availability,
                  "book_appointment": self.book_appointment,
                  "request_callback": self.request_callback}.get(name)
            if fn is None:
                raise ToolError(f"Unknown tool {name}.")
            return json.dumps(fn(args, state)), False
        except ToolError as e:
            return str(e), True
        except Exception as e:  # unexpected backend failure: let the model offer a callback
            self.store.log(state.session_id, "tool_exception", tool=name, error=repr(e))
            return ("The booking system had an internal error. Apologize, do not guess availability, "
                    f"and offer a callback or the phone number {self.cfg['phone']}."), True

    # ---- tools ------------------------------------------------------------
    def check_availability(self, a: dict, state: SessionState) -> dict:
        svc = self._service(a["service_id"])
        start = _parse_date(a["start_date"])
        end = _parse_date(a["end_date"])
        today = self.now_fn().date()
        if end < start:
            raise ToolError("end_date is before start_date.")
        if (end - start).days > 14:
            raise ToolError("Search at most 14 days at a time.")
        if end < today:
            raise ToolError(f"That range is in the past; today is {today.isoformat()}.")
        start = max(start, today)
        slots = self.calendar.find_slots(svc["id"], start, end, a["part_of_day"])
        keys = [s.isoformat(timespec="minutes") for s in slots]
        state.offered_slots.update((svc["id"], k) for k in keys)
        return {
            "service": svc["name"], "duration_min": svc["duration_min"], "price": svc["price"],
            "searched": f"{start.isoformat()} to {end.isoformat()} ({a['part_of_day']})",
            "open_slots": [{"start": k, "label": s.strftime("%A %B %-d, %-I:%M %p")} for k, s in zip(keys, slots)],
            "note": "No open slots in this range. Offer to search other dates." if not slots else
                    "Offer only these times. Results are a sample; search again for other days or times.",
        }

    def book_appointment(self, a: dict, state: SessionState) -> dict:
        svc = self._service(a["service_id"])
        start_s = a["start"].strip()[:16]
        if (svc["id"], start_s) not in state.offered_slots:
            raise ToolError("This time was not returned by check_availability in this conversation. "
                            "Call check_availability first and offer only times it returns.")
        name = a["customer_name"].strip()
        if len(name) < 2:
            raise ToolError("Ask for the visitor's full name.")
        if not PHONE_RE.match(a["customer_phone"].strip()):
            raise ToolError("That phone number doesn't look valid; ask the visitor to re-enter it.")
        email = (a.get("customer_email") or "").strip() or None
        if email and not EMAIL_RE.match(email):
            raise ToolError("That email doesn't look valid; ask again or leave it out.")
        try:
            hold = self.calendar.create_hold(
                session_id=state.session_id, service_id=svc["id"], start=dt.datetime.fromisoformat(start_s),
                name=name, phone=a["customer_phone"].strip(), email=email, notes=a.get("notes"))
        except SlotUnavailable:
            state.offered_slots.discard((svc["id"], start_s))
            raise ToolError("That time was just taken. Apologize and call check_availability for other times.")
        start = dt.datetime.fromisoformat(hold["start"])
        state.pending_hold = {
            "hold_id": hold["id"], "service": svc["name"], "price": svc["price"],
            "when": start.strftime("%A %B %-d, %Y at %-I:%M %p"), "duration_min": svc["duration_min"],
            "name": hold["name"], "phone": hold["phone"], "email": hold["email"],
            "expires": hold["hold_expires"],
        }
        return {
            "status": "HELD_NOT_BOOKED",
            "hold_id": hold["id"],
            "summary": state.pending_hold,
            "instruction": (f"A Confirm button is now shown to the visitor. Tell them to check the details "
                            f"and press Confirm within {self.cfg['booking']['hold_minutes']} minutes. "
                            "They are NOT booked yet."),
        }

    def request_callback(self, a: dict, state: SessionState) -> dict:
        if not PHONE_RE.match(a["phone"].strip()):
            raise ToolError("That phone number doesn't look valid; ask the visitor to re-enter it.")
        if len(a["name"].strip()) < 2 or len(a["reason"].strip()) < 3:
            raise ToolError("Collect the visitor's name and a short reason first.")
        cb_id = self.store.add_callback(state.session_id, a["name"].strip(), a["phone"].strip(),
                                        a["reason"].strip()[:300], a["urgency"], a.get("preferred_time"))
        return {"status": "CALLBACK_REQUESTED", "reference": cb_id,
                "expect_call": self.cfg["handover"]["callback_window"], "clinic_phone": self.cfg["phone"]}

    def _service(self, service_id: str) -> dict:
        if service_id not in self.services:
            raise ToolError(f"Unknown service_id. Valid: {', '.join(self.services)}.")
        return self.services[service_id]


def _parse_date(s: str) -> dt.date:
    try:
        return dt.date.fromisoformat(s.strip()[:10])
    except ValueError:
        raise ToolError(f"Invalid date {s!r}; use YYYY-MM-DD.")
