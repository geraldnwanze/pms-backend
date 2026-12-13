# PMS Backend (Laravel)

API and persistence layer for the [PMS Next.js frontend](../../nextjs/pms-frontend).

The API is under **`/api/v1/*`**: Sanctum bearer tokens, RBAC, a service layer, validation and one response envelope. It runs against Postgres.

## Setup

Uses **PostgreSQL** via Docker (`docker-compose.yml` — Postgres 17 on host port
**5433**, to avoid clashing with a system Postgres).

```bash
composer install
cp .env.example .env
php artisan key:generate
docker compose up -d           # starts pms-postgres, waits for healthcheck
php artisan migrate:fresh --seed
php artisan serve              # http://localhost:8000
```

`docker compose down` stops it; `docker compose down -v` also wipes the volume.
Point `DB_*` in `.env` at any other Postgres to skip Docker.

Why Postgres: most tables store nested arrays/objects (`lineItems`, `rounds`,
`items`, `history`, …) in `jsonb` columns — binary-stored, indexable, directly
queryable. Seed data (`database/data/seed-data.json`) is generated from the
frontend's own generator via `npm run dump:seed` there.

---

## v1 API

### API documentation (Swagger-style)

[Scramble](https://scramble.dedoc.co) generates interactive OpenAPI docs from the routes, validation rules and controllers, so they stay
in step with the code. With the app running in the `local` environment:

- **`/docs/api`** — the browsable documentation, with a "Send API Request" panel (paste a Sanctum token as the bearer token);
- **`/docs/api.json`** — the OpenAPI 3.1 document, or `php artisan scramble:export` to write it to `api.json` (git-ignored).

Outside `local` both return `403`. A staging copy can turn them on with `API_DOCS_PUBLIC=true` (the `viewApiDocs` gate in
`AppServiceProvider` reads it); leave it off wherever the API is public. Where they are on, `php artisan scramble:cache` stores the
generated document so the page opens fast (re-run it after each deploy; `scramble:clear` removes it). Only the v1 API is
documented (`config/scramble.php`): endpoints behind `auth:sanctum` show as needing a bearer token and the rest (sign-in, register, webhooks)
as public. Generating the document inspects the models, so **the database must be running**. The generic resources (properties, units, tenants,
…) share one controller, so their bodies are described generally, but each route has its own title, the roles allowed to read or change
it (from `config/rbac.php`) and its module (`app/Support/EntityDocs.php`). `tests/Feature/Docs` checks that every v1 route appears in the spec.

### Request / response shape

Every response is an envelope:

```jsonc
// success
{ "data": <payload>, "message": "Property retrieved.", "meta": null }

// list (data is an array; meta carries pagination)
{ "data": [ … ], "message": "…", "meta": { "current_page": 1, "per_page": 25,
  "total": 140, "last_page": 6, "from": 1, "to": 25 } }

// error
{ "message": "The given data was invalid.", "errors": { "code": ["required"] } }
```

Status codes: `200` ok, `201` created, `401` unauthenticated, `403` forbidden
(RBAC), `404` not found, `422` validation / invalid state.

### Auth

```
POST /api/v1/auth/register         { name, email, password, password_confirmation, role, phone? }  → { data: { token, user } }
POST /api/v1/auth/login            { "email": "...", "password": "..." }                            → { data: { token, user } }
POST /api/v1/auth/forgot-password  { "email": "..." }   (local: returns { reset_token, reset_url })
POST /api/v1/auth/reset-password   { email, token, password, password_confirmation }
GET  /api/v1/auth/me               Authorization: Bearer <token>
POST /api/v1/auth/logout           revokes the current token

# local/testing convenience for the demo picker:
GET  /api/v1/auth/demo-users                        one account per role
POST /api/v1/auth/login  { "role": "finance" }      passwordless
POST /api/v1/auth/login  { "userId": "mgr_2" }      account switch
```

`register` takes no role — every new account is a plain **`user`** and sees no
property data. Access comes from **`property_members`**: create a property
(you become its `owner`) or accept an invitation. Password-reset mail uses
`MAIL_MAILER=log`; the `reset_url` (`FRONTEND_URL/reset-password`) is returned
in the response in local/testing so the flow works without SMTP.

### Bot protection ("I'm not a robot")

Sign-in, register, forgot-password and reset-password can require a Cloudflare Turnstile check. It is **off** unless `TURNSTILE_ENABLED=true`; once on, a request
without a `captchaToken`, or with one Cloudflare does not confirm, is refused with `422` (`errors.captchaToken`). It fails **closed**: if Cloudflare cannot
be reached, answers with an error, or the secret key is missing, the request is refused rather than let through.

```env
TURNSTILE_ENABLED=true
TURNSTILE_SITE_KEY=...     # public: sent to the page so it can draw the widget
TURNSTILE_SECRET_KEY=...   # private: only ever sent to Cloudflare
```

Create a free Turnstile widget (Managed mode) in the Cloudflare dashboard (Turnstile) and list your domains there. For local work Cloudflare publishes
test keys that always pass (`1x00000000000000000000AA` / `1x0000000000000000000000000000000AA`); they are listed, commented out, in `.env.example` and are set in a fresh dev
`.env`. Never ship them.

- `GET /api/v1/auth/captcha` — `{ enabled, siteKey }`, so the app learns whether to show the widget (and which key) from the server: changing keys or
  switching it on needs no frontend rebuild. The secret is never returned.
- The challenge is checked **before** the password, so a refusal says nothing about whether the password was right, and the existing throttles still apply.
- Not asked for: the local-only passwordless demo sign-in (it is refused outside local anyway), and verify-email, which already needs an
  emailed secret token. Signed-in requests are never asked.
- Tests run with it off (`phpunit.xml`); `tests/Feature/Security/CaptchaTest.php` turns it on and fakes Cloudflare.

### Customers (organizations) — multi-tenancy

The app hosts many customers. An **organization** is one customer account; everything it owns carries an `organizationId`, and a request, queued job
or scheduled command acts for **one** organization at a time (`App\Support\Tenancy`).

- **Isolation is enforced in the models**, not left to each query: every customer-owned model uses `BelongsToOrganization` (a global scope, plus the
  organization stamped on create). With no organization set, those models read as empty and refuse writes: forgetting to set one fails closed. A client
  can send any `organizationId` it likes; it is ignored, and a row's owner can never be changed.
- **Who acts for which organization:** the `org` middleware sets it from the signed-in user; every API request starts with none (before the token is read).
  Queued jobs, broadcasts and queued mail carry it in their payload and get it back in the worker. Scheduled commands run once per active organization
  (`RunsForEachOrganization`), so each uses its own settings and module switches; a suspended organization is skipped and locked out.
- **Per organization:** the profile and integration switches (`organizations.settings`) and the module switches (`organizations.modules`), the
  superadmin who runs them, and the live-notification channels (`notifications.org.{id}.role.{role}` and `.all`).
- **Sign-up:** `POST /auth/register` with `organizationName` opens a new organization and makes that person its superadmin. An address that already has a
  property invitation waiting may leave the name out and joins the organization that invited it. One email is one account, in one organization: an address
  with an account elsewhere cannot be invited.
- **Platform operator tools:** `php artisan pms:make-superadmin <email> --organization=<id|slug>`; `php artisan db:seed` seeds a demo organization (`org_demo`).
  The webhook and the signed receipt link find their organization from the payment itself.
- **Proof:** `tests/Feature/Tenancy/IsolationTest.php` takes the position of a second customer and tries to list, read, change and delete the first one's rows for every
  resource, through the bootstrap, settings, modules, queues, webhooks and scheduled commands, and checks the guards themselves (every model is scoped).

### Plans, unit limits and the trial

What a customer can buy lives in `config/plans.php` (prices and caps there are **placeholders**: edit them, nothing else needs to move). A plan caps the
**units** an organization may hold and lists the **modules** it includes. Defaults: Starter (10 units, no Reports, Auto-debit, Payouts or Leasing), Growth (50),
Scale (200) and Enterprise (no cap, by arrangement).

- **Trial:** a new organization starts on a 14-day trial of Growth (`plans.trial`). While it runs, that plan's cap and modules apply. When it ends without a
  subscription the account keeps working with what it has (reading, editing, tenants paying) but **cannot add units** (HTTP 402 with the reason).
- **States** (`Organization::planState()`): `trialing`, `subscribed` (paying, or activated by hand) or `expired` (trial over, or no plan).
- **Cap:** enforced where units are created (`UnitService`), counting only that organization's units. Deleting a unit frees room.
- **Modules follow the plan:** a module the plan lacks is off whatever its switch says, cannot be switched on (422, naming the plan that has it), and its scheduled
  work pauses. Upgrading brings it back with the switch as it was.
- **Endpoints:** `GET /api/v1/plans` (public catalogue, for a pricing page), `GET /api/v1/billing` (the plan, usage and trial; administrators), `PUT
  /api/v1/billing/plan` (the account's superadmin, **only while on the trial**: it is the plan that will be paid for afterwards; it refuses a plan smaller than
  the units already held, and Enterprise). Once the trial is over or the account is subscribed the button stops working: changing plan is billing's job.
  Administrators are also sent `plan` in the bootstrap.
- **Operator:** `php artisan pms:set-plan <org id|slug> <plan> [--paid | --trial-days=N]` puts an organization on a plan, marks it subscribed (paid, or activated
  by hand), or restarts its trial. Organizations that existed before plans are moved to Enterprise, subscribed, so nothing they use stops.

### Subscriptions (monthly, by card)

Customers pay for a plan monthly, by card, through Paystack. It uses the platform's own Paystack account (`PAYSTACK_*`); tenants' rent will move to each
customer's own keys separately.

- **Paying:** `POST /billing/subscribe {plan}` starts Paystack's hosted checkout for the first month (card only) and returns its URL; Paystack sends the customer
  to `/billing/callback?reference=…`, where the app calls `POST /billing/verify`. The webhook (`charge.success`) does the same if they never come back. The amount
  Paystack took must equal what was asked for. The card **token** is kept encrypted and never serialised; the card number is never seen.
- **Each month:** `php artisan pms:bill-subscriptions` (daily, 05:30) charges the saved card on the due date. One reference per subscription, period and attempt, so
  re-running never charges twice; a charge whose answer is lost (timeout) is **not** counted as a failure and is settled by asking Paystack, never by charging again.
- **When it fails** (`config/plans.php` → `billing`): retried 1, 3 and 5 days after the due date; the account is **past due** (nothing taken away); after 7 days
  **lapsed** (cannot add units); after 14 days **suspended** for non-payment: everyone but the superadmin is locked out, and the superadmin can sign in and reach
  only the billing screens (everything else answers 402). Replacing the card (`POST /billing/card`, a ₦50 check that is refunded) also charges the overdue month,
  and a successful payment restores the account at once. Days are calendar days after the due date, so the hour of the daily run never matters.
- **Changing plan:** a bigger plan is charged in full now and starts a new month (nothing is credited for days left); a smaller one takes effect at the next
  renewal (dropped, with a notice, if the units no longer fit by then). `POST /billing/cancel` stops renewal at the end of the paid month; `POST /billing/resume`
  undoes it. After a cancelled month ends the account keeps its data but cannot add units.
- **Custom arrangements:** an organization marked subscribed by hand (`pms:set-plan --paid`, no subscription of its own) keeps working and cannot subscribe or change
  plan in the app: that is a conversation, not a button.
- **Told by:** in-app notifications to the account's superadmin (payment received, failed, ended, plan change not applied, account active again). Email is not wired yet.

### Each customer's own Paystack account (rent)

Tenants' rent is collected into **the customer's own Paystack account**, so the platform never holds it. `PAYSTACK_*` in `.env` is now only the platform's own account,
used for what customers pay *us* (subscriptions); it is never used for anyone's rent, and there is no fallback to it: a customer with no account connected has no online
payments (HTTP 503), however the server is configured.

- **Connecting:** the account's superadmin enters the public and secret key on **Integrations** (`PUT /api/v1/integrations/paystack`). The shape is checked (`sk_`/`pk_`,
  live or test, both the same mode), then the secret is **verified with Paystack itself** before it is kept (nothing is kept if Paystack refuses it or cannot be reached).
  `GET` tells administrators whether an account is connected, in which mode, and the public key; `DELETE` disconnects. Rate-limited.
