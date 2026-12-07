# UniPrint Services

[![CI](https://github.com/ancisyap444/uniprint/actions/workflows/ci.yml/badge.svg)](https://github.com/ancisyap444/uniprint/actions/workflows/ci.yml)
![PHP 8.2](https://img.shields.io/badge/PHP-8.2-777bb4)
![No framework](https://img.shields.io/badge/framework-none-lightgrey)
![OpenAPI 3](https://img.shields.io/badge/docs-OpenAPI%203-85ea2d)

**A campus printing service with fair pricing, a live queue, and a back office.** Built for IT 3206N Integrative Programming at the University of San Carlos.

At campus print shops you wait in line, pay for color on pages that are mostly black text, and have no idea when your printout will be ready. With UniPrint, students upload a PDF and see the exact price first. **ColorSense** charges the color rate only on pages that actually have color. Students pick the station that will finish soonest, pay by cash or (simulated) GCash, watch the job move through the queue live, and collect it with a QR code or a 4-digit PIN.

The backend is a **framework-free PHP 8 REST API**. The router, middleware, JWT, validation, sessions, outbox and audit log are all written by hand, so every layer can be read and explained.

| Smart station picker | Live job tracker |
|---|---|
| ![Station picker ranking stations by ready time](docs/screenshots/station-picker.png) | ![Job tracker updating to "Printing now" without a reload](docs/screenshots/live-tracker.png) |
| **Staff queue board** | **Tamper-evident audit trail** |
| ![Staff queue board with queued, printing and ready columns](docs/screenshots/staff-board.png) | ![Admin audit trail with a verified hash chain](docs/screenshots/audit-trail.png) |

---

## What it does

- **Students:** upload, live price quote (ColorSense), choose a station, pay with cash or GCash, live tracking, QR/PIN pickup, notifications, feedback.
- **Staff:** a queue board per station (queued → printing → ready → handed over), QR scanner, PIN entry, station status.
- **Admins:** analytics, **ERP** (paper and ink inventory with automatic stock deduction, restocks, sales ledger, pricing), **CRM** (customer history, feedback), stations, API activity, email outbox, audit trail.

## Engineering highlights

| Feature | How it works | Where |
|---|---|---|
| **Smart station picker** | Ranks every station by estimated *ready time*: opening delay + queue ahead + this job's print time. Rush jobs skip queued regular jobs. Blocks stations that are closed, black-and-white only or out of stock. Penalises low stock and "might not finish before closing". Labels the best pick and the fastest. Written as a pure function, so it's unit-tested. | `src/Services/StationAdvisor.php` |
| **Live updates (SSE)** | The job tracker, staff board and notification bell update through Server-Sent Events on `job:REF`, `station:ID` and `user:ID` channels. `Last-Event-ID` resumes after a reconnect, and the page falls back to polling if the stream drops. | `src/Services/Live.php`, `src/Controllers/StreamController.php` |
| **Email outbox with retries** | Emails are written to `email_queue` *in the same transaction* as the change that triggers them (transactional outbox), so an email is never lost or sent for a rolled-back change. A worker claims rows atomically and retries 429/5xx failures with exponential backoff (1 min, 5 min, 25 min, 2 h). Admins can see and retry failures. | `src/Services/EmailQueue.php`, `worker.php` |
| **httpOnly cookie sessions** | Short-lived access JWT (15 min) plus a rotating refresh token (30 days), both in httpOnly SameSite cookies, so JavaScript never sees a token. Reusing an old refresh token revokes the session (theft detection). Users can see and sign out their devices. CSRF is blocked with SameSite plus an Origin check. `Authorization: Bearer` still works for API clients. | `src/Services/Sessions.php`, `src/Middleware/AuthMiddleware.php` |
| **Idempotency keys** | `POST`s that create jobs, take payment, reprint or restock accept an `Idempotency-Key` header. A retried request replays the first response (`Idempotent-Replayed: true`) instead of charging twice. | `src/Middleware/IdempotencyMiddleware.php` |
| **Tamper-evident audit trail** | Every staff/admin action (price, stock, station and job-status changes, refunds, sign-ins) is logged with a before/after diff. Rows are hash-chained with SHA-256, and database triggers reject `UPDATE`/`DELETE`. The admin page re-hashes the whole chain to prove nothing was edited. | `src/Services/Audit.php` |
| **ColorSense pricing** | PDF.js renders each page in the browser and finds pages that contain color. The server re-checks the page counts and recalculates the price, so the client can't set its own price. | `assets/js/pages/print.js`, `src/Services/Pricing.php` |

## Architecture

```mermaid
flowchart LR
    subgraph Browser
        UI["HTML + vanilla JS<br/>(student, staff, admin)"]
        API["assets/js/api.js<br/>fetch, refresh, retries,<br/>Idempotency-Key"]
        ES["EventSource<br/>(live updates)"]
        UI --> API
        UI --> ES
    end

    subgraph PHP["PHP 8 REST API"]
        FC["api/index.php<br/>front controller"] --> R[Router]
        R --> AM["AuthMiddleware<br/>cookie or Bearer JWT, roles"]
        AM --> IM[IdempotencyMiddleware]
        IM --> C[Controllers]
        C --> S["Services<br/>Pricing, Queue, Jobs, ERP,<br/>StationAdvisor, Audit"]
    end

    DB[("MySQL / MariaDB")]
    W["worker.php / cron.php"]
    Brevo["Brevo<br/>email API"]
    Google["Google Identity"]
    QR["goQR.me"]

    API -- "JSON over HTTPS" --> FC
    ES -- "text/event-stream" --> FC
    S --> DB
    S -- "outbox row (same transaction)" --> DB
    W -- "claim + send + backoff" --> DB
    W --> Brevo
    C --> Google
    C --> QR
```

### Job lifecycle

```mermaid
stateDiagram-v2
    [*] --> pending_payment: GCash selected
    [*] --> queued: cash at pickup
    pending_payment --> queued: paid
    pending_payment --> cancelled: unpaid after 30 min
    queued --> printing: staff starts
    printing --> ready: staff marks ready
    ready --> claimed: QR / PIN handover
    ready --> unclaimed: not collected in 3 days
    unclaimed --> claimed
    queued --> cancelled
    printing --> cancelled
    ready --> cancelled
    claimed --> [*]
    cancelled --> [*]
```

Every arrow is enforced in one place (`Jobs::TRANSITIONS`). A change outside it returns `409 Conflict`. Each transition writes a job event, an audit entry, a live update and (when needed) a queued email, all in one transaction.

---

## Quick start

### Option A: Docker (one command)

```bash
docker compose up --build
```

Open **http://localhost:8080**. This starts MariaDB, the app on Apache, and a background email worker. The database and demo data are created on the first start.

### Option B: Windows + XAMPP

1. Start **MySQL** in the XAMPP Control Panel (Apache isn't needed).
2. Create the database and demo data. This **drops and recreates** every UniPrint table, so run it again whenever the schema changes or you want to reset the demo:
   ```
   C:\xampp\php\php.exe database\install.php
   ```
3. Start the server:
   ```
   C:\xampp\php\php.exe -S localhost:8000 router.php
   ```
4. Open **http://localhost:8000**. Optionally run `C:\xampp\php\php.exe worker.php` in a second terminal to send emails in the background. Without it, the API sends them right after each response.

### Demo accounts (password `UniPrint@2026`)

| Role | Email | What to try |
|---|---|---|
| Student | `student@uniprint.local` | Start a job with **Use the sample report** and watch the station picker. Open the job, then move it on the staff board in another window. |
| Staff | `staff.eng@uniprint.local` | Queue board for the Engineering Kiosk (also `staff.lib@` and `staff.sas@`). |
| Admin | `admin@uniprint.local` | Dashboard, ERP, CRM, email outbox, **Audit trail**. |

### Configuration

It runs out of the box. Real keys go in `config/config.php` (copy `config/config.example.php`; the file is git-ignored and blocked from the web) or in environment variables, which Docker uses:

| Variable | Purpose |
|---|---|
| `UNIPRINT_DB_HOST`, `_PORT`, `_NAME`, `_USER`, `_PASS` | Database connection |
| `UNIPRINT_APP_URL`, `UNIPRINT_DEBUG` | Public URL (used in emails and the CSRF Origin check), debug errors |
| `UNIPRINT_JWT_SECRET` | Signs access tokens. **Set your own on any public server.** |
| `UNIPRINT_BREVO_API_KEY`, `UNIPRINT_BREVO_SENDER` | Real email. Without them, emails are marked "skipped" in the outbox. |
| `UNIPRINT_GOOGLE_CLIENT_ID` | "Sign in with Google". Without it, the button is hidden. |
| `UNIPRINT_QUEUE_DRAIN_AFTER_RESPONSE` | `false` when a separate worker sends the emails (as in Docker) |

## Tests

```bash
composer install          # once, for PHPUnit
composer test             # unit tests (PHPUnit): pricing, station picker, security, reliability
composer test:e2e         # end-to-end: real server + throwaway database, 120+ API checks
```

The end-to-end suite (`tests/run.php`) creates a separate `uniprint_test` database, so the demo data is untouched. It starts its own server and drives the real HTTP API through cookie sessions, refresh-token reuse, idempotent replays, SSE resume, the email outbox's backoff, and audit-chain tamper detection. **GitHub Actions** runs lint, unit and end-to-end tests against MariaDB on every push.

## API

Everything is under `/api` and returns JSON. The full reference is **OpenAPI 3** with Swagger UI at **`/docs/`**, and `GET /api` lists every route.

```json
{ "error": { "code": "validation_failed", "message": "Please fix the highlighted fields.",
             "fields": { "email": "Enter a valid email address." } } }
```

Status codes: `200`/`201` OK, `401` not signed in, `403` wrong role, `404`, `409` invalid state change or key in use, `422` validation, `429` rate limited.

## Project structure

```
api/              index.php (front controller), routes.php (every endpoint)
src/Core/         Router, Request, Response (JSON + SSE), Database, Jwt, Validator, Http
src/Middleware/   AuthMiddleware, IdempotencyMiddleware
src/Controllers/  Auth, Catalog, File, Job, Staff, Admin, Notification, Feedback, Stream
src/Services/     Pricing, Queue, StationAdvisor, Jobs, Erp, Sessions, Audit, Live,
                  EmailQueue, Mailer, Notifier, Payments, GoogleAuth, QrService, Maintenance
database/         schema.sql, install.php
app/ staff/ admin/  student, staff and admin pages
assets/js/api.js  the one place the frontend talks to the API
docs/             Swagger UI, openapi.yaml, screenshots
tests/            Unit/ (PHPUnit), run.php (end-to-end)
worker.php        email worker  ·  cron.php  scheduled cleanup + email
Dockerfile, docker-compose.yml, .github/workflows/ci.yml
```

## Deploying to Apache

1. Upload the folder and run `php database/install.php --no-demo` on the server.
2. Set the database login, `app_url`, a new `jwt_secret` and `debug => false` in `config/config.php` or in environment variables.
3. `.htaccess` sends `/api/...` to the API and blocks `src`, `config`, `storage`, `database`, `tests`, `vendor` and `docker`.
4. Make `storage/uploads` writable, and schedule `php cron.php` every few minutes. It cancels unpaid GCash jobs, marks uncollected jobs, deletes old files and sends queued emails.

## Team
**[Francis Vernard Yap](https://github.com/ancisyap444) · David Anthony Yap · Vinzem Acabo**

**Francis Vernard Yap · David Anthony Yap · Vinzem Acabo**
Instructor: Khent Dela Paz · IT 3206N Integrative Programming, University of San Carlos

**My role:** I designed and built the REST API, database, and the staff/admin consoles.
