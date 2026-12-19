# Maringotka na Závadke

A and booking-management application for `Maringotka na Závadke` built with Nette, Latte, PHP and PostgreSQL.

## Features

- Accommodation information, gallery, surroundings, pricing and contact pages.
- Public booking form with availability checks, blocked dates and price calculation.
- Configurable last bookable **night**.
- Administrative management of booking requests, confirmed stays, cancellations and payment status.
- Gift voucher campaigns, booking request, including PDF generation.
- Localized pages and transactional e-mail templates.
- Queued booking and voucher e-mails.
- A scheduled reminder workflow. The reminder links to existing administrator actions.
- Cloudflare Turnstile support for public forms.

## Local development

### Requirements

- Docker Engine or Docker Desktop
- Docker Compose v2

### Start the application

From the repository root:

```bash
cp .env.example .env
# Set a unique password for the local database in .env.
docker compose config --quiet
docker compose up --build -d
docker compose exec -T php composer install --no-interaction --prefer-dist
docker compose exec -T php php bin/migrate.php
docker compose exec -T php php bin/check-app.php
```

Open <http://localhost:8080/>. The booking form is at `/rezervacia` and the admin login is at `/admin/login`.

Change `HTTP_PORT` in your local `.env` file if port `8080` is already in use.

To initialize an administrator account on a fresh local database:

```bash
docker compose exec -T php php bin/admin-init.php
```

Store the displayed password securely. Running the initialization command again may change the account credentials.

### Local configuration

Configuration for Docker Compose is loaded from `.env`. Start with `.env.example` and supply the values.

Do **not** commit `.env`, passwords, API keys, database dumps or personal data. Do not copy private environment configuration into your local setup. And the most important, do not let shitty AI do that for you and you overlook it. You are always responsible, not AI.

## Development commands

```bash
# Containers and logs
docker compose ps
docker compose logs --tail=100 web php db

# Database and application checks
docker compose exec -T php php bin/check-db.php
docker compose exec -T php php bin/check-app.php

# Apply any pending database migrations
docker compose exec -T php php bin/migrate.php

# Tests and static analysis
docker compose exec -T php composer check

# Inspect the booking e-mail queue without sending messages
docker compose exec -T php php bin/booking-mail-status.php

# Preview eligible unpaid-booking reminders without sending e-mails
# (available after adding the reminder workflow files)
docker compose exec -T php php bin/booking-unpaid-reminder-worker.php --dry-run

# Rebuild generated Nette caches, including cached translations
docker compose exec -T php sh -c 'rm -rf var/temp/cache var/temp/containers'
docker compose restart php

# Stop the development stack while preserving the database volume
docker compose down
```

**Warning:** `docker compose down -v` deletes the local database volume. Do not run it unless that is intentional.

## Project layout

```text
app/                  Application code, templates and e-mail components
bin/                  CLI maintenance tools and workers
config/               Framework and application configuration
lang/                 Slovak and English translations
migrations/           Database schema migrations
tests/                Automated tests
www/                  Public entry point and static assets
compose.yaml          Local Docker Compose configuration
.env.example          Example development settings
.github/workflows/    Continuous integration
```

Translations are stored in `lang/messages.sk.neon` and `lang/messages.en.neon`. After editing translations, clear the generated Nette cache if changes are not immediately reflected.

Database migrations update the schema. They do not populate the application with business-specific content. Administrative settings and content are stored separately.

## Quality checks

The project uses Nette Tester and PHPStan. The Composer command `composer check` runs both. GitHub Actions performs automated checks defined in `.github/workflows/ci.yml`.

## License

See the repository's license information.
