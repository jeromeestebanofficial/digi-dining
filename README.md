# DigiDining

DigiDining is a multi-tenant restaurant operations platform. It connects branch staff, kitchen teams, and customers through a shared ordering and inventory system. The web application also runs in a Capacitor Android shell.

## Features

- Point of sale for dine-in and takeaway orders, with payment recording, cancellation, voids, and refunds.
- Kitchen display and branch order management, with real-time updates through Laravel Reverb.
- Customer ordering from a branch storefront and its QR table sessions.
- Menu categories, items, modifier groups, pricing, taxes, and discounts.
- Inventory items, stock movements, recipes, purchase orders, and branch-level reports.
- Branch-scoped staff permissions, activity auditing, and platform administration.
- Local storage and an outbox for supported offline operations, with synchronization when connectivity resumes.
- Optional Stripe subscription billing and Google sign-in.

## Architecture and stack

The SvelteKit client calls a versioned Laravel JSON API. Laravel Sanctum handles API authentication. Tenant, branch, and permission middleware enforce access to operational data. The backend persists that data in MySQL, publishes real-time events through Reverb, and runs asynchronous work through Laravel queues. The Docker Compose stack provides Redis for deployments that select Redis-backed queues, caching, or sessions.

The frontend uses Svelte 5, TypeScript, Vite, and Tailwind CSS. Dexie manages IndexedDB storage for offline workflows. The static SvelteKit build is deployed as a browser application or bundled with Capacitor for Android. The backend uses PHP 8.3 and Laravel 12. Pest, Vitest, and Playwright cover backend, frontend, and browser behavior.

## Repository structure

| Path | Purpose |
| --- | --- |
| `apps/backend/app` | Laravel controllers, models, services, events, and jobs |
| `apps/backend/routes` | API routes, broadcast authorization, and scheduled jobs |
| `apps/backend/database` | Migrations, factories, and seeders |
| `apps/backend/tests` | Pest feature and unit tests |
| `apps/frontend/src/routes` | Application, storefront, authentication, and administration pages |
| `apps/frontend/src/lib` | Components, API clients, offline synchronization, and shared utilities |
| `apps/frontend/e2e` | Mocked browser tests and Laravel integration tests |
| `apps/frontend/android` | Capacitor Android project |
| `.github/workflows` | Android release build and signing workflow |

## Prerequisites

- Git, Node.js 22 or later, and pnpm 11. Use the workspace package manager version in `package.json`.
- PHP 8.3 or later and Composer 2 for a host-based backend. Enable PDO SQLite or PDO MySQL, along with the PHP extensions required by Composer.
- Docker with Compose for the MySQL, Redis, PHP-FPM, and Nginx development stack.
- JDK and Android SDK tooling only for native Android builds. See the Android release workflow for the configured versions.

## Local setup

Install workspace dependencies from the repository root.

~~~sh
pnpm install --frozen-lockfile
~~~

### Backend with SQLite

From `apps/backend`, install PHP dependencies and create a local SQLite database.

~~~sh
composer install
touch database/database.sqlite
~~~

Use `apps/backend/.env.example` as a variable index when creating the local `.env`. Configure `APP_ENV`, `APP_DEBUG`, and `APP_URL` for local development. Configure `FRONTEND_URL` and `SANCTUM_STATEFUL_DOMAINS` for the Vite origin. Select SQLite with `DB_CONNECTION` and use the local SQLite file created above. For a single-process setup, use file-backed sessions and cache, synchronous queues, and the Laravel log mailer. Disable `REGISTRATION_WHITELIST_ENABLED` when testing open registration. Leave optional variables unset to use Laravel defaults.

~~~sh
php artisan key:generate
php artisan migrate --seed
php artisan storage:link
php artisan serve --host=localhost --port=8000
~~~

Register a local tenant to use the restaurant workspace. When mail uses the log driver, verification messages are written to the Laravel log. The default seeder provisions a platform administrator when its email and password are configured. To populate a local database with sample restaurant activity, set `DEMO_SEED_PASSWORD` and run `php artisan db:seed --class=DemoDataSeeder`.

### Backend with Docker Compose

Use `apps/backend/.env.docker.example` as the variable index. Configure `DB_CONNECTION` for MySQL. Use the MySQL service hostname and internal port for `DB_HOST` and `DB_PORT`. Match the database and account configured in `docker-compose.yml`. Supply distinct values for `DB_PASSWORD` and `MYSQL_ROOT_PASSWORD`. Set `REDIS_HOST` to the Redis service hostname when using Redis-backed drivers. Supply the application and frontend URLs described above.

From `apps/backend`:

~~~sh
docker compose up -d --build
docker compose exec app php artisan key:generate
docker compose exec app php artisan migrate --seed
docker compose exec app php artisan storage:link
~~~

