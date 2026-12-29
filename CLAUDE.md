# CLAUDE.md

This file provides guidance to Claude Code (claude.ai/code) when working with code in this repository.

## Development Commands

```bash
# Start all dev services (server + queue + logs + Vite) concurrently
composer run dev

# Or individually:
php artisan serve
npm run dev
php artisan queue:listen
php artisan pail          # real-time log viewer

# Migrations
php artisan migrate
php artisan migrate:fresh --seed

# Code style
./vendor/bin/pint

# Tests
php artisan test
php artisan test --filter TestClassName

# Filament
php artisan filament:upgrade
php artisan shield:generate --all    # regenerate RBAC permissions
php artisan shield:super-admin --user=EMAIL

# Custom commands
php artisan app:exchange-rate        # sync exchange rates
php artisan sitemap:generate
```

## Group of Companies — cross-site sync (IMPORTANT)

**KASAROSE LOGISTICS** is the **parent company** of the group (formerly the *KasaBazaar Group of Companies*; it also
absorbed RDD Shipping). **This repo (directory name `kasabazaar`) serves all of kasarose.com**: the public website
(see "Public website" below) and the back office — Filament admin, client/investor portals, the mobile API and the
marketplace API. The public site was the plain-PHP `Projects/website/KasaRose Website` repo until October 2026,
when it was ported in here and that repo was retired; **rddshipping.com was dropped at the same time** — nothing
should link to it. `config('group.parent')` describes KASAROSE LOGISTICS itself: `name`, a `group_name` for
sentences ("the KASAROSE LOGISTICS group"), `url` (kasarose.com), `tracking_url`, and its own card copy.

| Company | What it is | Repo | Stack |
|---|---|---|---|
| **KASAROSE LOGISTICS** (parent) | kasarose.com — public site and back office | this repo | Laravel 11 + Filament 3 |
| KASAROSE MARKET | Ecommerce marketplace (kasarosemarket.com — domain unconfirmed) | `Projects/website/kmarket` | Laravel 12 + Livewire + Filament 4 |
| Neoride Africa | Tricycle mobility, last-mile transport | `Projects/neoride` | Plain PHP template |

(All live under `C:/xampp/htdocs/`.) `Projects/website/KasaRose Website` (retired) and
`Projects/website/kasabazar-website` (older pre-rename copy) are former versions of the parent's site, not companies.

Facts that still legitimately name KasaBazaar are left alone: the registered legal entity (`GROUP_LEGAL_NAME`,
"KasaBazaar Limited"), the SMS sender name and the carrier-registered SMS terms URL
(`config('group.sms_terms_url')`), receipt account names and operational mailboxes.

### KASAROSE MARKET is an API consumer of this app

KASAROSE MARKET is the group's multi-vendor marketplace, launched as *KasaBazaar Market* (then *KASAROSE*). It
is a **separate application that talks to this one strictly over `/api/v1`** — there is no shared database
connection, and it has no local product or order schema of its own. Two consequences:

- **Never break `/api/v1` response shapes without checking `kmarket`.** Renaming a field, changing a status
  string or altering pagination metadata will break the storefront silently. The consuming clients are in
  `kmarket`'s `app/Services/Kasabazaar/*`.
- Operationally, KASAROSE LOGISTICS **carries a share of KASAROSE deliveries** — nationwide road freight and anything
  arriving from the US warehouse — and returns tracking events for them. That relationship is described in both
  privacy policies and both delivery policies, so a change to it is a cross-repo change.

### Auctions and storefront banners (marketplace)

Both are owned here and consumed by kmarket over `/api/v1/marketplace/{auctions,my-auctions,banners}`.

- **Auctions are not ecommerce products.** A lot (`auctions` table) is sold once to the highest bidder and never
  appears in the catalogue. `AuctionService` owns every state change: `placeBid()` locks the auction row and
  re-checks the minimum (starting price, then current + increment), refuses the leader and the seller, and extends
  `ends_at` by `extension_minutes` for late bids; `close()` (run every minute by `app:close-ended-auctions`) records
  the outcome (`sold` / `reserve_not_met` / `no_bids`) and opens a `payment_due_at` window
  (`ecommerce.auction_payment_window_hours`); `checkout()` turns the win into a one-item order via
  `EcommerceOrderService::createFromAuction()` — the order item has `ecommerce_product_id = null`, so inventory
  deduction skips it — and reuses a still-pending group on retry.
- **The reserve price never leaves the backend.** `AuctionResource` exposes only `has_reserve` / `reserve_met`, and
  bid histories show masked names (`AuctionBid::maskedBidderName()`).
