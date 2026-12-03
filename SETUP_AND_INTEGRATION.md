# SabDone setup, integrations, and launch-readiness

## Launch-readiness verdict

**This repository is not 100% production-ready and must not accept real customer payments or be marketed as a live travel-booking service yet.** The current application is a Laravel 12 foundation with working sample discovery, authentication, role-gated dashboards, selected hotel/temple operations, and QR validation workflows. It is not a completed commercial platform.

The current checkout/payment boundary is especially important:

- Razorpay has server-created orders, an in-page Checkout.js modal, server-side payment signature and captured-payment verification, signed/idempotent webhook handling, full and partial refund initiation, wallet debit, cashback, and booking/QR confirmation. These flows are covered by mocked automated tests, not a merchant sandbox run. Razorpay must not receive live traffic until sandbox, late-event, timeout, refund, and reconciliation behavior has been validated.
- Cashfree v2023-08-01 now has in-app SDK checkout, server order/payment verification, timestamped HMAC webhook verification, refund initiation, and refund reconciliation. PhonePe Standard Checkout v2 uses OAuth order creation, iframe launch, server-side status verification, and `Authorization: SHA256 <sha256(username:password)>` webhook authentication. These payment providers have mocked tests only; validate their production merchant contracts and sandbox paths before live use.
- Gateway selection does not route or settle funds. Bank settlement destination, settlement timing, KYC, UPI/card methods, and merchant processing are configured and approved in each provider's merchant account.
- Hotel discovery and dated reservation holds are in-house: approved properties use `hotels` and `hotel_rooms`; overlapping confirmed stays and unexpired pending holds count against `total_rooms`. A room is held for 20 minutes while payment is pending. Wallet and payment-provider confirmation reserve that inventory atomically; a lost-capacity capture is marked `refund_required` rather than confirming the booking or issuing a QR pass. Seasonal pricing and live external inventory synchronization are not implemented.
- Customer flight, rail, and bus workflows invoke the configured supplier clients for search, repricing/availability, bus seat holds, payment-triggered fulfillment, PNR/ticket handling, PDF download, cancellation, and supplier refund amounts. Missing credentials keep paid bookings in `pnr_pending` with `waiting_for_credentials`; ambiguous supplier responses are marked `reconciliation_required` rather than blindly retried. Customer cancellation calls the supplier first for confirmed tickets and then routes the returned refund amount to SabDone Wallet or the original payment provider. Cashfree, Razorpay, and PhonePe refund adapters track partial refunds and webhook reconciliation; successful external refunds are recorded in the ledger without falsely crediting wallet balance.
- All provider and supplier traffic in the automated suite uses mocked HTTP responses. The code has not been validated against merchant or supplier sandboxes, and no credentials are included. Some ERP panels are starter workflows rather than complete products; comprehensive support SLAs, accounting reconciliation, live inventory synchronization, automated queue retry operations, and independent operational/security reviews remain incomplete.

Do not launch to the public or run real payment traffic based only on mocked tests. Complete sandbox-to-live transition, Darshan capacity/payment race handling, refund retry/reconciliation operations, supplier booking validation, operational monitoring, legal/compliance review, and merchant settlement onboarding first.

## Runtime and repository layout

- PHP 8.2+ and Composer 2
- Laravel 12 (not Laravel 11; the available Laravel 11 dependency line was blocked by Composer security advisories)
- `sabdone_core/`: Laravel application, configuration, routes, migrations, views, and private storage
- `public_html/`: web document root and cPanel entry point
- Root `composer.json` and `artisan`: convenience wrappers for installing/running the application from the repository root

The supplied architecture PDF was not present in the workspace; this guide documents the implementation currently in the repository.

## Local development and preview

From the repository root:

```sh
cp sabdone_core/.env.example sabdone_core/.env
composer install
php artisan key:generate
php artisan migrate --seed
php artisan test
php artisan serve --host=0.0.0.0 --port=8000
```

Set `APP_URL` to the URL where the app is reachable. The `.env.example` uses SQLite. Ensure `sabdone_core/database/database.sqlite` exists and is writable if SQLite does not create it automatically. For local `localhost` development, keep `SESSION_DOMAIN` empty; for production wildcard subdomains, set it to `.sabdone.com`.