Nginx serves the API on `http://localhost:8000`. MySQL is available to local clients on port 3307. To enable real-time updates, configure the Reverb application variables on the server and expose its public connection settings to the frontend. Within Compose, the application connects to the `reverb` service. The browser connects to the host port exposed by Compose.

### Frontend

Use `apps/frontend/.env.example` as a variable index when creating the local `.env`. Point `VITE_API_BASE_URL` to the Laravel API under `/api`, set `VITE_APP_URL` to the Vite origin, and configure `VITE_APP_ENV` for local development.

From the repository root, start Vite and open `http://localhost:5173`.

~~~sh
pnpm --filter frontend dev
~~~

Enable tenant subdomains locally by configuring `VITE_ROOT_DOMAIN` and `TENANT_ROOT_DOMAIN` together and allowing the development origins in the API. Use consistent hostnames across the frontend, API, and Sanctum configuration.

## Environment variables

The templates in `apps/backend` and `apps/frontend` list supported settings. Provide server configuration at runtime. Vite embeds `VITE_*` variables in the frontend build, so use them only for public settings.

| Backend variable | Purpose |
| --- | --- |
| `APP_NAME`, `APP_ENV`, `APP_DEBUG`, `APP_URL`, `APP_KEY` | Application identity, runtime mode, public URL, and Laravel encryption |
| `APP_LOCALE`, `APP_FALLBACK_LOCALE`, `APP_FAKER_LOCALE`, `APP_MAINTENANCE_DRIVER`, `APP_MAINTENANCE_STORE`, `BCRYPT_ROUNDS`, `PHP_CLI_SERVER_WORKERS` | Localization, maintenance state, password-hashing cost, and local HTTP workers |
| `FRONTEND_URL`, `FRONTEND_PREVIEW_URL`, `CORS_EXTRA_ORIGINS`, `SANCTUM_STATEFUL_DOMAINS`, `TENANT_ROOT_DOMAIN`, `TENANT_CUSTOMER_ORDER_SCHEME` | Frontend origins, browser authentication, and tenant hostname routing |
| `TRUSTED_PROXIES`, `FORCE_HTTPS_URLS` | Reverse-proxy and HTTPS URL handling |
| `DB_CONNECTION`, `DB_URL`, `DB_HOST`, `DB_PORT`, `DB_DATABASE`, `DB_USERNAME`, `DB_PASSWORD` | Database driver and connection |
| `MYSQL_ROOT_PASSWORD` | MySQL initialization in Compose |
| `SESSION_DRIVER`, `SESSION_LIFETIME`, `SESSION_ENCRYPT`, `SESSION_PATH`, `SESSION_DOMAIN`, `SESSION_SECURE_COOKIE` | Session storage and browser cookie behavior |
| `QUEUE_CONNECTION`, `CACHE_STORE`, `CACHE_PREFIX`, `MEMCACHED_HOST`, `REDIS_CLIENT`, `REDIS_HOST`, `REDIS_PORT`, `REDIS_PASSWORD` | Background processing, cache, and Redis connections |
| `LOG_CHANNEL`, `LOG_STACK`, `LOG_DEPRECATIONS_CHANNEL`, `LOG_LEVEL` | Logging channels and severity |
| `BROADCAST_CONNECTION`, `REVERB_APP_ID`, `REVERB_APP_KEY`, `REVERB_APP_SECRET`, `REVERB_HOST`, `REVERB_PORT`, `REVERB_SCHEME` | Event broadcaster and Reverb application connection |
| `FILESYSTEM_DISK`, `MENU_UPLOAD_DISK`, `AWS_ACCESS_KEY_ID`, `AWS_SECRET_ACCESS_KEY`, `AWS_DEFAULT_REGION`, `AWS_BUCKET`, `AWS_USE_PATH_STYLE_ENDPOINT` | Storage for uploads and optional S3 access |
| `MAIL_MAILER`, `MAIL_SCHEME`, `MAIL_HOST`, `MAIL_PORT`, `MAIL_USERNAME`, `MAIL_PASSWORD`, `MAIL_TIMEOUT`, `MAIL_FROM_ADDRESS`, `MAIL_FROM_NAME`, `CONTACT_MAIL_TO` | Mail transport, sender, and contact submissions |
| `STRIPE_SECRET`, `STRIPE_WEBHOOK_SECRET`, `VITE_STRIPE_KEY`, `BILLING_GRACE_PERIOD_DAYS`, `SUBSCRIPTION_BILLING_ENABLED`, `SUBSCRIPTION_DEFAULT_PLAN_SLUG` | Subscription payments, webhook verification, and plan settings |
| `ENABLE_FEEDBACK_SYSTEM`, `REGISTRATION_WHITELIST_ENABLED`, `REGISTRATION_INVITE_TTL_DAYS`, `POS_DEFAULT_TAX_RATE` | Optional features, registration policy, and point-of-sale defaults |
| `GOOGLE_CLIENT_ID`, `GOOGLE_CLIENT_SECRET`, `GOOGLE_REDIRECT_URI`, `RECAPTCHA_SECRET_KEY` | Google sign-in and server-side reCAPTCHA validation |
| `PLATFORM_ADMIN_NAME`, `PLATFORM_ADMIN_EMAIL`, `PLATFORM_ADMIN_PASSWORD` | Platform administrator provisioning |
| `DEMO_SEED_PASSWORD`, `E2E_OWNER_EMAIL`, `E2E_OWNER_PASSWORD` | Local demonstration and integration-test account provisioning |

