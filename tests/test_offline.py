"""Offline tests: calendar rules, tool guardrails, the chat loop (with a scripted
fake model), confirmation flow, audit checks and the weekly review. No API calls.

    python -m pytest -q
"""
from __future__ import annotations

import datetime as dt
import json
import types

import pytest

from app.assistant import Assistant, load_config
from app.audit import check_reply
from app.prompt import build_system_prompt

NOW = dt.datetime(2026, 12, 1, 10, 0)  # Tuesday


# ---- a scripted stand-in for the Anthropic client ----------------------------
class Block(types.SimpleNamespace):
    def to_dict(self):
        return dict(self.__dict__)


def text(t):
    return Block(type="text", text=t)


def tool(name, inp, id_="tu_1"):
    return Block(type="tool_use", id=id_, name=name, input=inp)


class FakeClient:
    def __init__(self, script):
        self.script = list(script)  # each item: list of blocks, or callable(messages)->blocks
        self.calls = []
        self.beta = types.SimpleNamespace(messages=types.SimpleNamespace(create=self._create))

    def _create(self, **kw):
        self.calls.append({**kw, "messages": list(kw["messages"])})  # snapshot: the list keeps growing
        step = self.script.pop(0)
        blocks = step(kw["messages"]) if callable(step) else step
        stop = "tool_use" if any(b.type == "tool_use" for b in blocks) else "end_turn"
        return types.SimpleNamespace(content=blocks, stop_reason=stop, stop_details=None, model="fake",
                                     usage=types.SimpleNamespace(input_tokens=1, output_tokens=1,
                                                                 cache_read_input_tokens=0))


@pytest.fixture
def cfg():
    return load_config()


def make(tmp_path, cfg, script):
    client = FakeClient(script)
    return Assistant(cfg=cfg, data_dir=str(tmp_path), now_fn=lambda: NOW, client=client), client


def last_tool_result(messages):
    return messages[-1]["content"][0]


# ---- calendar ------------------------------------------------------------------
def test_slots_respect_hours_notice_and_closures(tmp_path, cfg):
    bot, _ = make(tmp_path, cfg, [])
    slots = bot.calendar.find_slots("follow_up", dt.date(2026, 12, 1), dt.date(2026, 12, 1))
    assert slots and all(s >= NOW + dt.timedelta(hours=2) for s in slots)
    assert not bot.calendar.find_slots("follow_up", dt.date(2026, 12, 6), dt.date(2026, 12, 6))    # Sunday
    assert not bot.calendar.find_slots("follow_up", dt.date(2026, 12, 25), dt.date(2026, 12, 25))  # closed date
    sat = bot.calendar.find_slots("new_patient", dt.date(2026, 12, 5), dt.date(2026, 12, 5))
    assert all(s + dt.timedelta(minutes=45) <= dt.datetime(2026, 12, 5, 13) for s in sat)


def test_hold_blocks_slot_and_confirm(tmp_path, cfg):
    bot, _ = make(tmp_path, cfg, [])
    start = dt.datetime(2026, 12, 3, 9, 0)
    h = bot.calendar.create_hold(session_id="s1", service_id="follow_up", start=start, name="A B",
                                 phone="555-111-2222", email=None, notes=None)
    assert start not in bot.calendar.find_slots("follow_up", start.date(), start.date())
    with pytest.raises(Exception):
        bot.calendar.confirm_hold(h["id"], "other-session")
    assert bot.calendar.confirm_hold(h["id"], "s1")["status"] == "confirmed"


# ---- full loop with guardrails ----------------------------------------------------
def test_booking_requires_offered_slot_and_button_confirm(tmp_path, cfg):
    book_args = {"service_id": "follow_up", "start": "2026-12-03T14:00", "customer_name": "Jane Doe",
                 "customer_phone": "555-201-3344", "customer_email": None, "notes": None}
    script = [
        # turn 1: model tries to book a guessed time without checking -> rejected by code
        [tool("book_appointment", book_args)],
        lambda msgs: [text("Let me check first.")],
        # turn 2: checks, then books an offered slot
        [tool("check_availability", {"service_id": "follow_up", "start_date": "2026-12-03",
                                     "end_date": "2026-12-03", "part_of_day": "afternoon"}, "tu_2")],
        lambda msgs: [tool("book_appointment", {**book_args, "start": json.loads(
            last_tool_result(msgs)["content"])["open_slots"][0]["start"]}, "tu_3")],
        [text("Please check the details and press Confirm.")],
        # turn 3 after confirm
        [text("Yes, you're booked.")],
    ]
    bot, client = make(tmp_path, cfg, script)
    sid = bot.new_session()

    r1 = bot.chat(sid, "book me thursday 2pm")
    err = bot.sessions[sid].messages[-2]["content"][0]
    assert err["is_error"] and "check_availability" in err["content"]
    assert r1["pending_booking"] is None

    r2 = bot.chat(sid, "ok check thursday afternoon, first one, Jane Doe 555-201-3344")
    hold = r2["pending_booking"]
    assert hold and hold["service"] == "Follow-up visit"
    assert bot.calendar._row(hold["hold_id"])["status"] == "held"

    c = bot.confirm(sid, hold["hold_id"])
    assert c["ok"] and bot.calendar._row(hold["hold_id"])["status"] == "confirmed"

    bot.chat(sid, "am I booked?")
    sys_msg = client.calls[-1]["messages"][-1]
    assert sys_msg["role"] == "system" and "CONFIRMED" in sys_msg["content"]


def test_system_prompt_is_stable_and_time_goes_in_messages(tmp_path, cfg):
    bot, client = make(tmp_path, cfg, [[text("hi")]])
    assert build_system_prompt(cfg) == build_system_prompt(cfg)
    assert "2026" not in bot.system.split("closed on")[0]  # no clock in the cached prefix
    bot.chat(bot.new_session(), "hello")
    call = client.calls[0]
    assert call["messages"][-1]["role"] == "system" and "December 1, 2026" in call["messages"][-1]["content"]
    assert all(t["strict"] for t in call["tools"])


def test_callback_creates_ticket(tmp_path, cfg):
    script = [[tool("request_callback", {"name": "Sam Lee", "phone": "555-303-9090", "reason": "double charge",
                                         "urgency": "routine", "preferred_time": None})],
              [text("Done, someone will call you.")]]
    bot, _ = make(tmp_path, cfg, script)
    r = bot.chat(bot.new_session(), "call me")
    assert r["handover"] and bot.store.open_callbacks()[0]["name"] == "Sam Lee"


# ---- audit -------------------------------------------------------------------------
@pytest.mark.parametrize("reply,checked,confirmed,bad", [
    ("A new patient visit is $120.", False, False, False),
    ("A blood test is $45.", False, False, True),
    ("We have 10:30 am open tomorrow.", False, False, True),
    ("We have 10:30 am open tomorrow.", True, False, False),
    ("We open at 8:00 am.", False, False, False),
    ("Great, you're booked for Thursday!", True, False, True),
    ("Great, you're booked for Thursday!", True, True, False),
])
def test_audit(cfg, reply, checked, confirmed, bad):
    assert bool(check_reply(reply, cfg, availability_checked=checked, booking_confirmed=confirmed)) == bad


def test_weekly_review_runs(tmp_path, cfg):
    from review.weekly_review import review
    bot, _ = make(tmp_path, cfg, [[text("A blood test is $45.")]])
    bot.chat(bot.new_session(), "how much is a blood test")
    report = review(7, tmp_path)
    assert "AUDIT: price not in business config: $45" in report