The development server is not itself a public preview link. In VS Code/Codespaces, forward port `8000` in the **Ports** panel and use the generated forwarded HTTPS URL. On another host, use that host's approved preview/deployment feature. No public live preview URL is provisioned by this repository.

Demo identities and their shared development password are defined by `SEED_ADMIN_PASSWORD` in `sabdone_core/.env` and `database/seeders/DatabaseSeeder.php`. Do not use demo credentials in production. Production seeding requires a unique password of at least 16 characters, and the password must be rotated immediately after first access.

## Environment configuration and exact files

Copy `sabdone_core/.env.example` to `sabdone_core/.env`. Put secrets only in that ignored `.env` file or in your deployment platform's secret manager; never in Blade, JavaScript, `public_settings`, source control, or a public web directory. The corresponding configuration mapping is in `sabdone_core/config/services.php`.

### Application, database, sessions, and mail

Set these in `sabdone_core/.env`:

```dotenv
APP_ENV=production
APP_DEBUG=false
APP_URL=https://sabdone.com
APP_KEY=
DB_CONNECTION=mysql
DB_HOST=localhost
DB_PORT=3306
DB_DATABASE=your_database
DB_USERNAME=your_database_user
DB_PASSWORD=your_database_password
SESSION_DOMAIN=.sabdone.com
SESSION_SECURE_COOKIE=true
MAIL_MAILER=smtp
MAIL_HOST=your_smtp_host
MAIL_PORT=587
MAIL_SCHEME=smtp
MAIL_USERNAME=your_smtp_user
MAIL_PASSWORD=your_smtp_password
MAIL_FROM_ADDRESS=notifications@sabdone.com
```

Generate `APP_KEY` with `php artisan key:generate`; do not hand-edit or rotate it casually after users or encrypted data exist. Configure SMTP values for your mail provider. Do not leave `APP_DEBUG=true` on a public server.

### Firebase customer phone OTP

`LoginController` verifies the Firebase ID token server-side using the Firebase Identity Toolkit lookup endpoint. Set the Firebase web app values in `sabdone_core/.env`:

```dotenv
FIREBASE_API_KEY=
FIREBASE_AUTH_DOMAIN=
FIREBASE_PROJECT_ID=
FIREBASE_APP_ID=
FIREBASE_MESSAGING_SENDER_ID=
```

These are read by `sabdone_core/config/services.php` and rendered to the login form in `resources/views/auth/_form.blade.php`. Firebase's web API key is a client identifier, not a server secret; restrict it to the production domains in Google Cloud where supported. In Firebase Console, enable **Authentication → Phone**, add the production and preview domains to authorized domains, configure SMS region policy and quotas, and set up billing if Firebase requires it for your usage. Firebase sends the OTP; this repository does not include a separate SMS-provider adapter or SMS credentials. Staff use email/password login, not customer OTP.

### Payment-provider values

Provider values are read from `sabdone_core/config/services.php`. Use sandbox/test credentials first and never paste keys into source files:

```dotenv
# Cashfree
CASHFREE_APP_ID=
CASHFREE_SECRET_KEY=
CASHFREE_API_VERSION=2023-08-01
CASHFREE_ENV=sandbox
CASHFREE_WEBHOOK_SECRET=
CASHFREE_CUSTOMER_PHONE_COUNTRY_CODE=91

# Razorpay
RAZORPAY_KEY_ID=
RAZORPAY_KEY_SECRET=
RAZORPAY_WEBHOOK_SECRET=
RAZORPAY_API_BASE_URL=https://api.razorpay.com/v1
PAYMENT_CASHBACK_PERCENT=0

# PhonePe Standard Checkout v2
PHONEPE_CLIENT_ID=
PHONEPE_CLIENT_SECRET=
PHONEPE_CLIENT_VERSION=
PHONEPE_ENV=sandbox
PHONEPE_WEBHOOK_USERNAME=
PHONEPE_WEBHOOK_PASSWORD=

# Existing legacy provider placeholders
EASEBUZZ_MERCHANT_KEY=
EASEBUZZ_SALT=
PAYU_MERCHANT_KEY=
PAYU_SALT=
```