- **The secret key:** stored encrypted (`APP_KEY`), hidden from every model output, never logged, never returned (the screen gets only `sk_live_••••` and the last four
  characters), and never repeated in an error message. Connecting and disconnecting are audited without the keys.
- **Webhooks:** each customer gets its own address, `POST /api/v1/webhooks/paystack/{token}`, shown on the Integrations screen to paste into Paystack. The token only says
  *whose* webhook it is; the signature is then verified with **that customer's secret key**, and the payment is looked up inside that customer only. The platform's own
  webhook, `POST /api/v1/webhooks/paystack`, verifies with the platform key and settles **subscription** payments; rent arriving there is refused, except for a customer still on
  the platform's keys from before customers had their own.
- **Changing accounts:** saved cards (auto-debit) are tokens of the Paystack account that made them. Replacing the keys with a *different* account, or disconnecting, turns every
  saved card off (revoking it at the old account first) and tells each tenant; re-saving the same account's keys changes nothing.
- **Existing installs:** customers that existed before this are given the server's current Paystack keys, so how they get paid does not change until they connect their own. The demo
  organization gets the server's keys too when it has some (development convenience).

### The platform console (operators)

For the people who run the service. A **platform operator** belongs to no customer (`role = operator`, no organization) and is made only from the command line:

