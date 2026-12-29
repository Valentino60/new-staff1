# Iceberry Technology

Responsive company website and customer/admin portal. Public pages use plain HTML, CSS, and JavaScript. The API is PHP 8.4 with SQLite; Vercel serves the site and proxies `/api/*` to the persistent PHP service.

## What's included

- Public home, about, services, portfolio, team, insights, careers, contact, and FAQ sections.
- The 18 requested services, each with a separate illustration, live service search, and detail action.
- Accessible navigation, mobile menu, reduced-motion support, light/dark theme, metadata, `robots.txt`, sitemap template, and a 404 page.
- Customer registration, sign-in/out, password reset/change, profile management, project progress and files, service requests, invoices, payment requests, support tickets and replies, and notifications.
- Admin/staff portal with dashboard, users, customers, employees and profile photos, services, projects and updates, service requests, invoices, blog, vacancies, applications/CV downloads, contact messages, support tickets, settings, and audit history.
- Password hashing, role/permission checks, CSRF tokens, login/reset/contact throttling, SQL prepared statements, file type/size checks, private document storage, and audit records.
- Invoice print view supports the browser's **Print / Save as PDF**. Payment requests remain pending until an authenticated provider callback confirms them.

Demonstration portfolio pieces are labelled. The site does not invent customer testimonials or real company/team history.

## Run locally

Requirements: PHP 8.4 with `pdo_sqlite`, `mbstring`, `curl`, and `fileinfo`; Python 3 is only needed for the API smoke test.

```sh
export APP_ENV=development
export APP_SECRET="$(php -r 'echo bin2hex(random_bytes(32));')"
export ADMIN_EMAIL="you@example.com"
export ADMIN_PASSWORD="use-a-unique-password-of-at-least-14-characters"
export DATABASE_PATH="backend/storage/iceberry.sqlite"
export UPLOADS_DIR="backend/storage/uploads"

php backend/setup.php
php -S 127.0.0.1:8000 router.php
```

Open `http://127.0.0.1:8000`. The setup command creates the relational schema, roles/permissions, the 18 service records, company settings, and the first administrator. It is safe to run again; it does not reset an existing administrator password. Do not use the example password in production.

## Email and payments

- Contact submissions and alerts are stored in the database and shown in the admin portal. To send email, set `MAIL_FROM` to a verified sender and configure `RESEND_API_KEY`; without these settings, email delivery is not enabled.
- M-Pesa/provider initiation is not enabled by default. Payment requests are stored as pending. Configure a provider adapter and set `PAYMENT_WEBHOOK_SECRET` before accepting callbacks at `POST /api/payments/mpesa/callback`; never treat a client-side return as payment confirmation.
- Customer CVs and project/support attachments are limited to 5 MB and kept outside public storage in production.

## Tests and formatting

```sh
npm install
npm run format:check
php -l backend/api.php
php -l backend/setup.php
```

With the app running and an administrator account created:

```sh
ICEBERRY_BASE_URL=http://127.0.0.1:8000 \
ICEBERRY_ADMIN_EMAIL="$ADMIN_EMAIL" \
ICEBERRY_ADMIN_PASSWORD="$ADMIN_PASSWORD" \
python3 tests/api-smoke.py
```

The smoke test checks public catalog/contact, login, admin authorization/dashboard, customer registration, service requests, support, and invoice/payment state.

## Deploy from GitHub

The repository includes `render.yaml` and `vercel.json`. Vercel does not provide persistent PHP/SQLite storage, so the PHP API runs as a Docker web service with a persistent Render disk; the Vercel function proxies API traffic on the same origin so the session cookie and CSRF checks work.

1. Push this repository to GitHub and create the Render web service from `render.yaml`. Set `ADMIN_EMAIL`, a unique `ADMIN_PASSWORD` (14+ characters), `APP_URL` (the Vercel site URL), and optional verified `MAIL_FROM`/`RESEND_API_KEY`. Keep the generated `APP_SECRET`; set a separate random `PAYMENT_WEBHOOK_SECRET` only when configuring a real provider.
2. Import the same GitHub repository into Vercel. Use the repository root as the project root and set `API_ORIGIN` to the Render API origin, e.g. `https://iceberry-api.onrender.com` (no trailing slash). Vercel serves the static site and deploys `api/[...path].js` as the secure same-origin API proxy.
3. Update Render's `APP_URL` to the final Vercel domain, redeploy, then test `/api/health`, registration, sign-in, contact submission, uploads, and admin permissions.
4. Replace the placeholder host in `sitemap.xml`, attach the production domain, and enable HTTPS before launch.

The included Render service uses SQLite on a persistent disk and is intended for a single API instance. For horizontal scaling, migrate to a managed PostgreSQL database and shared object storage before increasing the number of API instances. Configure email and payment-provider credentials only in the hosting provider's secret environment settings—never in GitHub or browser code.

## Important configuration limits

Google Maps, social destinations, SMTP/email, M-Pesa initiation, and production payment-provider callbacks require real company accounts/credentials and must be configured before those external integrations can operate. No successful payment is recorded without the server-side provider callback.
