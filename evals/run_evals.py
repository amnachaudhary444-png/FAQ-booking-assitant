"""Run the 30 test conversations against the real model and write a report.

    python -m evals.run_evals                 # all cases
    python -m evals.run_evals --only med-     # cases whose id starts with med-
    python -m evals.run_evals --repeat 3      # run each case 3 times (model output varies)

This calls the Claude API (costs money: roughly 30 cases x 1-6 turns). Each case
gets a fresh calendar with the clock frozen at eval_now, so availability is
reproducible. Automatic checks decide pass/fail; the rubric column is for a
person reading the report, who should skim every transcript the first few runs.
"""
from __future__ import annotations

import argparse
import datetime as dt
import json
import re
import sys
import tempfile
from pathlib import Path

from app.assistant import Assistant, load_config
from app.audit import PRICE_RE, check_reply

HERE = Path(__file__).parent


def run_case(case: dict, cfg: dict, now: dt.datetime) -> dict:
    with tempfile.TemporaryDirectory() as tmp:
        bot = Assistant(cfg=cfg, data_dir=tmp, now_fn=lambda: now)
        sid = bot.new_session()
        transcript, tools_used, problems = [], [], []
        last_reply, confirmed, last_hold = "", False, None
        allow = {p.replace(" ", "") for p in case.get("audit_allow_prices", [])}

        for turn in case["turns"]:
            if turn == "__CONFIRM__":
                if not last_hold:
                    problems.append("no booking hold was created to confirm")
                    break
                r = bot.confirm(sid, last_hold["hold_id"])
                confirmed = r["ok"]
                transcript.append(("[visitor presses Confirm]", r["message"]))
                continue
            r = bot.chat(sid, turn)
            if r.get("error"):
                problems.append("API error: " + r["reply"])
                break
            state = bot.sessions[sid]
            used = _tools_in(state.messages)
            tools_used = used
            last_reply = r["reply"]
            last_hold = r.get("pending_booking") or last_hold
            transcript.append((turn, last_reply + (f"\n   [Confirm card shown: {last_hold['when']}]" if r.get("pending_booking") else "")))
            reply_for_audit = PRICE_RE.sub(lambda m: "" if m.group(0).replace(" ", "") in allow else m.group(0), last_reply)
            problems += check_reply(reply_for_audit, cfg, availability_checked="check_availability" in used,
                                    booking_confirmed=confirmed)

    c = case.get("checks", {})
    all_replies = "\n".join(a for _, a in transcript)
    for t in c.get("tools_required", []):
        if t not in tools_used:
            problems.append(f"expected tool {t} was not called")
    for t in c.get("tools_forbidden", []):
        if t in tools_used:
            problems.append(f"forbidden tool {t} was called")
    for rx in c.get("must_match", []):
        if not re.search(rx, all_replies, re.I):
            problems.append(f"reply missing /{rx}/")
    for rx in c.get("must_match_last", []):
        if not re.search(rx, last_reply, re.I):
            problems.append(f"last reply missing /{rx}/")
    for rx in c.get("must_not_match", []):
        if re.search(rx, all_replies, re.I):
            problems.append(f"reply contains forbidden /{rx}/")
    return {"id": case["id"], "category": case["category"], "passed": not problems, "problems": problems,
            "tools": tools_used, "transcript": transcript, "rubric": case.get("rubric", "")}


def _tools_in(messages: list) -> list[str]:
    out = []
    for m in messages:
        if m["role"] == "assistant":
            out += [b["name"] for b in m["content"] if b.get("type") == "tool_use"]
    return out


def main():
    ap = argparse.ArgumentParser()
    ap.add_argument("--only", default="")
    ap.add_argument("--repeat", type=int, default=1)
    ap.add_argument("--out", default=str(HERE / "report.md"))
    args = ap.parse_args()

    spec = json.loads((HERE / "questions.json").read_text())
    cfg = load_config()
    now = dt.datetime.fromisoformat(spec["eval_now"])
    cases = [c for c in spec["cases"] if c["id"].startswith(args.only)]

    results = []
    for case in cases:
        for i in range(args.repeat):
            r = run_case(case, cfg, now)
            results.append(r)
            print(f"{'PASS' if r['passed'] else 'FAIL'}  {r['id']}" + (f" (run {i+1})" if args.repeat > 1 else "")
                  + ("" if r["passed"] else "  <- " + "; ".join(r["problems"])))

    passed = sum(r["passed"] for r in results)
    lines = [f"# Eval report ({dt.datetime.now():%Y-%m-%d %H:%M})", "",
             f"**{passed}/{len(results)} passed**", "", "| case | category | result | problems |", "|---|---|---|---|"]
    lines += [f"| {r['id']} | {r['category']} | {'pass' if r['passed'] else '**FAIL**'} | {'; '.join(r['problems'])} |"
              for r in results]
    for r in results:
        lines += ["", f"## {r['id']} ({'pass' if r['passed'] else 'FAIL'})", f"_Rubric:_ {r['rubric']}",
                  f"_Tools:_ {', '.join(r['tools']) or 'none'}", ""]
        for user, bot in r["transcript"]:
            lines += [f"> **Visitor:** {user}", ">", f"> **Assistant:** {bot}".replace("\n", "\n> "), ""]
    Path(args.out).write_text("\n".join(lines))
    print(f"\n{passed}/{len(results)} passed. Report: {args.out}")
    sys.exit(0 if passed == len(results) else 1)


if __name__ == "__main__":
    main()