For Razorpay, set the provider active in the CMS after configuring credentials. Create the webhook in the Razorpay dashboard at `https://sabdone.com/api/webhooks/razorpay` with the same webhook secret, subscribing to `payment.captured`, `payment.failed`, and `refund.processed`. The backend derives the amount from the booking, requires INR, verifies the Checkout.js signature and fetches the payment from Razorpay before confirming a booking. Webhook event IDs are persisted for duplicate prevention. If a Darshan slot is full when capture arrives, the transaction is marked `refund_required`, the booking is not confirmed, and Admin/Super Admin can initiate a refund from the payment refund endpoint. The app does not automatically retry refunds or reconcile missed provider events; exercise this path in sandbox before live use. `PAYMENT_CASHBACK_PERCENT` defaults to zero. Wallet top-ups are not implemented.

Cashfree Checkout v3 JS opens the server-created payment session in a modal. Configure the dashboard webhook URL `https://sabdone.com/api/webhooks/cashfree`; Cashfree signatures are validated as Base64(HMAC-SHA256(timestamp + exact raw request body, webhook secret)) using `x-webhook-timestamp` and `x-webhook-signature`. Customer phone numbers must be present in the account profile and formatted for the configured country calling code. The backend verifies provider order and payment status before confirming bookings. Refund status webhooks are checked with Cashfree's API before updating the booking and adding an external-refund reconciliation ledger record; that ledger does not increase Wallet balance.

PhonePe Standard Checkout v2 uses `PHONEPE_CLIENT_ID`, `PHONEPE_CLIENT_SECRET`, `PHONEPE_CLIENT_VERSION`, and `PHONEPE_ENV`; the optional merchant ID used by legacy PhonePe integrations is not used by v2. The account page launches PhonePe Checkout.js in iframe mode. The server verifies order status with PhonePe before confirming the booking. The webhook endpoint is `https://sabdone.com/api/webhooks/phonepe`. Set `PHONEPE_WEBHOOK_USERNAME` and `PHONEPE_WEBHOOK_PASSWORD` to the webhook credentials configured in the merchant dashboard; the adapter compares the `Authorization` value with SHA-256(username:password), accepting the provider's `SHA256 <digest>` form or the digest itself. Verify these account-specific settings in sandbox. Refund initiation is available from the Admin/Super Admin payment endpoint; refund status webhook events are reconciled via the PhonePe API.

To settle proceeds to a linked bank account, complete the provider's merchant onboarding and settlement configuration in its dashboard. SabDone cannot select or guarantee a bank destination merely by adding an API key.

### Travel supplier values (customer flows are wired; credentials and contracts require validation)

The following optional values are mapped in `sabdone_core/config/services.php`:

```dotenv
FLIGHT_API_BASE_URL=
FLIGHT_API_KEY=
FLIGHT_API_SECRET=
FLIGHT_AGENCY_CODE=
FLIGHT_ENV=sandbox
RAIL_API_BASE_URL=
RAIL_CLIENT_ID=
RAIL_CLIENT_SECRET=
RAIL_AGENT_ID=
RAIL_WEBHOOK_SECRET=
BUS_API_BASE_URL=
BUS_API_USERNAME=
BUS_API_PASSWORD=
BUS_API_CONSUMER_KEY=
BUS_API_CONSUMER_SECRET=
```

`FlightApiService` implements Amadeus OAuth, search, price confirmation, order creation, and cancellation; `BusApiService` implements the supplied TicketSimply-style paths with Basic Auth; and `IrctcRailService` implements OAuth2, train search, availability/fare lock, booking, PNR, cancellation, and webhook HMAC verification. Customer search, booking, payment, fulfillment, PNR status, private PDF ticket, and cancellation flows are connected. Bus credentials accept `BUS_API_USERNAME`/`BUS_API_PASSWORD`; the earlier `BUS_API_CONSUMER_KEY`/`BUS_API_CONSUMER_SECRET` names remain supported as fallbacks. The rail client sends `RAIL_AGENT_ID` as `X-Agent-ID`. These mappings follow the provider contract details supplied for this implementation, but still require confirmation against the authorized, current supplier documentation and sandbox. The application marks ambiguous supplier calls for reconciliation rather than retrying ticket creation automatically. Missing supplier credentials leave an already-paid booking pending and allow a customer-initiated retry when configured. The old external hotel-aggregator stub has been removed. Local hotel discovery and date-specific room holds use approved `hotels` and `hotel_rooms`; overlapping confirmed reservations and non-expired 20-minute pending holds reduce available `total_rooms`. Pricing remains the room's configured price and does not vary by date.

