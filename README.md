# Website FAQ & booking assistant

> **Laravel version:** a Laravel 11 + Livewire 3 + Google Calendar build for an AC installation business in Okara is in [`hvac-laravel/`](hvac-laravel/README.md).

A chat widget for a local business that answers common questions and books appointments. It runs on Claude through the Messages API, and the tool loop runs on your own server. The example config is a family clinic, but the same code works for an HVAC company or a law office: edit `app/business.json` and the rules in `app/prompt.py`.

```
static/widget.js  ──►  app/server.py (FastAPI)  ──►  app/assistant.py (Claude tool loop)
  chat bubble +          /api/session /api/chat        ├─ app/prompt.py      system prompt built from business.json
  Confirm button         /api/confirm /api/cancel-hold ├─ app/tools.py       check_availability, book_appointment, request_callback
                                                       ├─ app/calendar_backend.py   SQLite calendar (swap for your real one)
                                                       └─ app/store.py       conversation logs + callback queue
evals/      30 test conversations + runner        review/   weekly review of real conversations
```

## Quick start

```bash
pip install -r requirements.txt
```

```bash
export ANTHROPIC_API_KEY=sk-ant-...
```

```bash
uvicorn app.server:app --port 8000
```

Open http://localhost:8000 and click the chat bubble. To embed the widget on the real site, set `ALLOWED_ORIGINS=https://your-site.com` and add:

```html
<script src="https://YOUR-HOST/static/widget.js" data-api="https://YOUR-HOST" defer></script>
```

## How the build steps map to the code

| Step | Where |
|---|---|
| 1. Real FAQs and policies → system prompt | `app/business.json` (facts) + `app/prompt.py` (rules). The prompt is generated from the config, so prices and hours exist in only one place. **Every value in business.json is example data; replace it.** |
| 2. Two or three tools wired to the calendar | `app/tools.py` + `app/calendar_backend.py`. Implement the four-method `CalendarBackend` interface for Google Calendar, Cal.com, or a practice-management system or CRM, either through its API or an existing MCP server, and pass it to `Assistant(calendar=...)`. |
| 3. 30 realistic questions incl. rude, off-topic, trick | `evals/questions.json`; run `python -m evals.run_evals` → `evals/report.md` |
| 4. Human handover | `request_callback` tool → `data/callbacks.db`, optional `HANDOVER_WEBHOOK_URL` (Slack/Teams incoming webhook) for instant notice; "Talk to a person" link in the widget; phone number always given |
| 5. Weekly review | `python -m review.weekly_review` → `review/review-YYYY-MM-DD.md` |

## The "watch out for" items are enforced in code, not only in the prompt

- **No guessed availability.** `book_appointment` rejects any time that `check_availability` did not return earlier in the same conversation. The calendar re-checks the slot when it places the hold.
- **Bookings are confirmed before they are made.** `book_appointment` only places a 10-minute hold. The booking is finalized when the visitor presses **Confirm** in the widget (`POST /api/confirm`). The model cannot call that endpoint. The model learns about the confirmation from a system message on the next turn.
- **No invented prices.** Prices exist only in `business.json`. `app/audit.py` flags any dollar amount in a reply that is not in the config, any specific time quoted without a calendar check, and any "you're booked" said before confirmation. The evals and the weekly review both run these checks.
- Medical, legal and other no-advice rules, emergency instructions, prompt-injection resistance and off-topic handling are in the system prompt, and each has eval cases.

## Testing

```bash
python -m pytest -q
```

The offline tests make no API calls. They use a scripted fake model to cover the calendar rules, the guardrails above, the confirm flow, the audit and the review.

```bash
python -m evals.run_evals
```

This runs the 30 conversations against the real model, so it costs API credits. Each case gets a fresh calendar with the clock frozen at a fixed Tuesday. Use `--only med-` to run a subset and `--repeat 3` to catch flaky behaviour. Read the transcripts in `evals/report.md` for the first few runs: the regex checks are a safety net, not a replacement for reading.

## Weekly loop

1. `python -m review.weekly_review` lists the numbers, the conversations flagged for reading (audit hits, handovers, abandoned holds, errors) and the questions the assistant couldn't answer. Those questions are your next FAQ entries.
2. Fix `business.json` (a new FAQ entry or a clearer policy) or a rule in `prompt.py`.
3. Add an eval case that reproduces the problem, run the evals, and deploy.

## Configuration

| Env var | Default | |
|---|---|---|
| `ANTHROPIC_API_KEY` | none | required |
| `ASSISTANT_MODEL` | `claude-opus-5-5` | |
| `ASSISTANT_EFFORT` | `low` | chat replies; try `medium` if the evals show it helps |
| `ALLOWED_ORIGINS` | `http://localhost:8000` | comma-separated sites that embed the widget |
| `DATA_DIR` | `data` | logs, calendar DB, callback queue: **contains personal data, keep private** |
| `HANDOVER_WEBHOOK_URL` | none | POSTs `{"text": ...}` for each callback request |

Notes:
- Refusal fallback is enabled (`fallbacks: "default"`). If a safety classifier declines a request, the API retries on a fallback model. If the whole chain still declines, the visitor gets a polite message and the phone number.
- The system prompt and tool definitions are byte-stable and cached. The current date/time is sent each turn as a mid-conversation system message.
- Sessions live in memory (2-hour TTL). If you run several server processes, move `Assistant.sessions` to Redis or a database.
- Before launch, check the privacy and retention rules for the business (e.g. HIPAA for US clinics). This design collects only name, phone, optional email and a short reason. It also never asks about symptoms, but visitors may type them anyway, and that text ends up in the logs.
