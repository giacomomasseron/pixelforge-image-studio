# PromptEdit take-home: image generation on Pixelforge

A Laravel 13 + Vue 3 + Inertia 3 app where signed-in users generate images through the
[Pixelforge API](https://pixelforge.promptedit.dev/docs), see what each image will cost before
submitting, and are charged the actual cost plus a 25% markup once it finishes.

It is a solution to PromptEdit's Senior Product Engineer take-home. Everything in the brief is
implemented, including both stretch goals (balances with "Buy credits", and the admin report).

## Running it locally

Requirements: PHP 8.3+, Composer, Node 22+. SQLite is used by default.

```bash
composer setup            # install, .env, key, migrate, npm install, build
php artisan db:seed       # optional: test@example.com / "password", with $5 of credits
```

Then set these in `.env`:

```dotenv
PIXELFORGE_API_KEY=pf_...           # from the Pixelforge dashboard
PIXELFORGE_WEBHOOK_SECRET=whsec_... # the signing secret of that same key
ADMIN_EMAILS=you@example.com        # who can open /admin/report (once the email is verified)
```

```bash
composer dev
```

`composer dev` runs the web server, Vite, the **queue worker** and the **scheduler**. The last two
matter: generations are sent to Pixelforge by a queued job, and the scheduler polls Pixelforge for
generations whose webhook never arrived.

For webhooks to reach your machine, expose the app with a tunnel (Expose, ngrok, Cloudflare
Tunnel) and set the key's webhook URL in the Pixelforge dashboard to:

```
https://<your-tunnel>/webhooks/pixelforge
```

Without a tunnel the app still works: polling picks up the results, about 45 seconds later.

## Checks

```bash
composer test                 # Pint, PHPStan, architecture check, then the test suite
composer test:trace           # the test suite with filo's call tracer on
composer architecture:check   # only the layer rules
npm run check                 # frontend lint and formatting
npm run types:check           # vue-tsc
```

## How a generation flows

```
Browser                      App                                   Pixelforge
  │  type a prompt ────────▶ POST /generations/estimate
  │  ◀── price range ─────── (from GET /v1/pricing, cached)
  │
  │  submit ───────────────▶ POST /generations
  │                          · quote the price
  │                          · check the user can afford the MAXIMUM
  │                          · save as "queued" (that maximum is now held)
  │  ◀── redirect ────────── · queue SubmitGenerationJob (when a slot is free)
  │
  │                          SubmitGenerationJob ──────────────▶ POST /v1/generations
  │                          (Idempotency-Key = our id)          (may answer 429 / 503)
  │
  │                          POST /webhooks/pixelforge ◀──────── generation.processing
  │  poll every 2.5 s ─────▶ · verify signature                  generation.succeeded
  │  ◀── live status ─────── · record the event once             generation.failed
  │                          · move the generation forward
  │                          · on success: cost from tokens, charge once
  │
  │                          every 30 s: generations:reconcile ─▶ GET /v1/generations/{id}
  │                          (for generations we stopped hearing about)
```

## Decisions

The brief leaves several things open. These are the choices made, and why.

### Money

- **Integer nanodollars everywhere.** Pixelforge bills to nine decimal places
  (`"0.046125000"`), so one nanodollar (10⁻⁹ USD) is the smallest amount that exists. Every amount
  is a `bigint` of nanodollars in the database and an `int` in PHP. There are no floats and no
  rounding to cents anywhere, so nothing drifts. `App\Entities\Money` parses and prints the
  decimal strings.
- **Users are charged fractions of a cent, exactly.** The price is `cost × 1.25`, not rounded to
  cents. With today's rates that product is always a whole number of nanodollars. If a future
  rate ever left a remainder, it is rounded **up** to the next nanodollar (never below cost plus
  markup). The UI shows actual charges in full (`$0.3818875`) and estimates rounded to four
  decimals (`~$0.4126`).
- **Cost is computed from the generation's own `rates`,** the ones Pixelforge fixed when the
  generation was created, not from the current price list. So a price change mid-flight can't
  produce a wrong charge. `GET /v1/pricing` is only used to _quote_.
- **The markup is stored on each generation** when it is quoted, so changing `CREDITS_MARKUP_BPS`
  later never changes what a running generation will cost.
- **A ledger, not a balance column.** `credit_ledger_entries` is append-only; a balance is the sum
  of a user's entries. A unique index on `(generation_id, type)` makes a second charge for the
  same generation impossible at the database level.

### The estimate

Text tokens (±15%) and reasoning tokens (a range per quality) are only known at the end, so the
quote is a range:

- **Estimated** = expected text tokens and the middle of the reasoning range. This is the
  headline figure and what the history shows as "Estimated".
- **Maximum** = +15% text tokens and the top of the reasoning range. This is what the user must be
  able to afford, and what is **held** while the generation runs.

The estimate is computed on the server (the form asks for it as you type), so the price shown and
the amount held always come from the same code. Characters are counted as Unicode characters,
like Pixelforge does.

### Balances

- Available credits = ledger balance − holds. A hold is simply the `max_price_nanos` of each
  generation that is still queued or processing, so it releases itself the moment a generation
  succeeds (replaced by the actual charge) or fails (nothing charged).
- Submitting takes a row lock on the user, so two simultaneous requests can't both spend the same
  credits.
- New accounts get $2 of welcome credits (`CREDITS_WELCOME_BONUS_DOLLARS`) so a reviewer can
  generate straight away. "Buy credits" adds a $5 / $10 / $25 pack; no payment is taken.

### Webhooks

- The signature is verified against the raw body, in constant time, and timestamps older than
  five minutes are rejected. With no secret configured, everything is rejected.
- **An event is recorded at most once**: `webhook_events.event_id` is unique and the insert is an
  `INSERT … ON CONFLICT DO NOTHING`, so two simultaneous deliveries of the same event can't both
  proceed. A duplicate is answered with 204.
- **Out-of-order events are harmless** because we go by the status inside the generation object,
  and a generation only moves forward: `queued → processing → succeeded | failed`. A late
  `processing` after `succeeded` is not a step forward, so it changes nothing.
- **A webhook can beat the create call.** Our own id is sent to Pixelforge as
  `metadata.generation_id`, so the event is matched even before we know Pixelforge's id.
- Recording the event, moving the generation and charging the user happen in **one transaction**.
  If any part fails we answer 500, nothing is recorded, and Pixelforge retries.
- The work is done inline rather than in a queued job: it is one short transaction (well under
  Pixelforge's 10 second limit), and answering only after it committed means Pixelforge's own
  retries cover our failures.

### Limits, overloads and failures

- **Submission is a queued job**, so the user never waits on Pixelforge and a refusal can be
  retried later.
- **Idempotency-Key = our generation id.** If a request times out after Pixelforge accepted it,
  the retry returns the same generation instead of creating (and billing) a second one.
- **Concurrency (3 at once, account-wide):** we count our own running generations and keep the
  rest in our own line rather than calling Pixelforge just to be refused, since every refused
  request still counts against the 60/minute limit. Nothing polls while waiting: the moment a
  generation finishes or is refused, the **longest-waiting** one is handed to the queue
  (`StartWaitingGenerationsUseCase`), so a newcomer can't jump ahead. The submit job is unique per
  generation, and the 30-second reconcile also moves the line in case a moment was missed. A
  `concurrency_limit_exceeded` from Pixelforge (another key of the same account) is a short wait,
  not a failure.
- **503 overloaded and 429 rate limit:** retried after at least `Retry-After`, backing off
  further each time (2, 4, 8, 16 s), and given up after 5 attempts. Both say that nothing was
  created, so giving up is safe.
- **A request with no answer** (a timeout, a dropped connection, an unreadable response) is
  different: Pixelforge may have accepted it. Such a generation is marked
  (`submission_uncertain_at`) and from then on is **never failed on our own guess**. It stays
  queued with its credits held while we keep sending the same request, first from the job and
  then from the 30-second reconcile, until Pixelforge returns the generation or a final
  rejection. Idempotency keys never expire, so this can neither create nor bill a second one.
  Without this, the user would be told "You were not charged", retry, and later pay for both.
- **Final refusals** (content policy, daily quota, bad request) fail at once with a message the
  user can act on.
- A generation that never gets a slot fails after 15 minutes, for free.
- **One bad generation can't stop the polling.** If a poll fails for a single generation
  (Pixelforge doesn't know it, or returns something unreadable), the error is reported and that
  generation goes to the back of the line.
- **Pricing is validated before it is cached**, so an unreadable response can't replace the
  last pricing we could read.
- **Failed generations always cost nothing**, whether Pixelforge failed them or never accepted
  them. The UI says "You were not charged" and offers "Try again".
- **Polling is the safety net.** Every 30 seconds, generations we haven't heard about for 45
  seconds are fetched from `GET /v1/generations/{id}` and go through exactly the same code as a
  webhook.
- **Pixelforge has the last word.** This is the last line of defence: should a generation we
  closed ourselves turn out to exist at Pixelforge after all, its webhook reopens it and it is
  settled normally, so our records never disagree with what Pixelforge bills.

### Admin report

`/admin/report` (for the **verified** emails in `ADMIN_EMAILS`) shows credit spend, provider cost
and profit per day and per user. Verification matters here: anyone can register with any address,
so an unverified one proves nothing. Days are **UTC days by completion time**, because that is how Pixelforge
bills. Each day's provider cost is shown next to what `GET /v1/usage` reports for that day, with a
check mark or a warning, so a mismatch is visible instead of having to be looked for.

### Smaller choices

- Images are not stored. The history shows "no longer available" once Pixelforge's URL expires
  (the brief allows this).
- Live status is plain polling (Inertia `usePoll`), only while something is running. No websocket
  server to deploy.
- Email verification is not required to generate, so reviewers can sign up and go. It is
  required for the admin report.
- **Deleting an account keeps its generations and ledger entries**, with the user set to null.
  They are the operator's financial records: the report lists them under "Deleted user" and the
  days still match Pixelforge.
- The auth and settings screens are the Laravel Vue starter kit's, unchanged apart from being
  marked as controllers.

## Architecture

The code follows [Clean Architecture](https://dev.to/giacomomasseron/clean-architecture-in-a-laravel-project-3oh3)
using [`giacomomasseron/php-clean-architecture`](https://github.com/giacomomasseron/php-clean-architecture),
which checks the dependency rules with deptrac.

```
Controller ──▶ UseCase ──▶ Repository ──▶ Entity
                  │             │
                  ▼             ▼
               Service       Service
```

| Layer      | Where                  | What lives there                                                                                                                                              |
| ---------- | ---------------------- | ------------------------------------------------------------------------------------------------------------------------------------------------------------- |
| Entity     | `app/Entities`         | The business rules, in plain PHP: `Money`, `TokenRates`, `PricingTable`, `CostEstimate`, `GenerationStatus`, `ProviderGeneration`. No framework, no database. |
| Repository | `app/Repositories`     | Persistence (through the Eloquent models) and the only code that talks to entities.                                                                           |
| UseCase    | `app/UseCases`         | One action each (`CreateGenerationUseCase`, `HandlePixelforgeWebhookUseCase`, …). They orchestrate repositories and services.                                 |
| Controller | `app/Http/Controllers` | HTTP in, use case, HTTP out.                                                                                                                                  |
| Service    | `app/Services`         | `PixelforgeService`: a thin wrapper around the Pixelforge HTTP API.                                                                                           |

Two consequences of the rules worth knowing when reading the code:

- A use case may not depend on an entity, so use cases and controllers pass **scalars and
  arrays** (integer nanodollars, documented array shapes). All money maths is in entities, reached
  through repositories.
- Every use case extends `BaseUseCase`, implements `handle(mixed ...$arguments)`, checks its
  arguments and forwards them to a typed private method. It is always invoked with `->run()`.

Where to start reading:

- `SyncGenerationUseCase` and `GenerationRepository::applyProviderState()`: the one place a
  generation changes status and the one place money moves.
- `HandlePixelforgeWebhookUseCase`: webhook verification and de-duplication.
- `SubmitGenerationUseCase`: how each kind of Pixelforge refusal is handled.
- `StartWaitingGenerationsUseCase`: who gets the next free slot at Pixelforge.
- `PricingTable::estimate()` and `TokenRates::costOf()`: the pricing rules.

```bash
vendor/bin/php-clean-architecture check              # fail on any layer violation
vendor/bin/php-clean-architecture rector             # add the marker interfaces by namespace
vendor/bin/php-clean-architecture make:use-case RefundGenerationUseCase
```

### Models

`app/Models/Generation.php`, `CreditLedgerEntry.php` and `WebhookEvent.php` are generated from
the database by [`giacomomasseron/laravel-models-generator`](https://github.com/giacomomasseron/laravel-models-generator)
and are not edited by hand. After changing a migration:

```bash
php artisan migrate
php artisan laravel-models-generator:generate
```

`config/models-generator.php` keeps the starter kit's `User` model out of generation, turns off
the pinned `#[Connection]` (it would tie the models to the local SQLite database), and declares
the JSON columns.

### Tracing

[`giacomomasseron/filo`](https://github.com/giacomomasseron/filo) is installed as a dev tool.

```bash
vendor/bin/filo on        # trace every request; `vendor/bin/filo serve` opens the viewer
vendor/bin/filo off
composer test:trace       # run the tests with tracing on
```

`tests/Feature/Generations/WebhookTraceTest.php` uses it to assert things the database can't
show, for example that a redelivered webhook never even reaches the ledger. Those tests are
skipped unless tracing is on.

## Deploying

Any host that runs Laravel works. The app needs four things beyond the web process:

1. A database (the code is portable; nothing is SQLite-specific).
2. A **queue worker**: `php artisan queue:work`. `QUEUE_CONNECTION=database` is enough.
3. The **scheduler**: `php artisan schedule:run` every minute (it runs the 30-second poll).
4. Environment: `APP_KEY`, `APP_URL`, `PIXELFORGE_API_KEY`, `PIXELFORGE_WEBHOOK_SECRET`,
   `ADMIN_EMAILS`.

An operator has to verify their email before `/admin/report` opens. With a real mailer that is
the link sent on sign-up. With `MAIL_MAILER=log` the link is in the application log.

On Laravel Cloud: create the app from the repository, attach a database, add a queue worker and
enable the scheduler, set the environment variables, and deploy. Then create a **separate
Pixelforge API key for the deployed app**, set its webhook URL to
`https://<your-app>/webhooks/pixelforge`, and copy its key and signing secret into the
environment. Because `GET /v1/usage` is per key, the admin report of the deployed app then
matches Pixelforge exactly.
