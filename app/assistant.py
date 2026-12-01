"""The chat loop: one call to `Assistant.chat()` per visitor message.

Runs the Claude tool-use loop on our own server (Messages API), so the calendar
and handover tools execute here against the business's systems.
"""
from __future__ import annotations

import datetime as dt
import json
import os
import threading
import time
import uuid
from pathlib import Path
from zoneinfo import ZoneInfo

import anthropic

from .calendar_backend import CalendarBackend, HoldError, LocalCalendar
from .prompt import build_system_prompt
from .store import Store
from .tools import SessionState, ToolExecutor, tool_schemas

MODEL = os.environ.get("ASSISTANT_MODEL", "claude-opus-5-5")
EFFORT = os.environ.get("ASSISTANT_EFFORT", "low")  # chat replies; raise to "medium" if evals show it helps
MAX_TOOL_STEPS = 8
MAX_TURNS_PER_SESSION = 40
MAX_MESSAGE_CHARS = 1500
SESSION_TTL_SECONDS = 2 * 3600

APP_DIR = Path(__file__).parent


def load_config(path: str | None = None) -> dict:
    return json.loads(Path(path or APP_DIR / "business.json").read_text())


class Assistant:
    def __init__(self, cfg: dict | None = None, data_dir: str = "data",
                 calendar: CalendarBackend | None = None, now_fn=None,
                 client: anthropic.Anthropic | None = None):
        self.cfg = cfg or load_config()
        tz = ZoneInfo(self.cfg["timezone"])
        # naive local time in the business timezone; injectable for tests/evals
        self.now_fn = now_fn or (lambda: dt.datetime.now(tz).replace(tzinfo=None, second=0, microsecond=0))
        self.store = Store(data_dir)
        self.calendar = calendar or LocalCalendar(str(Path(data_dir) / "calendar.db"), self.cfg, self.now_fn)
        self.tools = ToolExecutor(self.cfg, self.calendar, self.store, self.now_fn)
        self.client = client or anthropic.Anthropic()
        self.system = build_system_prompt(self.cfg)
        self.tool_defs = tool_schemas(self.cfg)
        self.sessions: dict[str, SessionState] = {}
        self._last_seen: dict[str, float] = {}
        self._locks: dict[str, threading.Lock] = {}

    # ---- sessions -----------------------------------------------------------
    def new_session(self) -> str:
        sid = uuid.uuid4().hex
        self.sessions[sid] = SessionState(session_id=sid)
        self._locks[sid] = threading.Lock()
        self._last_seen[sid] = time.time()
        self._expire_old()
        return sid

    def _expire_old(self):
        cutoff = time.time() - SESSION_TTL_SECONDS
        for sid in [s for s, t in self._last_seen.items() if t < cutoff]:
            self.sessions.pop(sid, None)
            self._locks.pop(sid, None)
            self._last_seen.pop(sid, None)

    def _state(self, sid: str) -> SessionState:
        if sid not in self.sessions:
            raise KeyError("Unknown or expired session")
        self._last_seen[sid] = time.time()
        return self.sessions[sid]

    # ---- chat ---------------------------------------------------------------
    def chat(self, session_id: str, text: str) -> dict:
        state = self._state(session_id)
        text = (text or "").strip()[:MAX_MESSAGE_CHARS]
        if not text:
            return {"reply": "", "pending_booking": state.pending_hold}
        with self._locks[session_id]:
            if state.turns >= MAX_TURNS_PER_SESSION:
                return {"reply": f"This chat has reached its length limit. Please call us at {self.cfg['phone']} "
                                 "or start a new chat.", "pending_booking": None}
            state.turns += 1
            self.store.log(session_id, "user", text=text)
            return self._run_turn(state, text)

    def _run_turn(self, state: SessionState, text: str) -> dict:
        rollback = len(state.messages)
        msgs = state.messages
        msgs.append({"role": "user", "content": text})
        # Volatile context goes in a mid-conversation system message, not the cached system prompt.
        now = self.now_fn()
        note = f"Current local date and time at the clinic: {now.strftime('%A, %B %-d, %Y, %-I:%M %p')}."
        if state.events:
            note += " " + " ".join(state.events)
            state.events.clear()
        msgs.append({"role": "system", "content": note})

        tools_used: list[str] = []
        state_hold_before = state.pending_hold
        try:
            for _ in range(MAX_TOOL_STEPS):
                resp = self.client.beta.messages.create(
                    model=MODEL,
                    max_tokens=8000,
                    system=self.system,
                    tools=self.tool_defs,
                    messages=msgs,
                    output_config={"effort": EFFORT},
                    cache_control={"type": "ephemeral"},
                    # If a safety classifier declines, retry on a fallback model chosen by the API.
                    betas=["server-side-fallback-2026-07-01"],
                    fallbacks="default",
                )
                if resp.stop_reason == "refusal":
                    del msgs[rollback:]  # keep history a clean prefix
                    self.store.log(state.session_id, "refusal",
                                   category=getattr(resp.stop_details, "category", None))
                    return self._reply(state, "Sorry, I can't help with that here. For anything else about "
                                       f"the clinic I'm happy to help, or you can call us at {self.cfg['phone']}.",
                                       tools_used)
                # Pass content back unchanged (thinking blocks must round-trip).
                msgs.append({"role": "assistant", "content": [b.to_dict() for b in resp.content]})
                self.store.log(state.session_id, "model_usage", model=resp.model, stop=resp.stop_reason,
                               input=resp.usage.input_tokens, output=resp.usage.output_tokens,
                               cache_read=resp.usage.cache_read_input_tokens)

                if resp.stop_reason == "pause_turn":
                    continue
                if resp.stop_reason != "tool_use":
                    reply = "\n".join(b.text for b in resp.content if b.type == "text").strip()
                    if resp.stop_reason == "max_tokens" or not reply:
                        reply = reply or f"Sorry, something went wrong on my side. Please try again or call {self.cfg['phone']}."
                    return self._reply(state, reply, tools_used,
                                       new_hold=state.pending_hold is not state_hold_before)

                results = []
                for block in resp.content:
                    if block.type != "tool_use":
                        continue
                    content, is_error = self.tools.run(block.name, block.input, state)
                    tools_used.append(block.name)
                    self.store.log(state.session_id, "tool", name=block.name, input=block.input,
                                   result=content, is_error=is_error)
                    results.append({"type": "tool_result", "tool_use_id": block.id,
                                    "content": content, "is_error": is_error})
                msgs.append({"role": "user", "content": results})
            # too many tool steps in one turn
            self.store.log(state.session_id, "error", error="max_tool_steps")
            del msgs[rollback:]
            return self._reply(state, f"Sorry, I got stuck on that one. Please call us at {self.cfg['phone']}.",
                               tools_used)
        except anthropic.APIConnectionError as e:
            return self._fail(state, rollback, e)
        except anthropic.RateLimitError as e:
            return self._fail(state, rollback, e)
        except anthropic.APIStatusError as e:
            return self._fail(state, rollback, e)

    def _fail(self, state: SessionState, rollback: int, err: Exception) -> dict:
        del state.messages[rollback:]
        state.turns -= 1
        self.store.log(state.session_id, "error", error=f"{type(err).__name__}: {err}")
        return {"reply": "Sorry, the assistant is having trouble right now. Please try again in a moment, "
                         f"or call us at {self.cfg['phone']}.", "pending_booking": state.pending_hold, "error": True}

    def _reply(self, state: SessionState, reply: str, tools_used: list[str], new_hold: bool = False) -> dict:
        self.store.log(state.session_id, "assistant", text=reply, tools=tools_used)
        return {"reply": reply, "pending_booking": state.pending_hold if new_hold else None,
                "handover": "request_callback" in tools_used}

    # ---- confirmation (driven by the visitor's button press, never the model) ---
    def confirm(self, session_id: str, hold_id: str) -> dict:
        state = self._state(session_id)
        with self._locks[session_id]:
            try:
                appt = self.calendar.confirm_hold(hold_id, session_id)
            except HoldError as e:
                state.events.append(f"Event: the visitor tried to confirm hold {hold_id} but it failed ({e}). "
                                    "They are not booked.")
                self.store.log(session_id, "confirm_failed", hold_id=hold_id, error=str(e))
                return {"ok": False, "message": f"{e}"}
            summary = state.pending_hold or {}
            state.pending_hold = None
            state.events.append(f"Event: the visitor pressed Confirm. Booking {appt['id']} is CONFIRMED "
                                f"for {summary.get('service', appt['service_id'])} on {summary.get('when', appt['start'])}.")
            self.store.log(session_id, "booking_confirmed", appointment_id=appt["id"],
                           service=appt["service_id"], start=appt["start"])
            return {"ok": True, "appointment_id": appt["id"],
                    "message": f"You're booked: {summary.get('service', '')} on {summary.get('when', appt['start'])}. "
                               f"Reference {appt['id']}. To change or cancel, call {self.cfg['phone']} "
                               "at least 24 hours ahead."}

    def cancel_hold(self, session_id: str, hold_id: str) -> dict:
        state = self._state(session_id)
        with self._locks[session_id]:
            self.calendar.release_hold(hold_id, session_id)
            state.pending_hold = None
            state.events.append(f"Event: the visitor pressed Cancel on hold {hold_id}; nothing is booked.")
            self.store.log(session_id, "hold_cancelled", hold_id=hold_id)
        return {"ok": True}