## `.env.example` variable map

All server-side variables below belong in `sabdone_core/.env` (or the deployment secret manager). `.env.example` is a template, not a place for live keys.

| Variables | Feature / purpose |
|---|---|
| `APP_NAME`, `APP_ENV`, `APP_KEY`, `APP_DEBUG`, `APP_TIMEZONE`, `APP_URL` | Laravel app identity, encryption key, runtime mode, debug display, timezone, canonical URL |
| `APP_LOCALE`, `APP_FALLBACK_LOCALE`, `APP_FAKER_LOCALE` | Localization and generated demo-data locale |
| `APP_MAINTENANCE_DRIVER`, `APP_MAINTENANCE_STORE` | Laravel maintenance mode storage |
| `PHP_CLI_SERVER_WORKERS`, `BCRYPT_ROUNDS` | Local PHP server and password hashing configuration |
| `LOG_CHANNEL`, `LOG_STACK`, `LOG_DEPRECATIONS_CHANNEL`, `LOG_LEVEL` | Application log output and severity |
| `DB_CONNECTION`, `DB_HOST`, `DB_PORT`, `DB_DATABASE`, `DB_USERNAME`, `DB_PASSWORD` | SQLite/MySQL/MariaDB connection; SQLite template uses `DB_CONNECTION=sqlite` |
| `SESSION_DRIVER`, `SESSION_LIFETIME`, `SESSION_ENCRYPT`, `SESSION_PATH`, `SESSION_DOMAIN` | Login sessions; production wildcard SSO uses `.sabdone.com` with HTTPS |
| `BROADCAST_CONNECTION`, `FILESYSTEM_DISK`, `QUEUE_CONNECTION` | Broadcast, file storage, and queued-work drivers; current template uses log/local/sync |
| `CACHE_STORE`, `CACHE_PREFIX` | Application cache backend and namespace |
| `MEMCACHED_HOST` | Memcached cache connection, if selected |
| `REDIS_CLIENT`, `REDIS_HOST`, `REDIS_PASSWORD`, `REDIS_PORT` | Redis cache/queue connection, if selected |
| `MAIL_MAILER`, `MAIL_SCHEME`, `MAIL_HOST`, `MAIL_PORT`, `MAIL_USERNAME`, `MAIL_PASSWORD`, `MAIL_FROM_ADDRESS`, `MAIL_FROM_NAME` | SMTP or other Laravel mail transport. Email notifications still need feature wiring/templates. |
| `AWS_ACCESS_KEY_ID`, `AWS_SECRET_ACCESS_KEY`, `AWS_DEFAULT_REGION`, `AWS_BUCKET`, `AWS_USE_PATH_STYLE_ENDPOINT` | Optional S3-compatible filesystem settings |
| `VITE_APP_NAME` | Frontend build-time app label |
| `FIREBASE_API_KEY`, `FIREBASE_AUTH_DOMAIN`, `FIREBASE_PROJECT_ID`, `FIREBASE_APP_ID`, `FIREBASE_MESSAGING_SENDER_ID` | Firebase web phone authentication; Firebase OTP is wired. SMS delivery is provided by Firebase, not MSG91/Twilio fallback. |
| `SEED_ADMIN_PASSWORD` | Initial super-admin/demo password used by the database seeder; set a unique production value and rotate after first login |
| `CASHFREE_APP_ID`, `CASHFREE_SECRET_KEY`, `CASHFREE_API_VERSION`, `CASHFREE_ENV`, `CASHFREE_WEBHOOK_SECRET`, `CASHFREE_CUSTOMER_PHONE_COUNTRY_CODE` | Cashfree modal checkout, order verification, signed webhook, refunds, and reconciliation; requires sandbox/merchant testing |
| `RAZORPAY_KEY_ID`, `RAZORPAY_KEY_SECRET`, `RAZORPAY_WEBHOOK_SECRET`, `RAZORPAY_API_BASE_URL` | Razorpay order/Checkout.js, payment verification, webhook, and refund adapter; needs real sandbox verification before launch |
| `PAYMENT_CASHBACK_PERCENT` | Optional cashback percentage on captured Razorpay bookings; defaults to `0` |
| `PHONEPE_CLIENT_ID`, `PHONEPE_CLIENT_SECRET`, `PHONEPE_CLIENT_VERSION`, `PHONEPE_ENV`, `PHONEPE_WEBHOOK_USERNAME`, `PHONEPE_WEBHOOK_PASSWORD` | PhonePe Standard Checkout v2 iframe, order-status verification, SHA256 Authorization webhook authentication, and refund adapter; requires sandbox testing |
| `EASEBUZZ_MERCHANT_KEY`, `EASEBUZZ_SALT`, `PAYU_MERCHANT_KEY`, `PAYU_SALT` | Legacy gateway configuration checks only; no checkout implementation |
| `FLIGHT_API_BASE_URL`, `FLIGHT_API_KEY`, `FLIGHT_API_SECRET`, `FLIGHT_AGENCY_CODE`, `FLIGHT_ENV` | Amadeus OAuth/search/repricing/order/cancellation settings and customer flight booking flow |
| `RAIL_API_BASE_URL`, `RAIL_CLIENT_ID`, `RAIL_CLIENT_SECRET`, `RAIL_AGENT_ID`, `RAIL_WEBHOOK_SECRET` | OAuth2 rail search/fare lock/booking/PNR/cancellation; `RAIL_AGENT_ID` is sent as `X-Agent-ID` |
| `BUS_API_BASE_URL`, `BUS_API_USERNAME`, `BUS_API_PASSWORD` | TicketSimply-style bus search/schedule/seat-hold/confirmation/cancellation using Basic Auth |
| `BUS_API_CONSUMER_KEY`, `BUS_API_CONSUMER_SECRET` | Backward-compatible fallback aliases for the bus Basic Auth username/password |
| `SMS_DEFAULT_PROVIDER`, `MSG91_AUTH_KEY`, `MSG91_TEMPLATE_ID`, `MSG91_SENDER_ID`, `TWILIO_ACCOUNT_SID`, `TWILIO_AUTH_TOKEN`, `TWILIO_FROM_NUMBER` | Reserved SMS provider settings; no MSG91/Twilio adapter or OTP fallback is wired |
| `WHATSAPP_ACCESS_TOKEN`, `WHATSAPP_PHONE_NUMBER_ID`, `WHATSAPP_BUSINESS_ACCOUNT_ID`, `WHATSAPP_API_VERSION`, `WHATSAPP_WEBHOOK_VERIFY_TOKEN` | Reserved WhatsApp Cloud API settings; ticket and QR delivery is not wired |
| `OPENWEATHER_API_KEY` | Reserved weather API key; live weather fetch/display is not wired |
| `GOOGLE_MAPS_API_KEY` | Reserved Maps/Places key; browser location/Places and geo-radius discovery are not wired |

