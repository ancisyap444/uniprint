# UniPrint Services

A campus printing service for the University of San Carlos, built for **IT 3206N Integrative Programming**.

Students upload a PDF or photo and see the exact price before paying. **ColorSense** finds which pages actually contain color and charges the color rate only for those. Students pay in cash at pickup or with GCash, follow their job live through the queue, and collect it with a QR code or 4-digit PIN. Staff run a queue board for each station, and admins get analytics, inventory (ERP), a sales ledger, and customer and feedback tools (CRM).

**Team:** Francis Vernard Yap, David Anthony Yap, Vinzem Acabo
**Instructor:** Khent Dela Paz

---

## Tech stack (all free)

| Layer | Technology |
|---|---|
| Frontend | HTML, CSS, vanilla JavaScript (no build step), PDF.js, html5-qrcode |
| Backend | PHP 8 REST API (no framework): router, JWT authentication, validation, uniform JSON errors |
| Database | MySQL / MariaDB (XAMPP) |
| External APIs | Brevo (email), Google Identity Services (sign-in), goQR.me (QR codes), PayMongo (GCash, test mode) |
| Docs | OpenAPI 3 + Swagger UI at `/docs/` |

## Run it locally (Windows + XAMPP)

1. **Start MySQL** in the XAMPP Control Panel. Apache is not needed for local testing.
2. **Create the database and demo data.** Open a terminal in this folder and run:
   ```
   C:\xampp\php\php.exe database\install.php
   ```
   This drops and recreates every UniPrint table, so only run it again to reset the demo.
3. **Start the server:**
   ```
   C:\xampp\php\php.exe -S localhost:8000 router.php
   ```
4. Open **http://localhost:8000**.

### Demo accounts (password `UniPrint@2026`)

| Role | Email | What to try |
|---|---|---|
| Student | `student@uniprint.local` | Has a job ready at the Engineering Kiosk (PIN **4821**). Start a print job with **Use the sample report**. |
| Staff | `staff.eng@uniprint.local` | Queue board for the Engineering Kiosk (also `staff.lib@` and `staff.sas@`) |
| Admin | `admin@uniprint.local` | Dashboard, inventory, sales, pricing, customers, feedback, stations, API activity |

### Configuration

The app runs out of the box with XAMPP defaults. To add real keys, copy `config/config.example.php` to `config/config.php` and edit the copy. `config/config.php` is in `.gitignore` and blocked from the web, so keys never leak.

| Setting | Needed for | Without it |
|---|---|---|
| `brevo.api_key`, `brevo.sender_email` | Email notifications | Emails are logged as "skipped" (see Admin, then API activity) |
| `google.client_id` | "Sign in with Google" | The Google button is hidden |
| `payments.driver = 'paymongo'` + `paymongo_secret` (`sk_test_...`) | Real GCash test checkout | A built-in practice checkout is used instead |
| `jwt_secret` | Signing login tokens | A development secret is used. **Change it on the live server.** |

## Project structure

```
api/            index.php (front controller) and routes.php (every endpoint)
src/Core/       Router, Request, Response, Database (PDO), Jwt, Validator, Http (cURL)
src/Middleware/ AuthMiddleware (JWT + role check)
src/Controllers/ Auth, Catalog, File, Job, Staff, Admin, Notification, Feedback, Webhook
src/Services/   Pricing, Queue, Jobs (status rules), Erp, Mailer, Notifier, QrService, Payments, GoogleAuth, Maintenance
database/       schema.sql and install.php
app/            student pages      staff/  queue board      admin/  admin console
assets/js/api.js  the one place the frontend talks to the API (fetch + JWT)
docs/           Swagger UI and openapi.json
tests/run.php   automated unit + end-to-end API tests
cron.php        optional scheduled cleanup
```

## API

Every endpoint is under `/api` and returns JSON. Interactive docs are at **http://localhost:8000/docs/**, and `GET /api` lists all routes.

- **Auth:** `POST /api/auth/login` returns `{ token, user }`. Send `Authorization: Bearer <token>` on protected endpoints.
- **Errors** always look like this:
  ```json
  { "error": { "code": "validation_failed", "message": "Please fix the highlighted fields.", "fields": { "email": "Enter a valid email address." } } }
  ```
- **Status codes:** 200 OK, 201 Created, 401 not signed in, 403 wrong role, 404 not found, 409 conflict (for example the job is already printing), 422 validation, 429 too many login attempts.

## Tests

```
C:\xampp\php\php.exe tests\run.php
```
This creates a separate `uniprint_test` database (the demo data is untouched), starts a test server on port 8099, and runs the unit tests and the end-to-end API tests. One test calls goQR.me, so it needs internet.

## Scheduled cleanup (optional)

The API does this by itself while people use the site. `cron.php` keeps it running when nobody is online:
- cancels GCash jobs left unpaid for 30 minutes
- marks jobs not picked up after 3 days as unclaimed
- deletes uploaded files 24 hours after a job is finished

```
C:\xampp\php\php.exe cron.php
```

## Deploying to Apache (e.g. dcism.org)

1. Upload the folder. Create the tables and starting data by running `php database/install.php` on the server (use `--no-demo` to skip the sample students and jobs). `schema.sql` alone creates empty tables with no stations or accounts.
2. Create `config/config.php` with the server's database login, `app_url`, a new `jwt_secret` and `debug => false`.
3. `.htaccess` sends `/api/...` to the API, passes the Authorization header through, and blocks `src`, `config`, `storage`, `database` and `tests`.
4. Make sure `storage/uploads` is writable by the web server.