- **Unpaid wins.** `handleLapsedPayment()` (run by the same scheduled job) records an `auction_payment_defaults`
  row, cancels the unpaid order, and offers the lot to the next distinct bidder at their own highest bid if it meets
  the reserve (`offer_round` counts offers; `ecommerce.auction_max_second_chances`). Nobody left → outcome `unpaid`
  and staff use **Relist**. Second-chance buyers may decline (`POST auctions/{slug}/decline`); original winners may
  not. `winner`-kind defaults at or above `ecommerce.auction_max_payment_defaults` bar the user from bidding.
- **Vendor auctions.** `/api/v1/marketplace/vendor/auctions` lets vendors draft lots, upload photos and `submit`
  them (status `pending_review`); staff **Approve** or **Send back** (with `review_notes`) in Filament. Vendors can
  never publish, and published lots are read-only to them.
- **Discovery endpoints.** `products/{id}/related` (same category by nearest price, plus more from the vendor) and
  `search/suggest` (products, categories, live auctions). Catalogue search matches every word across name, SKU,
  description, specifications (lower-cased JSON text), category name and vendor name.
- **Banners** (`banners` table, Filament "Storefront Banners") moved here from kmarket in October 2026. Artwork is
  text-free; kmarket renders the copy. `BannerSeeder` installs the launch slider from
  `database/seeders/assets/banners/` and is safe to re-run.

### The roster

**Every company roster lives in exactly one file per repo. Never hardcode a sister company's name or URL in a
blade — read it from the roster.**

| Repo | Roster file |
|---|---|
| kasabazaar (here) | `config/group.php` |
| kmarket (KASAROSE MARKET) | `config/group.php` |
| neoride | `parts/group_companies.php` |

### The rule

**Before you finish any change that touches company identity, cross-links or legal/policy copy, check whether the
same change is needed in the other repositories (kmarket, neoride) — and make it there too, in the same session.**

Changes that always require the cross-repo sweep:

- Adding, renaming or removing a group company, or changing its tagline, role or one-line description.
- Changing any company's production domain (edit `config/group.php` and the `*_SITE_URL` env vars, never a blade).
- Any edit to `resources/views/site/privacy-policy.blade.php` — it names the other companies and describes what
  data passes between them. If it says KASAROSE passes us delivery addresses, the KASAROSE privacy policy must
  describe the same flow from its side.
- Changing the operational relationship between companies (who carries what, who is the point of contact).
- Changing shared contact details (published phone numbers, support email, registered address).
- Changing an `/api/v1` contract KASAROSE consumes (see above) — that is a code sweep, not a copy sweep, but it is
  still cross-repo.

Changes that do **not** need the sweep: Filament admin work, cashbook/payroll/fleet domain logic, PDF and Excel
generation, tenant/branch scoping, shipment workflow.

### Where the cross-links surface here

- `config/group.php` — the roster, the parent-group URLs and this company's own identity strings. A company with
  `show_on_website => false` (Neoride, since 2026-09) stays in the roster but is left off the marketing pages.
- `App\Services\PublicWebsite::groupCompanies()` — the parent card plus the visible sister companies; drives the
  footer's "Our Companies" column, the About and Our Companies pages and the tracking page's marketplace
  banner. The homepage deliberately has no companies section (trimmed 2026-11-03 to keep it short).
- `resources/views/site/privacy-policy.blade.php` ("Sharing Within the KASAROSE LOGISTICS group") and
  `resources/views/site/terms.blade.php` ("12. Our Sister Companies") loop the **full** roster, hidden companies
  included — a legal disclosure of who receives data must not follow a display decision.

### Public website (kasarose.com)

Ported from the plain-PHP KasaRose Website in October 2026. Blade views in `resources/views/site` (layout
`site/layouts/app.blade.php`, partials in `site/partials`), static assets in `public/site` (compiled CSS — the SCSS
source is kept in `resources/site/scss` but nothing here builds it; reference files with `asset('site/...')` or the
cache-busting `@siteAsset('css/style.css')`), copy data (contact details, services, delivery time frames, form
recipients) in `config/website.php`, shared view data from `App\Services\PublicWebsite` via a `site.*` view composer.

- **Routes** keep their pre-port names (`home-page`, `our-tracking`, `privacy-policy`, `terms`, `our-feeback`, ...)
  because emails, PDFs and the shipment portal use them. Every old `*.php` URL (`tracking.php?ref=`,
  `news-detail.php?slug=`, `sms-terms.php` — carrier-registered —, the seven pre-merge service pages) 301s to its
  route with the query string kept. Don't remove those redirects: printed invoices and labels carry them.