```bash
php artisan pms:make-operator ola@yourcompany.com --name="Ola" --password="at-least-12-characters"   # or leave --password out to be asked
php artisan pms:make-operator ola@yourcompany.com --revoke                                           # deactivates and signs out everywhere
```

An email that belongs to a customer's account cannot be turned into an operator. Operators sign in on the normal form (same Turnstile check) and land in `/platform`.

- **What they see:** each customer's *business*: who they are, plan and state (trialing, paying, overdue, restricted, not subscribed), whether they pay and how, how big they are
  (counts of properties, units, tenants and people) and their own billing history. **Never a customer's data:** no tenants, properties, payments, documents, and never a key or card
  token. An operator also cannot read or change any customer record through the ordinary API (every such route refuses or answers empty).
- **Endpoints** (`/api/v1/platform/*`, middleware `platform`; every other role, a customer's superadmin included, gets 403): `overview` (customers by state, monthly recurring revenue,
  collected in 30 days, signups, who is at risk, trials ending), `organizations` (search, state and status filters, paging), `organizations/{id}`, `activity`, and the actions below.
- **Actions:** **suspend** (needs a private note; locks everyone in that customer out at once, the owner included, and stops it being charged; unlike an unpaid account there is no way in to
  pay it away), **restore** (optionally giving more time to pay, because a customer still overdue would be suspended again by the daily run, and it warns if so), **extend trial**,
  **extend the paid period** (moves the next charge and stops the chasing), and **set plan** (plan only, subscribed by arrangement, or a trial). A customer that pays by card keeps its
  plan tied to its subscription, so setting its plan is refused.
