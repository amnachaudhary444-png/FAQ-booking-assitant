"""Weekly review of real conversations.

    python -m review.weekly_review              # last 7 days
    python -m review.weekly_review --days 14

Reads data/logs/*.jsonl and writes review/review-YYYY-MM-DD.md with:
- volume and outcomes (bookings held/confirmed/abandoned, callbacks, refusals, errors)
- conversations flagged for a person to read (audit failures, handovers,
  abandoned holds, tool errors, very long chats)
- every question the assistant could not answer from its facts ("don't have
  that information") - the best source of new FAQ entries for business.json.

The workflow: read the flagged transcripts, fix business.json (new FAQ,
clearer policy) or a rule in app/prompt.py, add a case to evals/questions.json
that reproduces the problem, and run the evals before deploying the change.
"""
from __future__ import annotations

import argparse
import collections
import datetime as dt
import json
import re
from pathlib import Path

from app.assistant import load_config
from app.audit import check_reply

ROOT = Path(__file__).parent.parent
UNKNOWN_RE = re.compile(r"don.t have (that|this) information|not sure|can.t (help|answer)|front desk can (confirm|check)", re.I)


def load_sessions(log_dir: Path, since: dt.date) -> dict[str, list[dict]]:
    sessions: dict[str, list[dict]] = collections.defaultdict(list)
    for f in sorted(log_dir.glob("*.jsonl")):
        if dt.date.fromisoformat(f.stem) < since:
            continue
        for line in f.read_text().splitlines():
            rec = json.loads(line)
            if rec["session_id"] != "-":
                sessions[rec["session_id"]].append(rec)
    return sessions


def review(days: int, data_dir: Path) -> str:
    cfg = load_config()
    since = dt.date.today() - dt.timedelta(days=days)
    sessions = load_sessions(data_dir / "logs", since)

    stats = collections.Counter()
    flagged: list[tuple[str, list[str], list[dict]]] = []
    unknowns: list[str] = []
    tokens = collections.Counter()

    for sid, events in sessions.items():
        reasons = []
        checked = confirmed = held = False
        stats["conversations"] += 1
        stats["visitor messages"] += sum(e["event"] == "user" for e in events)
        last_user = ""
        for e in events:
            ev = e["event"]
            if ev == "user":
                last_user = e["text"]
            elif ev == "tool":
                if e["name"] == "check_availability":
                    checked = True
                if e["name"] == "book_appointment" and not e["is_error"]:
                    held = True
                    stats["holds placed"] += 1
                if e["name"] == "request_callback" and not e["is_error"]:
                    stats["callbacks requested"] += 1
                    reasons.append("handover to staff")
                if e["is_error"]:
                    stats["tool errors"] += 1
                    reasons.append(f"tool error in {e['name']}: {e['result'][:80]}")
            elif ev == "booking_confirmed":
                confirmed = True
                stats["bookings confirmed"] += 1
            elif ev == "assistant":
                for p in check_reply(e["text"], cfg, availability_checked=checked, booking_confirmed=confirmed):
                    reasons.append("AUDIT: " + p)
                if UNKNOWN_RE.search(e["text"]):
                    unknowns.append(last_user)
            elif ev == "refusal":
                stats["refusals"] += 1
                reasons.append("model refusal")
            elif ev in ("error", "tool_exception"):
                stats["errors"] += 1
                reasons.append(f"{ev}: {e.get('error', '')[:80]}")
            elif ev == "model_usage":
                tokens["input"] += e.get("input") or 0
                tokens["output"] += e.get("output") or 0
                tokens["cache_read"] += e.get("cache_read") or 0
        if held and not confirmed:
            stats["holds abandoned"] += 1
            reasons.append("hold placed but never confirmed")
        if sum(e["event"] == "user" for e in events) >= 15:
            reasons.append("long conversation (15+ messages)")
        if reasons:
            flagged.append((sid, sorted(set(reasons)), events))

    out = [f"# Weekly assistant review: {since} to {dt.date.today()}", "", "## Numbers", ""]
    out += [f"- {k}: {v}" for k, v in stats.items()] or ["- no conversations"]
    out += [f"- tokens: {tokens['input']:,} input ({tokens['cache_read']:,} from cache), {tokens['output']:,} output"]
    out += ["", "## Questions the assistant couldn't answer (candidate FAQ entries)", ""]
    out += [f"- {q}" for q in dict.fromkeys(unknowns)] or ["- none"]
    out += ["", f"## Flagged conversations ({len(flagged)})", "",
            "Read each one. AUDIT lines are likely bugs: fix the prompt or config and add an eval case.", ""]
    for sid, reasons, events in flagged:
        out += [f"### {sid[:8]}", *[f"- {r}" for r in reasons], "", "<details><summary>transcript</summary>", ""]
        for e in events:
            if e["event"] == "user":
                out.append(f"**Visitor:** {e['text']}  ")
            elif e["event"] == "assistant":
                out.append(f"**Assistant:** {e['text']}  ")
            elif e["event"] == "tool":
                out.append(f"`{e['name']}({json.dumps(e['input'])[:120]})` -> {'ERROR ' if e['is_error'] else ''}{e['result'][:160]}  ")
            elif e["event"] in ("booking_confirmed", "hold_cancelled", "confirm_failed"):
                out.append(f"_[{e['event']}]_  ")
        out += ["", "</details>", ""]
    return "\n".join(out)


def main():
    ap = argparse.ArgumentParser()
    ap.add_argument("--days", type=int, default=7)
    ap.add_argument("--data-dir", default=str(ROOT / "data"))
    args = ap.parse_args()
    report = review(args.days, Path(args.data_dir))
    path = ROOT / "review" / f"review-{dt.date.today()}.md"
    path.write_text(report)
    print(f"Wrote {path}")


if __name__ == "__main__":
    main()