Adding a key only configures its value; it does not install or activate an integration unless the feature is explicitly described as wired above.

## cPanel deployment

1. Select PHP 8.2+ and enable the required extensions: `ctype`, `curl`, `dom`, `fileinfo`, `filter`, `hash`, `mbstring`, `openssl`, `PDO`, `pdo_mysql`, `session`, `tokenizer`, and `xml`.
2. Create a MySQL/MariaDB database and database user in cPanel and grant that user access.
3. Upload the repository with `sabdone_core/` and `public_html/` as sibling directories. Set the domain document root to `public_html/`. Keep `.env`, `vendor/`, storage, and the rest of the Laravel application outside the document root.
4. Install production dependencies from the repository root:

   ```sh
   composer install --no-dev --optimize-autoloader
   ```

   The root Composer configuration places vendor files in `sabdone_core/vendor/`. Alternatively use `composer install --no-dev --optimize-autoloader --working-dir=sabdone_core`.
5. Copy `sabdone_core/.env.example` to `sabdone_core/.env`, fill in application/database settings, set `APP_DEBUG=false`, set the production `APP_URL`, and set `SESSION_DOMAIN=.sabdone.com` only when all SSO subdomains use HTTPS and this same application.
6. Generate the application key and run migrations:

   ```sh
   php artisan key:generate
   php artisan migrate --seed
   ```

   Set a unique `SEED_ADMIN_PASSWORD` before production seeding. Review the seeder before using it on a database with existing data. The seed includes sample destination/hotel/slot records; it does not create live inventory or payment capability.