- **Logged twice:** in the operators' own log (`platform_actions`: who, what, to which customer; it belongs to no customer and none can reach it) and in the customer's audit trail as
  "Platform support: …", without saying which operator. The customer's superadmin is also told in the app about restores and extensions.






### Service charges and levies

Recurring charges an estate or building raises on its units (service charge, security, sinking fund), **billed to each unit's owner or occupant and kept apart from rent**. The module
`levies` ("Service charges & levies") is on for Growth and above, and can be switched off like any other.

- **A charge** belongs to a property (`/api/v1/levy-charges`, managed by admin, manager and finance; owners may read). It names how each unit's share is worked out, always as a **yearly**
  figure (like rent): `flat` (the same for every unit), `per-sqm` (an amount per square metre), `by-type` (an amount per unit type), `budget` (a whole-estate budget shared out by floor area,
  to the naira: the few naira left over go to the largest remainders, ties by id, so a re-run gives the same split) or `unit-figure` (each unit's own `serviceCharge`). It also has a
  cycle (monthly, quarterly, half-yearly, yearly), a start date and an optional end date, and can be switched off. A charge that has invoices cannot be deleted, only switched off.
- **The daily run** `pms:generate-levies` (06:10, for every customer in good standing, safe to re-run, `--dry-run` and `--date`) raises **one invoice per unit per period**. Periods run from the
  charge's own start date; one is invoiced once it is two weeks away or under way, due on its first day; periods already over are never back-billed; a part-period at the end is prorated by
  days. The database refuses a second invoice for the same charge, unit and period.
- **Who is billed:** the person named on the unit (`levyPayerId`, one of the customer's own people, so an owner who lives there can be billed), otherwise the tenant of its current lease. A
  unit with neither is reported and left out, never billed to a guess. `levyExempt` units are never levied.
- **Levy invoices** carry `kind = levy`, the charge, and **no lease**, so payment, late fees, reminders and the tenant's invoice list work on them as on any other invoice.
- **No double billing:** a charge on `unit-figure` (or one marked `replacesServiceCharge`) takes the units' service charge off the rent invoices of that property while it is on, and hands it
  back when it is switched off or the module is.
- **Preview:** `GET /api/v1/levy-charges/{id}/preview` shows what the next period would bill, unit by unit, with the payer and the units that have nobody to bill. It bills nothing.
- **Arrears** (`GET /api/v1/levy-arrears?propertyId=&chargeId=&overdue=&asOf=`, for staff who may read charges, limited to the properties they belong to): the position per unit and
  payer (owed, overdue, oldest due date, days late, an ageing split into not yet due / 1-30 / 31-60 / 61-90 / over 90 days, notices sent), a summary (billed, collected, outstanding, overdue
  and the collection rate of what has *fallen due*, so paying ahead does not flatter it), and a breakdown by charge. Only levy invoices count; cancelled ones never do; what is owed on an
  invoice is its total (late fee included) less what was paid.
- **Statement** (`GET /api/v1/units/{id}/levy-statement`): one unit's levy invoices with the payments against them, its totals and ageing, and the notices sent.
- **Demand notices** (`POST /api/v1/demand-notices {unitIds[], note?, force?}`, admin, manager and finance; `GET /api/v1/demand-notices` lists them): one notice per unit and payer for
  what is **overdue** (not what is merely coming). The payer is told in the app and the notice is recorded and audited. A unit already sent a notice in the last seven days is skipped unless
  `force` is set, and units with nothing overdue, or on a property the sender is not on, are skipped and reported (the last two look the same, so nothing leaks). No email is sent.
- **Reminders** about a levy invoice say what they are about ("Service charge overdue", "Your service charge is due soon"), in the app and by email, instead of calling everything rent.

### Prepaid meters (credit)

Every meter is **prepaid**: it holds a credit balance in whole naira, and its readings take the use off it at the meter's rate, so a tenant can see what is left. There is no invoice-based
meter billing (no bill-per-meter, bulk or monthly run, or final bill): the only invoice a meter can lead to is the one for use past its credit when a tenant moves out.

- **The ledger:** every movement is a row in `meter_credits` (`opening`, `topup`, `usage`, `adjustment`, `refund` later), written in the same transaction and under the meter's row lock as the
  balance it changes, so the balance is always the sum of its rows and two writers cannot lose one another. The balance can go **below zero** (used past its credit); the next top-up pays that
  off first. The database refuses a second credit for the same online payment (the unique index is ready for online top-up).
- **A reading charges the use:** `POST /meters/{id}/readings` takes the units since the meter was last *charged* (`billedReading`) at the current rate. A first reading only sets the starting
  point; a reading below it (replaced or misread meter) charges nothing and leaves the starting point; use worth under ₦1 waits until it adds up. A prepaid meter with no rate cannot be read,
  because the use could not be charged. Closing readings at move-out go through the same path.
- **What is left:** the meter carries `creditBalance`, `remainingUnits` (what the credit buys), `dailyUse` (from the last 30 days of readings), `daysLeft`, `creditState` (`ok`, `low` when it should
  run out within 3 days at that rate, `out` at zero or below) and `creditAsOf` (the latest reading's date: "remaining" is as of then, and between readings it is an estimate).
- **Staff** (the people who may edit the meter; module `utilities`): `POST /meters/{id}/credit {amount, method: cash|transfer|other, reference?, note?, date?}` (₦1 to ₦10,000,000; audited; the
  tenant is told in the app), `POST /meters/{id}/adjust {amount, note}` (either direction, a reason is required), and `GET /meters/{id}/credit-history`, which the tenant who holds the unit can also read for their own meter. Credit cannot be changed through the ordinary meter edit.
- **Online top-up by the tenant** (`POST /payments/paystack/top-up {meterId, amount}`, ₦100 to ₦10,000,000, module `utilities`, 10 a minute): only the tenant who holds the meter's unit today
  (a lease that has ended or not begun does not count), only on a prepaid meter with a rate. It records a payment with **no invoice** (`type = meter-topup`, `meterId`, status `initiated`) and starts
  a Paystack checkout in the customer's own account; **nothing is credited yet**. When Paystack confirms it (the browser's return calls `POST /payments/paystack/verify`, and the webhook is the
  backstop if the tenant never comes back) `settle()` credits the meter instead of an invoice: the payment is re-read under a lock, an approved one is left alone, only what Paystack says was paid
  is credited, and the database refuses a second credit for the same payment. A failed or abandoned checkout credits nothing; a checkout Paystack refuses or cannot be reached for is recorded as
  failed and answered with a plain 502. A top-up is **not rent**: it is left out of the owner statement's collections, and it cannot be refunded as a payment (take the credit off with an adjustment,
  and return the money through Paystack). It cannot be forged through the manual payment form.
- **Low-credit alerts** (`CreditAlertService`): after anything that changes a prepaid meter's credit (a reading, a top-up, an adjustment, a refund) the meter is looked at again. When it gets
  **worse** (fine to low, fine or low to out) the tenant who holds the unit is told in the app, and the managers too when it has run out ("A meter is out of credit", linking to
  `/utilities?credit=out`). The same news is not repeated on every reading; a top-up that makes it fine resets it, so the next time it runs low is news again, and one that only improves it is
  quiet. `pms:credit-reminders` (daily 07:20, every customer, `--date` for testing) repeats it every 3 days while the meter stays low or out. A unit nobody holds is left alone, a common-area
  meter tells only the managers (and only when out), and an alert that cannot be sent never fails the reading behind it. Move-out readings do not alert. No email.
- **Moving out** (`MeterCreditService::settleOnMoveOut`, run when a lease is terminated and when one runs out, and only when nobody else holds the unit): a meter
  used past its credit is the leaver's debt, so one invoice is raised to them (a line for each such meter, due in 14 days, `type utility`) and each meter is brought back to nothing by a
  `settlement` row, in one transaction, so the next tenant does not start owing it; it never fails the termination. The deposit can be applied against that invoice like any arrears. Credit
  **left over** is the tenant's money and is never touched automatically: `POST /meters/{id}/refund {amount, method, reference?, note?}` (staff; no more than the meter holds; recorded, audited,
  the last tenant told) takes it off once it has been handed back. `GET /leases/{id}/meter-settlement` (staff who manage meters) lists the lease's prepaid meters as `surplus`, `shortfall` or
  `settled`, and the termination answer carries the same list plus `creditShortfall`.
