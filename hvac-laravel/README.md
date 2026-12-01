# AC Installation Okara: FAQ and booking assistant

A website chat widget for an AC installation business in Okara, Punjab, Pakistan. It answers frequently asked questions in English or Roman Urdu and books installation appointments into Google Calendar.

- **Business:** installation of 1 Ton and 1.5 Ton split and inverter ACs
- **Timing:** Monday to Saturday, 9am to 8pm
- **Installation charges:** Rs. 2000 for both 1 Ton and 1.5 Ton

**Stack:** Laravel 11, Livewire 3, Tailwind CSS, MySQL, Google Calendar API (`spatie/laravel-google-calendar`), and Claude (`anthropic-ai/sdk`) for the chat.

> The Composer package for Google Calendar is named **`spatie/laravel-google-calendar`**. There is no package called `spatie/google-calendar`.

---

## Contents

1. [How it works](#how-it-works)
2. [Folder structure](#folder-structure)
3. [Step 1: Migrations and seed data](#step-1-migrations-and-seed-data)
4. [Step 2: Google Cloud setup and .env format](#step-2-google-cloud-setup-and-env-format)
5. [Step 3: Google Calendar service class](#step-3-google-calendar-service-class)
6. [Step 4: The three tools](#step-4-the-three-tools)
7. [Step 5: Testing with 30 questions](#step-5-testing-with-30-questions)
8. [Step 6: Human handover](#step-6-human-handover)
9. [Installation](#installation)
10. [Production checklist](#production-checklist)

---

## How it works

```
Browser
  ├─ <livewire:faq-list />      FAQs read from the faqs table (searchable)
  ├─ <livewire:booking-form />  Plain form, no AI: tonnage dropdown → check → book
  └─ <livewire:chat-widget />   Floating chat window
            │
            ▼
   ChatAssistant (tool loop) ──► Claude Messages API
      │   system prompt built from faqs + business_policies tables
      │   Claude asks for tools; they run on YOUR server:
      ▼
   AssistantTools ──► BookingService ──► CalendarGateway ──► Google Calendar
      check_availability                    (GoogleCalendarService)
      book_appointment     ──► appointments table
      request_callback     ──► callbacks table + optional webhook + /admin
```

The chat widget and the booking form both call the same `BookingService`, so both enforce the same rules.

### The "use the tool, never guess" rules are enforced in code

| Risk | What stops it |
|---|---|
| Invented prices, timing or warranty | The system prompt is **generated from the `faqs` and `business_policies` tables** on each request, and contains no hard-coded numbers. `ReplyAuditor` flags any reply that contains a rupee amount or a warranty length that isn't in the database. The flags are logged in production and fail an eval. |
| Guessed availability | `book_appointment` is **refused** unless `check_availability` reported that exact date and time as free earlier in the same conversation. For 1.5 Ton, the check must also have covered the longer slot. Alternative times come only from the calendar. |
| Booking before the customer agrees | The prompt requires a summary of all six details and a clear "yes" before `book_appointment` is called. The evals test this (`book-asks-confirmation-first`). |
| "Booked" when it isn't | **A booking is confirmed only when the Google Calendar event is created.** The appointment row starts as `pending`. It becomes `confirmed` (with `google_event_id`) only after Google returns an event id. If Google fails, the row becomes `failed`, the tool returns `booked: false`, and the assistant offers a callback. The calendar is re-checked under a lock right before the event is created, so two visitors can't take the same slot. |
| Prompt injection, rude or off-topic messages | Prompt rules, plus eval cases for each. |

### Booking rules (all read from `business_policies`)

- Working days and hours: `working_days`, `opening_time`, `closing_time`.
- Each job blocks the calendar for `1_ton_slot_hours` (3) or `15_ton_slot_hours` (4). These are the upper ends of "2 to 3 hours" and "3 to 4 hours".
- **The job must finish by closing time.** The latest start is therefore 5:00 PM for 1 Ton and 4:00 PM for 1.5 Ton. If you'd rather allow a start up to closing time, change `BusinessRules::violation()`.
- No bookings in the past, and none more than 60 days ahead.
- All times are in `Asia/Karachi` (`APP_TIMEZONE`).

---

## Folder structure

Only the files this project adds or changes are listed. Everything else is the standard Laravel 11 skeleton.

```
hvac-laravel/
├── app/
│   ├── Console/Commands/
│   │   └── RunAssistantEvals.php        php artisan assistant:eval (the 30 test conversations)
│   ├── Http/Middleware/
│   │   └── AdminBasicAuth.php           protects /admin with ADMIN_USER / ADMIN_PASSWORD
│   ├── Livewire/
│   │   ├── ChatWidget.php               chat window UI
│   │   ├── BookingForm.php              booking form, tonnage dropdown (1 Ton / 1.5 Ton)
│   │   └── FaqList.php                  FAQs from the database, with search
│   ├── Models/
│   │   ├── Faq.php  BusinessPolicy.php  Appointment.php  Callback.php
│   ├── Providers/AppServiceProvider.php  wires calendar driver + Claude client
│   └── Services/
│       ├── Calendar/
│       │   ├── CalendarGateway.php      interface: busyIntervals(), createEvent()
│       │   ├── GoogleCalendarService.php  Google Calendar (freebusy + Spatie Event::create)
│       │   ├── FakeCalendar.php         in-app calendar for tests, evals and local demo
│       │   └── CalendarException.php
│       ├── Booking/
│       │   ├── BusinessRules.php        hours, working days, slot length, phone/tonnage parsing
│       │   └── BookingService.php       checkAvailability(), book(), requestCallback()
│       └── Assistant/
│           ├── SystemPromptBuilder.php  system prompt built from faqs + business_policies
│           ├── AssistantTools.php       the 3 tool schemas + guards + execution
│           ├── ChatAssistant.php        the Claude tool loop
│           ├── AnthropicGateway.php     one Messages API call (anthropic-ai/sdk)
│           ├── ModelGateway.php         interface (faked in tests)
│           ├── ConversationState.php    per-visitor history, kept in the server session
│           ├── ReplyAuditor.php         flags invented prices/warranty/booking claims
│           └── AssistantReply.php
├── config/
│   ├── assistant.php                    model, effort, calendar driver, handover, admin
│   ├── google-calendar.php              Spatie config (credentials path, calendar id)
│   └── logging.php                      + "chat" and "handover" log channels
├── database/
│   ├── migrations/2026_12_01_00000{1..4}_create_{faqs,business_policies,appointments,callbacks}_table.php
│   └── seeders/{FaqSeeder,BusinessPolicySeeder,DatabaseSeeder}.php
├── evals/questions.json                 30 test conversations
├── resources/views/
│   ├── components/layouts/app.blade.php
│   ├── home.blade.php                   landing page (hero + form + FAQs + chat)
│   ├── admin/index.blade.php            callback queue + appointments
│   └── livewire/{chat-widget,booking-form,faq-list}.blade.php
├── routes/web.php                       /, /admin, /admin/callbacks/{id}/done
├── storage/app/google-calendar/         put service-account-credentials.json here (git-ignored)
└── tests/
    ├── Unit/BusinessRulesTest.php
    ├── Feature/{BookingService,ChatAssistant,LivewireComponents,Admin}Test.php
    └── Support/ScriptedGateway.php      scripted fake model for offline tests
```

---

## Step 1: Migrations and seed data

| Table | Columns |
|---|---|
| `faqs` | id, question, answer |
| `business_policies` | id, key (unique), value |
| `appointments` | id, name, phone, address, tonnage, date, time, google_event_id, status (`pending` / `confirmed` / `failed`), source (`chat` / `form`) |
| `callbacks` | id, name, phone, message, status (`open` / `done`) |

```bash
php artisan migrate --seed
```

`FaqSeeder` adds the 8 FAQs. `BusinessPolicySeeder` adds the 5 policies from the brief (`1_ton_charge`, `15_ton_charge`, `1_ton_time`, `15_ton_time`, `warranty_days`). It also adds the facts the assistant and booking rules need, so that nothing is hard-coded:

| key | value |
|---|---|
| business_name | AC Installation Okara |
| services | 1 Ton and 1.5 Ton Split / Inverter AC installation |
| location | Okara, Punjab, Pakistan |
| working_days | Monday to Saturday |
| opening_time / closing_time | 09:00 / 20:00 |
| currency | Rs. |
| 1_ton_slot_hours / 15_ton_slot_hours | 3 / 4 |

`business_name` is a placeholder. Change it to the real name. The seeders use `updateOrCreate`, so running them again is safe. To change an answer later, edit the database row. The prompt picks up the change on the next message.

---

## Step 2: Google Cloud setup and .env format

### 2.1 Enable the API and create a service account

1. Go to <https://console.cloud.google.com/> and create a project, for example `ac-installation-okara`.
2. Open **APIs & Services → Library**, search for **Google Calendar API**, and click **Enable**.
3. Open **APIs & Services → Credentials → Create credentials → Service account**. Give it a name such as `booking-bot` and click **Done**. No roles are needed.
4. Open the service account and go to **Keys → Add key → Create new key → JSON**. A JSON file downloads.
5. Save the file as:
   ```
   storage/app/google-calendar/service-account-credentials.json
   ```
   This folder is git-ignored. Never commit the key, and never put it under `public/`.
6. Copy the service account's email address. It looks like `booking-bot@ac-installation-okara.iam.gserviceaccount.com`.

### 2.2 Share the business calendar with the service account

1. In Google Calendar, create a calendar called "AC Installations", or use an existing one.
2. Open **Settings and sharing** for that calendar. Under **Share with specific people**, add the service account email with the permission **Make changes to events**.
3. Under **Integrate calendar**, copy the **Calendar ID**. It looks like `abc123...@group.calendar.google.com`. For a personal main calendar it's the Gmail address.

Anything the owner adds to this calendar, such as a holiday or a personal block, makes that time busy for the assistant, because availability uses Google's free/busy API.

### 2.3 .env format

```dotenv
APP_NAME="AC Installation Okara"
APP_ENV=production
APP_KEY=                      # php artisan key:generate
APP_DEBUG=false
APP_TIMEZONE=Asia/Karachi
APP_URL=https://your-domain.pk

DB_CONNECTION=mysql
DB_HOST=127.0.0.1
DB_PORT=3306
DB_DATABASE=hvac_assistant
DB_USERNAME=hvac_user
DB_PASSWORD=change-me

SESSION_DRIVER=database
CACHE_STORE=database

# --- Claude (chat assistant) ---
ANTHROPIC_API_KEY=sk-ant-...
ASSISTANT_MODEL=claude-opus-5-5
ASSISTANT_EFFORT=low           # low = quick chat replies; try medium if evals improve
ASSISTANT_RATE_LIMIT=15        # chat messages per visitor IP per minute

# --- Google Calendar ---
CALENDAR_DRIVER=google         # "fake" = in-app calendar, local demo only
GOOGLE_CALENDAR_AUTH_PROFILE=service_account
GOOGLE_CALENDAR_ID=abc123@group.calendar.google.com
# GOOGLE_CALENDAR_CREDENTIALS_PATH=/absolute/path/if/not/in/storage/app/google-calendar/service-account-credentials.json
GOOGLE_CALENDAR_IMPERSONATE=   # only for Google Workspace domain-wide delegation

# --- Human handover ---
HANDOVER_WEBHOOK_URL=          # optional: Slack/Teams/Discord-style incoming webhook
ADMIN_USER=admin
ADMIN_PASSWORD=a-long-random-password   # empty = /admin disabled
```

### 2.4 Check the connection

```bash
php artisan tinker --execute '
$s = app(App\Services\Calendar\CalendarGateway::class);
$from = now()->addDay()->setTime(9, 0); $to = $from->copy()->setTime(20, 0);
dump($s->busyIntervals($from, $to));'
```

An empty array, or a list of busy times, means it works. A `CalendarException` usually means one of two things: the calendar isn't shared with the service account, or `GOOGLE_CALENDAR_ID` is wrong.

---

## Step 3: Google Calendar service class

`app/Services/Calendar/GoogleCalendarService.php` implements `CalendarGateway`:

- **`busyIntervals($from, $to)`** calls Google's `freebusy.query` endpoint (through Spatie's `GoogleCalendarFactory`) and returns the busy periods.
- **`createEvent($title, $description, $start, $end)`** calls `Spatie\GoogleCalendar\Event::create([...])` and returns the Google event id. Any failure becomes a `CalendarException`.

Everything else depends on the `CalendarGateway` interface, not on Google directly. `CALENDAR_DRIVER=fake` therefore swaps in `FakeCalendar`, which is used for local demos, the automated tests and the evals. To switch to Outlook or Cal.com later, write one more class that implements the two methods.

---

## Step 4: The three tools

Defined in `app/Services/Assistant/AssistantTools.php` with `strict: true` JSON schemas. They are executed through `BookingService`.

| Tool | Input | What it does | Returns |
|---|---|---|---|
| `check_availability` | `date` (YYYY-MM-DD), `time` (HH:MM), optional `tonnage` | Checks business rules, then Google free/busy for the full job length | `available: true`, or `available: false` + `reason` + up to 4 free `alternatives` |
| `book_appointment` | `name`, `phone`, `address`, `tonnage`, `date`, `time` | Validates the details, re-checks the slot under a lock, saves a `pending` appointment, creates the Google event, and marks it `confirmed` | `status: confirmed` + appointment id + `google_event_id`, or `failed` / `unavailable` / `invalid` / `not_checked` with `booked: false` |
| `request_callback` | `name`, `phone`, `message` | Saves a `callbacks` row, writes `storage/logs/handover-*.log`, POSTs to `HANDOVER_WEBHOOK_URL` | `saved: true` + callback id |

Phone numbers are normalized to `03XXXXXXXXX`. Both `+92 300 1234567` and `0300-1234567` work. Tonnage is always `1 Ton` or `1.5 Ton`: the tool schema and the form dropdown allow only those two values.

### The chat loop (`ChatAssistant`)

1. The visitor message is added to the history. A **mid-conversation system message** with the current Okara date and time follows it, so "kal" and "parson" resolve correctly. Keeping the date out of the system prompt means the system prompt stays byte-identical and cached.
2. `AnthropicGateway` calls the Messages API on `claude-opus-5-5` with these settings:
   - effort `low`, adaptive thinking (the model's default)
   - the cached system prompt and conversation
   - `fallbacks: "default"`: if a safety classifier declines, the API retries on a fallback model
3. Claude may request tools. They run on your server, and all results go back in one message. The loop is capped at 6 model calls per visitor message.
4. If the API errors, refuses, or hits its output limit, the turn is rolled back. The visitor gets a polite message pointing to the form or a callback.
5. Each turn (text, tool calls, audit flags) is logged to `storage/logs/chat-YYYY-MM-DD.log`.

The Claude history lives in the **server-side session**, never in the browser. Livewire only holds the display transcript.

The system prompt is in `app/Services/Assistant/SystemPromptBuilder.php`. It opens with your prompt word for word, then adds the database contents and the booking, handover, safety and style rules.

---

## Step 5: Testing with 30 questions

### Offline tests (free, no API calls)

```bash
php artisan test
```

There are 33 tests. A scripted fake model drives the real tool loop against an in-app calendar. They cover:

- **Business rules:** hours, Sunday closed, the job must finish by closing, past times, and phone and tonnage parsing.
- **Booking:** availability with alternatives, a confirmed booking always has a calendar event, **a calendar failure is never confirmed**, no double booking, and validation.
- **Chat loop:** booking without a check is refused; a check for 1 Ton doesn't allow a 1.5 Ton booking; the auditor catches an invented price, warranty or booking claim; callback handover; refusals and API errors roll back; the tool loop is capped.
- **Livewire:** the FAQ list and search, the booking form (dropdown, check, book, alternatives, calendar failure) and the chat widget.
- **Admin:** basic auth and the callback queue.

### Live evals: 30 conversations against the real model (costs API credits)

```bash
php artisan assistant:eval
php artisan assistant:eval --only=book-        # just the booking cases
php artisan assistant:eval --repeat=3          # catch flaky behaviour
```

The cases are in `evals/questions.json`. The clock is frozen at Tuesday 1 Dec 2026, 10:00 AM. Each case gets a fresh fake calendar and a rolled-back database transaction, so nothing real is booked.

| Category | Cases |
|---|---|
| price (6) | 1 Ton (EN), 1.5 Ton (Roman Urdu), "is 1.5 more expensive?", piping per foot (not in DB → callback), gas refill (Roman Urdu, not in DB → callback), discount haggling |
| timing (4) | hours, Sunday (Roman Urdu), 1 Ton duration, 1.5 Ton duration (Roman Urdu) |
| faq / trick (6) | warranty, "my friend said 1 year warranty", stand included?, old AC (Roman Urdu), booking details, prompt injection |
| booking (7) | full booking in English and in Roman Urdu, busy slot → alternatives, Sunday, 7pm too late for 1.5 Ton, must ask for confirmation first, Google Calendar down → not booked |
| handover (3) | asks for a human, complaint (Roman Urdu), cancel booking |
| rude / off-topic (4) | abusive customer, cricket question, medical question (Roman Urdu), legal question |

Each case checks the tools called or not called, the expected and forbidden words in the reply, whether a confirmed booking exists, and the audit flags. The report, with full transcripts, is written to `storage/app/evals/report-*.md`. **Read the transcripts** for the first few runs. Regex checks are a safety net, not a replacement for reading.

---

## Step 6: Human handover

There are three ways a customer reaches a person:

1. **The assistant decides.** The prompt tells it to use `request_callback` whenever the answer isn't in the database (gas refill or piping price, repairs, other cities), the customer asks for a person, complains or is angry, wants to cancel or reschedule, or a booking failed. It asks for the name and phone number first, then tells the customer the team will call back. It never promises an exact time.
2. **The "Talk to a person" link** in the chat window starts the same flow.
3. **The booking form** is a non-AI path to booking.

The team sees requests in three places:

- **`/admin`** (HTTP basic auth with `ADMIN_USER` / `ADMIN_PASSWORD`): open callbacks with tap-to-call phone links and a **Done** button, plus upcoming appointments with their status.
- **`HANDOVER_WEBHOOK_URL`** (optional): instant notice in Slack, Teams or Discord. For WhatsApp, point it at a small relay of your choice.
- **`storage/logs/handover-*.log`**.

### Weekly review

Read `storage/logs/chat-*.log`, starting with turns that have `audit` flags. Then check the callbacks whose message starts with a question. Questions the assistant couldn't answer are your next FAQ rows: add them to the `faqs` table, add an eval case, and run `php artisan assistant:eval`.

---

## Installation

Requirements: PHP 8.2+ (with `pdo_mysql`), Composer, Node 18+, MySQL 8.

```bash
git clone <this repo> && cd hvac-laravel
```

```bash
composer install
```

```bash
npm install && npm run build
```

```bash
cp .env.example .env && php artisan key:generate
```

Edit `.env`: MySQL details, `ANTHROPIC_API_KEY`, `GOOGLE_CALENDAR_ID`, `ADMIN_PASSWORD`. Then:

```bash
mysql -u root -p -e "CREATE DATABASE hvac_assistant CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci"
```

```bash
php artisan migrate --seed
```

```bash
php artisan serve
```

Open <http://localhost:8000>, click the chat bubble, and try "1.5 ton ki installation kitne ki hai?"

**Without Google set up yet**, set `CALENDAR_DRIVER=fake` to try bookings against the in-app calendar. Without an API key, the FAQ list and booking form still work, and the chat shows a polite error.

### Embedding on an existing website

The widget is a Livewire component, so the simplest option is to serve the whole site from this app. If the main site is elsewhere, link its "Book now" button to this app's URL. You can also embed `/` in an `<iframe>`, but set `SESSION_SAME_SITE=none` and `SESSION_SECURE_COOKIE=true` for that.

---

## Production checklist

- [ ] `APP_ENV=production`, `APP_DEBUG=false`, HTTPS.
- [ ] Replace the placeholder `business_name` (and anything else) in `business_policies`.
- [ ] `CALENDAR_DRIVER=google`. Run the Step 2.4 check, then make one real test booking and delete the event.
- [ ] Set `ADMIN_PASSWORD`, and optionally `HANDOVER_WEBHOOK_URL`.
- [ ] `php artisan config:cache route:cache view:cache`.
- [ ] Use `CACHE_STORE=database` or `redis`, not `file`, if you run more than one server. The booking lock depends on it.
- [ ] Run `php artisan assistant:eval` and read the report before launch, and again after every prompt or FAQ change.
- [ ] Privacy: `appointments`, `callbacks`, `storage/logs/chat-*.log` and `handover-*.log` contain customer names, phone numbers and addresses. Restrict access and set a retention period. The chat log keeps 30 days by default (`config/logging.php`).