| Frontend variable | Purpose |
| --- | --- |
| `VITE_APP_NAME`, `VITE_APP_VERSION`, `VITE_APP_ENV`, `VITE_APP_URL` | Application metadata, environment, and browser origin |
| `VITE_API_BASE_URL`, `VITE_ROOT_DOMAIN`, `VITE_MARKETING_URL`, `VITE_TENANT_DEV_SCHEME`, `VITE_TENANT_DEV_PORT` | API endpoint, site URLs, and development tenant routing |
| `VITE_REVERB_APP_KEY`, `VITE_REVERB_HOST`, `VITE_REVERB_PORT`, `VITE_REVERB_SCHEME` | Public Reverb client connection |
| `VITE_FEATURE_INVENTORY`, `VITE_FEATURE_REPORTS`, `VITE_ENABLE_FEEDBACK_SYSTEM`, `VITE_SUBSCRIPTION_BILLING_ENABLED` | Client feature flags |
| `VITE_STRIPE_KEY`, `VITE_RECAPTCHA_SITE_KEY` | Public Stripe and reCAPTCHA integration settings |

## Scripts

Run frontend scripts from the root with `pnpm --filter frontend run <script>`. Run Composer scripts from `apps/backend`.

| Workspace | Scripts | Purpose |
| --- | --- | --- |
| Frontend | `dev`, `build`, `preview` | Serve development assets, build the static app, and preview the build |
| Frontend | `lint`, `check`, `format` | Check formatting and ESLint, run Svelte and TypeScript diagnostics, or apply formatting |
| Frontend | `test:unit`, `test:e2e`, `test:e2e:integration`, `test` | Run Vitest, mocked Playwright, full-stack Playwright, or the default frontend suite |
| Frontend | `cap:sync`, `cap:open`, `cap:android` | Build and sync Android assets, or open the native project |
| Backend | `composer setup`, `composer dev` | Run the project bootstrap or launch the API, queue listener, and backend asset server |
| Backend | `composer test`, `composer test:junit` | Run Pest, optionally with a JUnit report |

## Testing

~~~sh
pnpm --filter frontend run test:unit --run
pnpm --filter frontend exec playwright install chromium
pnpm --filter frontend run test:e2e
~~~

The default Playwright suite mocks API calls. The integration suite starts or connects to a Laravel API and Vite server. Migrate a dedicated test database, seed it with `php artisan db:seed --class=E2EFixtureSeeder`, and match the fixture credentials in the Playwright environment before running `pnpm --filter frontend run test:e2e:integration`.

From `apps/backend`, run `composer test`. The Pest configuration uses an in-memory SQLite database.

## Screenshots

_Screenshots placeholder. Product screenshots will be added from a fictional demo tenant._

## Deployment

- Build the frontend with `pnpm --filter frontend build` and serve `apps/frontend/build` as static assets. Configure a fallback to `index.html` for client-side routes.
- Deploy Laravel behind a web server with its document root set to `apps/backend/public`. Configure `APP_KEY`, database, queue, mail, and storage for the target environment. Apply database migrations as a controlled release step.
- Serve the app and API over HTTPS. Align the API CORS settings, Sanctum domains, and session cookie configuration with the deployed origins. Configure wildcard DNS and TLS when using tenant subdomains.
- Run a supervised queue worker and invoke `php artisan schedule:run` every minute. Scheduled jobs include inventory snapshots, reporting summaries, and billing-related jobs.
- Run Reverb separately when real-time features are enabled and forward WebSocket upgrades through the proxy. For Stripe billing, configure the webhook endpoint and `STRIPE_WEBHOOK_SECRET` through the deployment environment.
- Android releases use the repository's GitHub Actions workflow to build and sign the APK from the Capacitor project.

## Roadmap

Track proposed work in issues. Areas for future work include broader integration coverage for branch workflows, offline synchronization recovery, and production monitoring.

## Contributing

Describe the workflow and impact in the pull request. Keep tenant and branch scoping explicit in backend changes, and update the relevant checks and documentation when behavior changes. Run the checks for the affected workspace and include the results in the pull request.