- **Not here yet:** email for any of these notices.

### Team membership & invitations

```
POST   /api/v1/properties/{property}/invitations   { email, role }   owner/manager of that property
GET    /api/v1/properties/{property}/members
DELETE /api/v1/properties/{property}/members/{member}                 revoke (keeps ≥1 owner)
GET    /api/v1/invitations                                            pending invites for me
POST   /api/v1/invitations/{member}/accept
POST   /api/v1/invitations/{member}/decline
```

- A `property_members` row is `(propertyId, email, role, status)` —
  `invited → active | declined | revoked`. `userId` is linked when a matching
  account exists (or on registration with that email).
- **PropertyScope** grants a property only for an **active** membership, so a
  plain user's bootstrap is empty until they accept one. `visibleIds()` = the
  user's active membership property ids (admin = all).
- `User::recomputeRole()` denormalises `users.role` from active memberships by
  precedence (`owner > finance > manager > agent > maintenance > tenant > user`),
  so all the existing RBAC keeps working off `user->role`. It runs on accept,
  decline, revoke and property creation.
- Accepting a `tenant` invitation auto-creates a `tenants` record and links it
  (`property_members.tenantId` + `users.tenantId`) so the portal resolves.
- `bootstrap` also returns `memberships` (all of the user's rows) and
  `invitations` (pending), keyed alongside the data collections.

#### A tenant's household

```
GET    /api/v1/household                          the family I have invited (invited + joined)
POST   /api/v1/household/invitations              { email, relation[, leaseId] }   tenant only
DELETE /api/v1/household/{member}                 the tenant removes someone (or withdraws an unanswered invite)
POST   /api/v1/household/{member}/leave           a family member leaves
```

- A tenant invites up to **5** family members (`MembershipService::MAX_HOUSEHOLD`, invited and joined both count) to their current tenancy.
  The row is an ordinary `tenant` membership with `household = true`, `relation` (spouse, partner, child, parent, sibling, relative, other)
  and the **tenant's own `tenantId`**, so a family member reads and acts on the same record: the lease, bills, meters and notices,
  paying and meter top-ups, maintenance requests, messages. Nothing else in the app needed to change for that.
- What a family member cannot do (`User::isHouseholdOnly()`): set up or cancel **auto-debit**, **save a card** when paying, or invite anyone.
  Someone who is a tenant in their own right somewhere as well keeps the tenant's powers for that tenancy.
- Accepting links `users.tenantId` to the tenant's record (so the portal resolves, as for a tenant); removing or leaving clears it again unless
  they hold that tenancy another way. The tenant and the property manager get an in-app notice when someone joins. Managers still see the
  rows in the property team list (`household: true`) and can remove them there.
- Same address rules as any invitation: verified email to accept, one email is one organization, no duplicates, not the tenant's own address.

Seeding is **fresh-start**: only `admin_1`, `owner_1`, `owner_2` get accounts
(password `password`); all property data is kept and owner memberships are
generated from each property's `owners`. Managers/agents/tenants are rebuilt
through invitations.

### Bootstrap & reset

```
GET  /api/v1/bootstrap      every collection the caller may see, keyed like the SPA's Redux store
POST /api/v1/admin/reset    admin only — re-seed and return a fresh bootstrap
```

Creates accept a client-supplied `id` (and `code`/timestamps) so an optimistic
SPA stays consistent; the service generates any that are omitted.

### Resources

`GET|POST /api/v1/{resource}` and `GET|PUT|PATCH|DELETE /api/v1/{resource}/{id}`
for: `properties`, `buildings`, `units`, `tenants`, `leases`, `invoices`,
`payments`, `maintenance`, `expenses`, `vendors`, `inspections`, `meters`,
`listings`, `leads`, `documents`, `notifications`, `notices`, `messages`,
`audit` (read-only), `tasks`, `events`, `users`.

List queries accept `?search=`, `?<column>=` / `?filter[<column>]=`,
`?sort=<col>` / `?sort=-<col>`, `?page=`, `?per_page=` (max 100).

### Workflow actions

```
POST /api/v1/payments/submit                 { invoiceId, type, method, amount, paymentDate, reference, … }
POST /api/v1/payments/{id}/approve           { notes? }
POST /api/v1/payments/{id}/reject            { reason }
POST /api/v1/payments/{id}/request-info      { note }
POST /api/v1/payments/{id}/refund            { reason }
POST /api/v1/maintenance/{id}/transition     { status, assignedToId?, materialsCost?, … }
POST /api/v1/maintenance/{id}/rounds         { stage, date, outcome, findings }
POST /api/v1/leases/{id}/renew               { endDate }
POST /api/v1/leases/{id}/terminate
POST /api/v1/invoices/{id}/cancel
POST /api/v1/expenses/{id}/status            { status }
POST /api/v1/meters/{id}/readings            { value, date }
POST /api/v1/tasks/{id}/toggle
POST /api/v1/messages/mark-thread-read       { threadId }
POST /api/v1/notifications/{id}/read
POST /api/v1/notifications/read-all
```

### RBAC

`config/rbac.php` holds the permission matrix, mirroring the frontend's
`src/config/roles.ts`. Enforcement has two layers:

- **Capability** — `App\Policies\EntityPolicy` checks the acting role has the
  permission for the verb (`view`/`create`/`edit`/`delete`/`approve`…). Admins
  and superadmins bypass. Payment approval is restricted to `finance` + `admin`.
- **Visibility** — `App\Services\PropertyScope` computes the property/tenant ids
  a user may see (owner → owned, manager/agent → assigned, finance → their
  owner's portfolio, maintenance → assigned jobs, tenant → their unit). Every
  service's `scopeQuery()` applies it, so list *and* show/update/delete are
  filtered identically; an out-of-scope id returns `403`.

### Modules and the superadmin

Properties, units, tenants, leases, invoices, payments, users, notifications, settings and the dashboard are the **core** and
always on. Everything else is a **module** that a **superadmin** can switch off for the whole platform. A module that is off:

- answers `403 {"message": "The … module is turned off.", "module": "<key>"}` on its routes — to everyone, superadmins included;
- sends nothing in `GET /bootstrap`, and is trimmed from the dashboards, the resident portal and analytics (the API empties the module's
  lists and queues; the app also leaves out the tiles and cards that show its figures, such as open maintenance or expenses);
- stops its scheduled work (the commands print `Skipped: the … module is turned off.`), and its follow-on effects in other
  flows (no closing readings at move-out while Utilities is off; no card saved for auto-debit while Auto-debit is off).

Nothing is deleted: switching a module back on restores everything. Every module is on until a superadmin says otherwise (only the
switched-off ones are stored, in the `modules` row of the `settings` table), so a module added later is on by default.

| Key | Module | Needs |
|---|---|---|
| `utilities` | Utilities & meters: readings, prepaid credit and top-ups, move-out settlement | |
| `auto-debit` | Auto-debit: saved card, charged on the due date | |
| `reminders` | Late fees & reminders: late fees, rent reminders, lease-expiry reminders | |
| `maintenance` | Maintenance requests and the work-order flow | |
| `payouts` | Technician payouts | `maintenance` |
| `inspections` | Inspections | |
| `expenses` | Expenses & vendors | |
| `leasing` | Listings & leads | |
| `documents` | Documents | |
| `communications` | Notices & messages | |
| `planner` | Tasks & calendar | |
| `reports` | Reports & analytics | |

A module that needs another is off whenever that one is. Switching one off that others need is refused with a `422` listing them,
unless the request sets `cascade`, which switches them off too; a module cannot be switched on while one it needs is off.

```
GET /api/v1/modules                      # anyone signed in: key, label, description, requires, dependents, enabled
PUT /api/v1/modules/{key}                # superadmin only: {"enabled": false, "cascade": false}
```

`/bootstrap` also carries `data.modules` (`{key: bool}`) so the app can hide what is off. Each change is written to the audit trail.
Two superadmins switching at once cannot undo each other: the switch re-reads the stored list under a row lock inside a transaction.

**The superadmin role.** A superadmin is an admin who can also switch modules (`config/rbac.php` derives it from `admin`, so the two
cannot drift apart). There is no screen or API for making one — on purpose — only the command, run on the server:

```bash
php artisan pms:make-superadmin you@example.com                 # new account: asks for the name and the password (twice, hidden)
php artisan pms:make-superadmin you@example.com --name="Your Name" --password=...   # or give them (the password lands in shell history)
php artisan pms:make-superadmin existing@example.com            # promote an existing account (asks first; --force skips the question)
php artisan pms:make-superadmin them@example.com --revoke       # take it away again: back to admin (--to=user for a plain account)
```

A superadmin account is protected in the app too: only a superadmin may edit one at all (otherwise an admin could set its password and
sign in as it), and nobody can change its role or status, or delete it, through the app — use `--revoke` first. The audit trail shows
these command-line changes with the source "Command line".

An account that belongs to a property or a tenancy cannot be promoted (use a separate account), nor can a deactivated one.
`--revoke` refuses to remove the **only** superadmin: make the new one first, then revoke the old one. Every change is recorded in the
audit trail as `system`. The dev seeder adds one (`superadmin_1`, superadmin@test.com) with the usual demo password.

**Adding a module.** Add its entry to `App\Support\Modules::DEFINITIONS` (label, description, `requires`, and the REST `resources` it
owns), then gate what the REST loop does not cover: put `->middleware('module:<key>')` on its action routes in `routes/api.php`, have
its scheduled commands use `SkipsWhenModuleOff`, and trim it from any dashboard or portal payload. The tests in
`tests/Feature/Modules` fail if a registry entry names a resource that does not exist or is claimed twice, or if a gated route is
missing from the list in `ModuleGatingTest`. The frontend half is in its README.

### Background work: the queue worker and the scheduler

Two processes run beside the web server, and both are needed:

- **Queue worker** — sends every email (they are queued, never sent during a request) and browser push notifications.
- **Scheduler** — fires the daily and monthly jobs (all times server time): 03:00 prune old failed jobs · 06:00 generate
  invoices · 06:15 on the 1st bill utilities · 06:30 refresh statuses · 06:45 late fees · 07:00 rent reminders ·
  07:15 lease-expiry reminders · 07:30 auto-debit. List them with `php artisan schedule:list`.

**Development:** `composer dev` (`php artisan dev`) starts the server, the queue worker, the scheduler, Reverb, logs and
Vite together. Nothing else to run.

**Anywhere else** (a server, a container) run these two, each kept alive by your process manager. Ready-made files are in
`deploy/supervisor/pms.conf` and `deploy/systemd/` (copy, then change the paths and user); a container restart policy works too:

```bash
php artisan queue:work --tries=3 --max-time=3600     # restarts itself hourly; run `php artisan queue:restart` after each deploy
php artisan schedule:work                            # or a cron line: * * * * * cd /path && php artisan schedule:run
```

**Is it running?** `php artisan pms:status` shows the last time the scheduler ticked and the last time a worker ran a
job, plus how many jobs are waiting or failed. It exits 1 if either has been silent for more than three minutes, so a
monitor or a cron mail can use it. (The scheduler queues a tiny job every minute; a worker running it is the proof.)

**Being told:** every five minutes the scheduler checks the worker. If it has stopped, the superadmins get an in-app
notification ("The queue worker has stopped"), and another when it is back; they also get one when jobs start failing
(again only when there are more). The scheduler cannot report on itself, so point an uptime monitor at
`GET /api/health/background`: it answers 200 while both are beating and 503 when either is not.

**When a job fails:** emails are tried three times, 30 s then 2 min apart (push twice, 30 s apart); after that the job
stays in `failed_jobs` for a week and a line is written to the log. `php artisan queue:failed` lists them,
`queue:retry all` runs them again.

A module that is turned off pauses its own scheduled commands (see above); the heartbeat and housekeeping are never paused.

### Architecture

```
Route → EntityRequest (validation) → Controller (thin)
      → Service (RBAC scope + business logic + Eloquent)   ← no repository layer
      → Model
Controller → EntityResource → ApiResponses envelope
```

- `app/Services/CrudService.php` — base: paginate/find/create/update/delete with
  scope + lifecycle hooks. Concrete services (`PropertyService`, …) set
  searchable/filterable/sortable columns and override `scopeQuery()`.
- Workflow services (`PaymentService`, `MaintenanceService`, `LeaseService`,
  `InvoiceService`, `ExpenseService`, `MeterService`, …) add domain methods
  ported from the frontend's `src/store/dataSlice.ts` reducers.
- `app/Support/EntityRegistry.php` — resource → model + service map; drives the
  route loop, the generic `EntityController`, and policy registration.
- `app/Support/ValidationRules.php` — rules per resource (relaxed to `sometimes`
  on update).
- `app/Http/Concerns/ApiResponses.php` + `app/Exceptions/ApiExceptionRenderer.php`
  — the envelope and error shaping.
- `AuditService` / `NotificationService` — shared, injected into workflow services.

---

## Notes / limitations

- The demo passwordless `{role}` login is gated to `local`/`testing`/`development`.