- **Tracking** (`/tracking?ref=`, also `?query=`) is `App\Services\PublicShipmentTracking`: status, stages, dates and
  history for anyone holding the number; items and masked receiver names only when looked up by the random tracking
  number, never by the sequential shipping reference. No addresses, phones, VINs, values or payment state. It reads
  the raw `status` string so legacy values still display — a `ShippingStatus` case added or renamed must be mapped in
  `statusMeta()`.
- **Forms** (contact, quote, feedback) post by AJAX (`public/site/js/form.js`, plain-text responses) to
  `POST /enquiries` → `WebsiteEnquiryController`: contact/quote become `ContactMessage`, feedback becomes
  `CustomerFeedback`, and `WebsiteEnquiryReceived` copies each to `config('website.form_recipients')`. SMS consent is
  an optional checkbox stored as `sms_opt_in` — never make it a condition of sending the form.
- **Form spam.** Every form includes `site.partials.form-guard` (hidden trap field + encrypted opening time).
  `EnquirySpamFilter` holds a submission by setting `spam_reason`: it is saved, never emailed, and listed on the
  "Suspected spam" tab in the admin. Nothing is discarded. Sales phrases are `config('website.spam_phrases')`.
- **Mail retries.** `RetriesMail` on a queued notification retries dropped-connection emails (1, 5, 15, 30 min). SMTP 5xx
  refusals are not retried, and SMS/WhatsApp are never sent twice (`RetryOnlyMail`).
- **News** reads published `Blog` rows (`status = 1`); bodies go through `PublicWebsite::richText()`.
- `/sitemap.xml` is generated from the routes and published posts; `public/robots.txt` points at it.

### Item tax, due dates and late fees (shipments created from 1 January 2027)

Rules live in `app/Services/Billing`; staff change rates, the start date and the on/off switches on the "Tax & Late
Fees" page (`BillingSettings`, falling back to `config/billing.php`). Older shipments are never taxed, charged or
reminded automatically.

- **One total.** `ShipmentTotals::compute()` is the only formula: `max(subtotal - discount + insurance + VAT + import
  tax, 0) + late fee`. Never add these up inline.
- **Tax is not income.** `total` includes import tax. Use `revenue` / `revenue_ghs` (virtual columns, total minus tax)
  for income and profit; use `total` for what a customer owes. The tax held is the `LIA-IMPORT-TAX` liability, reduced
  by expenses in the "Import Tax Paid Over" category.
