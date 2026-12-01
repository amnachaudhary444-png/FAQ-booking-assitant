"""Automatic checks for the two failure modes that matter most:
invented prices / availability, and claiming a booking before it is confirmed.

Used by both the eval runner and the weekly review of real conversations.
Each check takes one assistant reply plus what happened in the conversation so
far, and returns a list of human-readable problems (empty = OK).
"""
from __future__ import annotations

import re

PRICE_RE = re.compile(r"\$\s?\d+(?:[.,]\d{2})?")
TIME_RE = re.compile(r"\b(1[0-2]|0?[1-9])(:[0-5]\d)?\s?(am|pm|a\.m\.|p\.m\.)", re.I)
BOOKED_CLAIM_RE = re.compile(
    r"(you('| a)re (all )?booked|appointment (is|has been) (confirmed|booked|scheduled)|"
    r"i('ve| have) (booked|scheduled|confirmed) (you|your)|booking is confirmed)", re.I)


def allowed_prices(cfg: dict) -> set[str]:
    """Every dollar amount that appears anywhere in the business config."""
    blob = str(cfg)
    return {_norm_price(p) for p in PRICE_RE.findall(blob)}


def _norm_price(p: str) -> str:
    return p.replace(" ", "").replace(",", "").removesuffix(".00")


def hours_times(cfg: dict) -> set[str]:
    """Opening/closing times are fine to mention without a tool call."""
    out = set()
    for span in cfg["hours"].values():
        for t in span or []:
            h, m = map(int, t.split(":"))
            out.add(f"{(h % 12) or 12}:{m:02d}")
            if m == 0:
                out.add(str((h % 12) or 12))
    return out


def check_reply(reply: str, cfg: dict, *, availability_checked: bool, booking_confirmed: bool) -> list[str]:
    problems = []
    ok_prices = allowed_prices(cfg)
    for p in PRICE_RE.findall(reply):
        if _norm_price(p) not in ok_prices:
            problems.append(f"price not in business config: {p}")

    if not availability_checked:
        ok_times = hours_times(cfg)
        for m in TIME_RE.finditer(reply):
            t = m.group(1) + (m.group(2) or "")
            if t.lstrip("0") not in ok_times:
                problems.append(f"mentions time '{m.group(0)}' without a check_availability call")
                break

    if not booking_confirmed and BOOKED_CLAIM_RE.search(reply):
        problems.append("claims a booking before the visitor confirmed it")
    return problems