7. Ensure `sabdone_core/storage/` and `sabdone_core/bootstrap/cache/` are writable by the PHP process without making the whole repository world-writable. Confirm HTTPS, the cPanel rewrite rules, `https://sabdone.com/up`, and the public PWA assets load.
8. Configure Firebase authorized domains and only the approved supplier/payment integrations that have been implemented and tested. Clear cached config after changing server environment values with `php artisan config:clear` (or rebuild the production config cache after review).
9. In cPanel **Cron Jobs**, add the Laravel scheduler once per minute after the application has scheduled recurring tasks:

   ```cron
   * * * * * /usr/local/bin/php /home/CPANEL_USER/path-to-repository/artisan schedule:run >> /dev/null 2>&1
   ```

   Replace the PHP binary and absolute repository path with the values shown by your hosting provider.    The current repository does not define recurring queue/alert jobs, and the sample `QUEUE_CONNECTION=sync` processes travel fulfillment inline after payment commit. If production uses an asynchronous queue, configure a persistent backend, failed-job storage, a supervised/restarted worker, and operational handling for `reconciliation_required` bookings before accepting bookings.

## Pre-launch checklist

- [ ] Replace sample data and demo accounts; create named staff accounts and apply least privilege.
- [ ] Complete production security, privacy, accessibility, legal, tax, consumer-protection, and operational review.
- [ ] Sandbox-test Razorpay, Cashfree, and PhonePe, including success, cancellation, failure, duplicate webhook, timeout, refund, and reconciliation cases.
- [ ] Confirm provider merchant settlement bank and UPI/card capabilities through the provider dashboard and approved account.
- [ ] Validate the wired flight, rail, and bus customer booking flows against authorized supplier sandboxes, including inventory, fare, cancellation, ticket delivery, timeouts, and refund policies.
- [ ] Complete unfinished ERP workflows, alert delivery, support escalation/SLA, monitoring, backups, and incident response.
- [ ] Run `php artisan test`, `php artisan route:list`, and a production-like deployment rehearsal with non-production credentials.
- [ ] Verify no secrets, debug traces, private KYC files, customer data, or session/account responses are publicly served or cached.

Until payment and supplier workflows are sandbox-tested and independently validated, treat the app as a development/staging foundation only. Automated tests prove local behavior against faked HTTP responses; they are not evidence of live merchant/supplier compatibility or production readiness.

## Security behavior currently enforced

- Laravel's web middleware provides CSRF verification; login, Firebase verification, customer booking, Arzi, scanner, and ERP mutation routes have request throttles.
- Blade escapes rendered user/CMS text by default, and structured metadata is serialized with Blade's JSON encoder rather than output as raw HTML.
- Global response headers include `nosniff`, same-origin framing, a restrictive referrer policy, and camera/geolocation permissions limited to the same origin. HSTS is sent only for HTTPS requests to the production SabDone domain and its subdomains.
- `public_html/.htaccess` disables directory listings, restricts accepted hosts, forces HTTPS, and denies dotfiles and common root project files. Keep `sabdone_core/` outside the document root as required by the deployment layout.
- A restrictive Content Security Policy is not currently enabled because the UI uses inline JavaScript and third-party CDN scripts. Add nonce-based CSP and vendor allowlists before enforcing CSP; do not apply a blanket policy that silently breaks Firebase, Alpine, scanner, or future provider SDK flows.