- **Item tax.** `ShipmentTaxService::apply()` taxes each line on `declared_value` (or the item type's typical value).
  Personal effects pay one rate, commercial goods the full build-up. Rates are copied to `shipments.tax_rates` the
  first time, so a rate change never alters an issued invoice. Vehicle duty is an unbilled estimate until staff enter
  `vehicle_tax_billed`. `item_cost` is the shipping charge, not the goods value.
- **Late fee.** `LateFeeService` charges once, after `payment_due_at` (30 days from the first price), on what was owed
  going by each payment's `paid_on`. It is only ever lowered; a waived fee never returns.
- **Jobs** (`routes/console.php`): `app:apply-late-fees`, `app:send-payment-reminders`,
  `app:payment-defaulters-digest`, `app:flag-unsized-products`. All accept `--dry-run`.
- **Item types** (`item_types`) hold size, weight, guide price, typical value and duty. A product uses its own size,
  else its type's. `ProductTypeMatcher` suggests a type from the name and returns null rather than guess at bundles.

### Website tools (`/tools/*`)

Shipping estimator, container fill, duty and size calculators, plus the homepage estimate band. One item list in
`localStorage` follows the visitor (`public/site/js/ship-planner.js`); every figure comes from `POST /tools/estimate`
(`App\Services\Estimator`), never from the browser. Public prices are `item_types.price_usd`; container sizes are in
`config/containers.php`; the menu is `config('website.tools')`.

## Architecture Overview

**Kasabazaar** is a multi-tenant shipping & logistics platform for KASAROSE LOGISTICS / Kasabazaar Limited (Ghana). It manages shipments, fleet, payroll, financials, and a cashbook — served via a Filament admin panel and a REST API consumed by a mobile app.

### Multi-Tenancy: Branch as Tenant

`Branch` is the tenant model. Users belong to multiple branches via a `BelongsToMany` pivot. Every resource (Shipment, Trip, Staff, etc.) is scoped to a branch. The admin panel path is `/admin/{branch_slug}/...`.

`AdminPanelProvider` wires this up — it registers `RegisterBranch` as the tenant registration page and `SyncShieldTenant` middleware keeps Filament Shield permissions in sync per-tenant switch.

### Two Filament Panels

| Panel | Path | Purpose |
|-------|------|---------|
| `admin` | `/admin` | Staff-facing full management UI (multi-tenant by Branch) |
| `client` | `/client` | Client-facing shipment tracking — 4 resources filtered by `ShippingStatus` |

The admin panel uses primary color `#A0043C` (maroon) / info `#003151` (dark blue). Navigation is organized into groups: **Cashbook**, **Fleet Management**, **Finance**, **Payroll**, **Staff Management**, **Messaging**, **Customer Feedback**, **Reports**, **Website**, **Roles & Permissions**.

### REST API (`/api/v1`)

Authentication via Laravel Sanctum bearer tokens. All protected routes use `auth:sanctum`. Resources follow Laravel's `apiResource` pattern with driver-specific routes under `/api/v1/driver/*`.

The API mirrors the admin panel's domain: shipments, clients, invoices, payments, expenses, incomes, cashbook, fleet (vehicles/trips), payroll, and reports.

### Key Domain Models

- **`Shipment`** — Core entity. Uses `HasUuids`. Stores `exchange_rate_at_shipment` (GHS/USD at creation time). Has items, media, messages, container, invoice, payments, expenses.
- **`Trip`** — Groups shipments for a vehicle+driver route. `BelongsToMany` Shipments via `trip_shipments`.
- **`CashbookEntry`** — Main ledger. `booted()` auto-cascades balance recalculation across entries and auto-updates monthly income/expenditure ledger tables on every save.
- **`Branch`** — Tenant root. Nearly every model `BelongsTo Branch`.
- **`User`** — Implements `FilamentUser` + `HasTenants`. Uses Sanctum API tokens + Spatie roles/permissions.

All primary-key models use `HasUuids`. Soft deletes on `Trip` (and some others).

### Financial / Cashbook Module

Seven DB tables: `cashbook_entries`, `cashbook_shipment_details`, `cashbook_income_ledger`, `cashbook_expenditure_ledger`, `cashbook_director_account`, `cashbook_loans`, `cashbook_withholding_tax`.

Enums: `CashbookCostCenter` (21 cases), `IncomeLedgerType`, `ExpenditureLedgerType` (19 cases). The `analysis` column on `cashbook_entries` is auto-filled from `cost_center` via model observer logic in `booted()`.

Filament page: `MonthlyCashbook` at `/admin/{tenant}/monthly-cashbook`.

### Authorization

Filament Shield (wraps Spatie Permissions) manages RBAC. Permissions are prefixed: `view_`, `view_any_`, `create_`, `update_`, `restore_`, `delete_`, `force_delete_` per resource. A `super_admin` role bypasses all gates. 40+ Policy classes provide fine-grained model authorization.

### PDF & Excel Generation

- PDFs (packing slips, invoices, shipping labels, quotations): `barryvdh/laravel-dompdf` + `spatie/laravel-pdf`, generated via web routes like `/packing-slip/{id}`.
- Excel exports: `maatwebsite/excel` via 5 Export classes in `app/Exports/`.

### Exchange Rate

`worksome/exchange` handles USD↔GHS conversion. Rates are synced via `php artisan app:exchange-rate` (scheduled). Shipments snapshot the rate at creation in `exchange_rate_at_shipment`.

### Audit Trail (who did what)

`spatie/laravel-activitylog` v4 with our own layer (added 2026-11-19). Table `activity_log`, model
`App\Models\Activity` — **append-only** (updates/deletes throw) and never pruned.

- **Model changes:** `App\Models\Concerns\Auditable` on ~80 models records created/updated/deleted/restored with
  only the changed fields, old → new. Per model: `$auditLog` (module), `$auditExcept` (derived columns such as
  running balances — required, or one recalculation writes N rows), `$auditMasked` (last 4 shown),
  `$auditRedacted` (tokens, encrypted payout details), `$auditHighRisk` (flags the entry), `auditScope()` (parent,
  so a payment shows in its shipment's History) and `auditLabel()`. A new business model should use the trait.
- **Named events:** call `$model->auditAs('approved', 'Payroll approved', [...props], highRisk)` before saving, so
  the save is recorded as that event instead of a plain "updated". Use `App\Services\Audit\Audit::event()` /
  `::security()` / `::download()` only when no model save happens.
- **Bulk / quiet writes bypass the trail.** `Model::where()->update()`, relation `->delete()`, `saveQuietly()` and
  `withoutEvents()` fire no events. Prefer `->get()->each->update()`, or log a summary with `Audit::event()`.
- **Context** (`App\Services\Audit\AuditContext`): channel (admin/client/investor panel, api, webhook, queue,
  console), IP/agent/URL, branch and impersonator are filled in automatically. Queued jobs carry the user,
  impersonator, branch and batch of the request that queued them (`AuditServiceProvider`). Use
  `AuditContext::as('webhook', 'paystack', fn)` where the route cannot tell, and
  `AuditContext::suppressAuthEvents(fn)` around deliberate login swaps. Migrations are never audited.
- **Sign-ins:** panel and staff-API logins come from `App\Listeners\AuditAuthEvents`. The customer/investor/vendor
  API logins check passwords themselves and call `App\Services\Audit\AuthAudit`. Role/branch changes that use a plain
  relationship sync are diffed by `AccessChangeRecorder`.
- **UI:** Audit & Security → Activity Log (`ActivityLogResource`; permissions `view_any_activity::log` /
  `view_activity::log`), the `AuditHistoryAction` "History" slide-over on record pages, and `shipment_updates.recorded_by`.

### AppServiceProvider Notes

- `Model::unguard()` is called globally — all models are mass-assignable.
- Custom `LoginResponse` binding redirects after Filament login.
- Paystack facade aliased as `Paystack`.

===

<laravel-boost-guidelines>
=== foundation rules ===

# Laravel Boost Guidelines

The Laravel Boost guidelines are specifically curated by Laravel maintainers for this application. These guidelines should be followed closely to enhance the user's satisfaction building Laravel applications.

## Foundational Context
This application is a Laravel application and its main Laravel ecosystems package & versions are below. You are an expert with them all. Ensure you abide by these specific packages & versions.

- php - 8.2.12
- filament/filament (FILAMENT) - v3
- laravel/framework (LARAVEL) - v11
- laravel/prompts (PROMPTS) - v0
- laravel/sanctum (SANCTUM) - v4
- livewire/livewire (LIVEWIRE) - v3
- laravel/mcp (MCP) - v0
- laravel/pint (PINT) - v1
- laravel/sail (SAIL) - v1
- phpunit/phpunit (PHPUNIT) - v11
- tailwindcss (TAILWINDCSS) - v3


## Conventions
- You must follow all existing code conventions used in this application. When creating or editing a file, check sibling files for the correct structure, approach, naming.
- Use descriptive names for variables and methods. For example, `isRegisteredForDiscounts`, not `discount()`.
- Check for existing components to reuse before writing a new one.

## Verification Scripts
- Do not create verification scripts or tinker when tests cover that functionality and prove it works. Unit and feature tests are more important.

## Application Structure & Architecture
- Stick to existing directory structure - don't create new base folders without approval.
- Do not change the application's dependencies without approval.

## Frontend Bundling
- If the user doesn't see a frontend change reflected in the UI, it could mean they need to run `npm run build`, `npm run dev`, or `composer run dev`. Ask them.

## Replies
- Be concise in your explanations - focus on what's important rather than explaining obvious details.

## Documentation Files
- You must only create documentation files if explicitly requested by the user.


=== boost rules ===

## Laravel Boost
- Laravel Boost is an MCP server that comes with powerful tools designed specifically for this application. Use them.

## Artisan
- Use the `list-artisan-commands` tool when you need to call an Artisan command to double check the available parameters.

## URLs
- Whenever you share a project URL with the user you should use the `get-absolute-url` tool to ensure you're using the correct scheme, domain / IP, and port.

## Tinker / Debugging
- You should use the `tinker` tool when you need to execute PHP to debug code or query Eloquent models directly.
- Use the `database-query` tool when you only need to read from the database.

## Reading Browser Logs With the `browser-logs` Tool
- You can read browser logs, errors, and exceptions using the `browser-logs` tool from Boost.
- Only recent browser logs will be useful - ignore old logs.

## Searching Documentation (Critically Important)
- Boost comes with a powerful `search-docs` tool you should use before any other approaches. This tool automatically passes a list of installed packages and their versions to the remote Boost API, so it returns only version-specific documentation specific for the user's circumstance. You should pass an array of packages to filter on if you know you need docs for particular packages.
- The 'search-docs' tool is perfect for all Laravel related packages, including Laravel, Inertia, Livewire, Filament, Tailwind, Pest, Nova, Nightwatch, etc.
- You must use this tool to search for Laravel-ecosystem documentation before falling back to other approaches.
- Search the documentation before making code changes to ensure we are taking the correct approach.
- Use multiple, broad, simple, topic based queries to start. For example: `['rate limiting', 'routing rate limiting', 'routing']`.
- Do not add package names to queries - package information is already shared. For example, use `test resource table`, not `filament 4 test resource table`.

### Available Search Syntax
- You can and should pass multiple queries at once. The most relevant results will be returned first.

1. Simple Word Searches with auto-stemming - query=authentication - finds 'authenticate' and 'auth'
2. Multiple Words (AND Logic) - query=rate limit - finds knowledge containing both "rate" AND "limit"
3. Quoted Phrases (Exact Position) - query="infinite scroll" - Words must be adjacent and in that order
4. Mixed Queries - query=middleware "rate limit" - "middleware" AND exact phrase "rate limit"
5. Multiple Queries - queries=["authentication", "middleware"] - ANY of these terms


=== php rules ===

## PHP

- Always use curly braces for control structures, even if it has one line.

### Constructors
- Use PHP 8 constructor property promotion in `__construct()`.
    - <code-snippet>public function __construct(public GitHub $github) { }</code-snippet>
- Do not allow empty `__construct()` methods with zero parameters.

### Type Declarations
- Always use explicit return type declarations for methods and functions.
- Use appropriate PHP type hints for method parameters.

<code-snippet name="Explicit Return Types and Method Params" lang="php">
protected function isAccessible(User $user, ?string $path = null): bool
{
    ...
}
</code-snippet>

## Comments
- Prefer PHPDoc blocks over comments. Never use comments within the code itself unless there is something _very_ complex going on.

## PHPDoc Blocks
- Add useful array shape type definitions for arrays when appropriate.

## Enums
- Typically, keys in an Enum should be TitleCase. For example: `FavoritePerson`, `BestLake`, `Monthly`.


=== filament/core rules ===

## Filament
- Filament is used by this application, check how and where to follow existing application conventions.
- Filament is a Server-Driven UI (SDUI) framework for Laravel. It allows developers to define user interfaces in PHP using structured configuration objects. It is built on top of Livewire, Alpine.js, and Tailwind CSS.
- You can use the `search-docs` tool to get information from the official Filament documentation when needed. This is very useful for Artisan command arguments, specific code examples, testing functionality, relationship management, and ensuring you're following idiomatic practices.
- Utilize static `make()` methods for consistent component initialization.

### Artisan
- You must use the Filament specific Artisan commands to create new files or components for Filament. You can find these with the `list-artisan-commands` tool, or with `php artisan` and the `--help` option.
- Inspect the required options, always pass `--no-interaction`, and valid arguments for other options when applicable.

### Filament's Core Features
- Actions: Handle doing something within the application, often with a button or link. Actions encapsulate the UI, the interactive modal window, and the logic that should be executed when the modal window is submitted. They can be used anywhere in the UI and are commonly used to perform one-time actions like deleting a record, sending an email, or updating data in the database based on modal form input.
- Forms: Dynamic forms rendered within other features, such as resources, action modals, table filters, and more.
- Infolists: Read-only lists of data.
- Notifications: Flash notifications displayed to users within the application.
- Panels: The top-level container in Filament that can include all other features like pages, resources, forms, tables, notifications, actions, infolists, and widgets.
- Resources: Static classes that are used to build CRUD interfaces for Eloquent models. Typically live in `app/Filament/Resources`.
- Schemas: Represent components that define the structure and behavior of the UI, such as forms, tables, or lists.
- Tables: Interactive tables with filtering, sorting, pagination, and more.
- Widgets: Small component included within dashboards, often used for displaying data in charts, tables, or as a stat.

### Relationships
- Determine if you can use the `relationship()` method on form components when you need `options` for a select, checkbox, repeater, or when building a `Fieldset`:

<code-snippet name="Relationship example for Form Select" lang="php">
Forms\Components\Select::make('user_id')
    ->label('Author')
    ->relationship('author')
    ->required(),
</code-snippet>


## Testing
- It's important to test Filament functionality for user satisfaction.
- Ensure that you are authenticated to access the application within the test.
- Filament uses Livewire, so start assertions with `livewire()` or `Livewire::test()`.

### Example Tests

<code-snippet name="Filament Table Test" lang="php">
    livewire(ListUsers::class)
        ->assertCanSeeTableRecords($users)
        ->searchTable($users->first()->name)
        ->assertCanSeeTableRecords($users->take(1))
        ->assertCanNotSeeTableRecords($users->skip(1))
        ->searchTable($users->last()->email)
        ->assertCanSeeTableRecords($users->take(-1))
        ->assertCanNotSeeTableRecords($users->take($users->count() - 1));
</code-snippet>

<code-snippet name="Filament Create Resource Test" lang="php">
    livewire(CreateUser::class)
        ->fillForm([
            'name' => 'Howdy',
            'email' => 'howdy@example.com',
        ])
        ->call('create')
        ->assertNotified()
        ->assertRedirect();

    assertDatabaseHas(User::class, [
        'name' => 'Howdy',
        'email' => 'howdy@example.com',
    ]);
</code-snippet>

<code-snippet name="Testing Multiple Panels (setup())" lang="php">
    use Filament\Facades\Filament;

    Filament::setCurrentPanel('app');
</code-snippet>

<code-snippet name="Calling an Action in a Test" lang="php">
    livewire(EditInvoice::class, [
        'invoice' => $invoice,
    ])->callAction('send');

    expect($invoice->refresh())->isSent()->toBeTrue();
</code-snippet>


=== filament/v3 rules ===

## Filament 3

## Version 3 Changes To Focus On
- Resources are located in `app/Filament/Resources/` directory.
- Resource pages (List, Create, Edit) are auto-generated within the resource's directory - e.g., `app/Filament/Resources/PostResource/Pages/`.
- Forms use the `Forms\Components` namespace for form fields.
- Tables use the `Tables\Columns` namespace for table columns.
- A new `Filament\Forms\Components\RichEditor` component is available.
- Form and table schemas now use fluent method chaining.
- Added `php artisan filament:optimize` command for production optimization.
- Requires implementing `FilamentUser` contract for production access control.


=== laravel/core rules ===

## Do Things the Laravel Way

- Use `php artisan make:` commands to create new files (i.e. migrations, controllers, models, etc.). You can list available Artisan commands using the `list-artisan-commands` tool.
- If you're creating a generic PHP class, use `artisan make:class`.
- Pass `--no-interaction` to all Artisan commands to ensure they work without user input. You should also pass the correct `--options` to ensure correct behavior.

### Database
- Always use proper Eloquent relationship methods with return type hints. Prefer relationship methods over raw queries or manual joins.
- Use Eloquent models and relationships before suggesting raw database queries
- Avoid `DB::`; prefer `Model::query()`. Generate code that leverages Laravel's ORM capabilities rather than bypassing them.
- Generate code that prevents N+1 query problems by using eager loading.
- Use Laravel's query builder for very complex database operations.

### Model Creation
- When creating new models, create useful factories and seeders for them too. Ask the user if they need any other things, using `list-artisan-commands` to check the available options to `php artisan make:model`.

### APIs & Eloquent Resources
- For APIs, default to using Eloquent API Resources and API versioning unless existing API routes do not, then you should follow existing application convention.

### Controllers & Validation
- Always create Form Request classes for validation rather than inline validation in controllers. Include both validation rules and custom error messages.
- Check sibling Form Requests to see if the application uses array or string based validation rules.

### Queues
- Use queued jobs for time-consuming operations with the `ShouldQueue` interface.

### Authentication & Authorization
- Use Laravel's built-in authentication and authorization features (gates, policies, Sanctum, etc.).

### URL Generation
- When generating links to other pages, prefer named routes and the `route()` function.

### Configuration
- Use environment variables only in configuration files - never use the `env()` function directly outside of config files. Always use `config('app.name')`, not `env('APP_NAME')`.

### Testing
- When creating models for tests, use the factories for the models. Check if the factory has custom states that can be used before manually setting up the model.
- Faker: Use methods such as `$this->faker->word()` or `fake()->randomDigit()`. Follow existing conventions whether to use `$this->faker` or `fake()`.
- When creating tests, make use of `php artisan make:test [options] <name>` to create a feature test, and pass `--unit` to create a unit test. Most tests should be feature tests.

### Vite Error
- If you receive an "Illuminate\Foundation\ViteException: Unable to locate file in Vite manifest" error, you can run `npm run build` or ask the user to run `npm run dev` or `composer run dev`.


=== laravel/v11 rules ===

## Laravel 11

- Use the `search-docs` tool to get version specific documentation.
- Laravel 11 brought a new streamlined file structure which this project now uses.

### Laravel 11 Structure
- No middleware files in `app/Http/Middleware/`.
- `bootstrap/app.php` is the file to register middleware, exceptions, and routing files.
- `bootstrap/providers.php` contains application specific service providers.
- **No app\Console\Kernel.php** - use `bootstrap/app.php` or `routes/console.php` for console configuration.
- **Commands auto-register** - files in `app/Console/Commands/` are automatically available and do not require manual registration.

### Database
- When modifying a column, the migration must include all of the attributes that were previously defined on the column. Otherwise, they will be dropped and lost.
- Laravel 11 allows limiting eagerly loaded records natively, without external packages: `$query->latest()->limit(10);`.

### Models
- Casts can and likely should be set in a `casts()` method on a model rather than the `$casts` property. Follow existing conventions from other models.

### New Artisan Commands
- List Artisan commands using Boost's MCP tool, if available. New commands available in Laravel 11:
    - `php artisan make:enum`
    - `php artisan make:class`
    - `php artisan make:interface`


=== livewire/core rules ===

## Livewire Core
- Use the `search-docs` tool to find exact version specific documentation for how to write Livewire & Livewire tests.
- Use the `php artisan make:livewire [Posts\\CreatePost]` artisan command to create new components
- State should live on the server, with the UI reflecting it.
- All Livewire requests hit the Laravel backend, they're like regular HTTP requests. Always validate form data, and run authorization checks in Livewire actions.

## Livewire Best Practices
- Livewire components require a single root element.
- Use `wire:loading` and `wire:dirty` for delightful loading states.
- Add `wire:key` in loops:

    ```blade
    @foreach ($items as $item)
        <div wire:key="item-{{ $item->id }}">
            {{ $item->name }}
        </div>
    @endforeach
    ```

- Prefer lifecycle hooks like `mount()`, `updatedFoo()` for initialization and reactive side effects:

<code-snippet name="Lifecycle hook examples" lang="php">
    public function mount(User $user) { $this->user = $user; }
    public function updatedSearch() { $this->resetPage(); }
</code-snippet>


## Testing Livewire

<code-snippet name="Example Livewire component test" lang="php">
    Livewire::test(Counter::class)
        ->assertSet('count', 0)
        ->call('increment')
        ->assertSet('count', 1)
        ->assertSee(1)
        ->assertStatus(200);
</code-snippet>


    <code-snippet name="Testing a Livewire component exists within a page" lang="php">
        $this->get('/posts/create')
        ->assertSeeLivewire(CreatePost::class);
    </code-snippet>


=== livewire/v3 rules ===

## Livewire 3

### Key Changes From Livewire 2
- These things changed in Livewire 2, but may not have been updated in this application. Verify this application's setup to ensure you conform with application conventions.
    - Use `wire:model.live` for real-time updates, `wire:model` is now deferred by default.
    - Components now use the `App\Livewire` namespace (not `App\Http\Livewire`).
    - Use `$this->dispatch()` to dispatch events (not `emit` or `dispatchBrowserEvent`).
    - Use the `components.layouts.app` view as the typical layout path (not `layouts.app`).

### New Directives
- `wire:show`, `wire:transition`, `wire:cloak`, `wire:offline`, `wire:target` are available for use. Use the documentation to find usage examples.

### Alpine
- Alpine is now included with Livewire, don't manually include Alpine.js.
- Plugins included with Alpine: persist, intersect, collapse, and focus.

### Lifecycle Hooks
- You can listen for `livewire:init` to hook into Livewire initialization, and `fail.status === 419` for the page expiring:

<code-snippet name="livewire:load example" lang="js">
document.addEventListener('livewire:init', function () {
    Livewire.hook('request', ({ fail }) => {
        if (fail && fail.status === 419) {
            alert('Your session expired');
        }
    });

    Livewire.hook('message.failed', (message, component) => {
        console.error(message);
    });
});
</code-snippet>


=== pint/core rules ===

## Laravel Pint Code Formatter

- You must run `vendor/bin/pint --dirty` before finalizing changes to ensure your code matches the project's expected style.
- Do not run `vendor/bin/pint --test`, simply run `vendor/bin/pint` to fix any formatting issues.


=== phpunit/core rules ===

## PHPUnit Core

- This application uses PHPUnit for testing. All tests must be written as PHPUnit classes. Use `php artisan make:test --phpunit <name>` to create a new test.
- If you see a test using "Pest", convert it to PHPUnit.
- Every time a test has been updated, run that singular test.
- When the tests relating to your feature are passing, ask the user if they would like to also run the entire test suite to make sure everything is still passing.
- Tests should test all of the happy paths, failure paths, and weird paths.
- You must not remove any tests or test files from the tests directory without approval. These are not temporary or helper files, these are core to the application.

### Running Tests
- Run the minimal number of tests, using an appropriate filter, before finalizing.
- To run all tests: `php artisan test`.
- To run all tests in a file: `php artisan test tests/Feature/ExampleTest.php`.
- To filter on a particular test name: `php artisan test --filter=testName` (recommended after making a change to a related file).


=== tailwindcss/core rules ===

## Tailwind Core

- Use Tailwind CSS classes to style HTML, check and use existing tailwind conventions within the project before writing your own.
- Offer to extract repeated patterns into components that match the project's conventions (i.e. Blade, JSX, Vue, etc..)
- Think through class placement, order, priority, and defaults - remove redundant classes, add classes to parent or child carefully to limit repetition, group elements logically
- You can use the `search-docs` tool to get exact examples from the official documentation when needed.

### Spacing
- When listing items, use gap utilities for spacing, don't use margins.

    <code-snippet name="Valid Flex Gap Spacing Example" lang="html">
        <div class="flex gap-8">
            <div>Superior</div>
            <div>Michigan</div>
            <div>Erie</div>
        </div>
    </code-snippet>


### Dark Mode
- If existing pages and components support dark mode, new pages and components must support dark mode in a similar way, typically using `dark:`.


=== tailwindcss/v3 rules ===

## Tailwind 3

- Always use Tailwind CSS v3 - verify you're using only classes supported by this version.
</laravel-boost-guidelines>