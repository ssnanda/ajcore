# Telephony Management M001: build plan (Zoom Phone)

Written 2026-12-05. Requirements: [telephony-management.md](telephony-management.md).
Status: plan only, no code yet. Item numbers are stable; do not renumber.

## Principles

- **Probe, don't assume.** On connect and on every sync, record which Zoom endpoints and
  scopes answer (200, 403, 404). Each screen and action is enabled from that record.
  Anything the account cannot do shows as *Zoom portal only*, with a link to the stable
  admin entry point and on-screen navigation steps (no guessed deep links) plus a manual
  task to tick off. Nothing reports success unless Zoom confirmed it.
- **Three cost states**: `actual` (from an invoice line), `estimate` (contract price ×
  quantity) and `unknown`. Shared or unallocated charges stay as their own line and are
  never spread across numbers.
- **Every write is audited**: who, when, resource, before/after, Zoom response. The UI
  re-reads the resource from Zoom after the write.
- **One generic resource table** keyed by `kind`, so M005–M009 providers add kinds
  without schema changes.
- Custom tables only (no wp_posts), normal AUTO_INCREMENT, no explicit IDs. Invoice
  originals go through the existing storage service (`aj_storage_objects`).

## Decisions (2026-12-05)

1. **Data location: the shared portal DB.** All `aj_tel_*` tables are created through
   `ajcore_get_portal_db()`, the same connection the portal tables use. It falls back to
   the local `$wpdb`. Every site on that DB sees one inventory.
   - **Owner site.** Credentials are encrypted with each site's own key
     (`ajcore_settings_encryption_key`, a per-site option), so another site cannot decrypt
     them. `aj_tel_accounts` therefore records an `owner_site` (home URL). Only that site
     holds the Zoom credentials, runs the sync, and sends changes to Zoom. Other sites on
     the same DB show the data read-only, with "Manage on <owner site>".
   - **Sync lock.** A lock row in the shared DB, with an expiry, stops two sites from
     syncing the same account at once.
2. **Zoom: one account, about 25 users, connected through the super admin.** M001 supports
   a single account and does not build a multi-account UI. The schema stays multi-account
   so later providers fit. It is probably a direct account, so subscriptions and invoices
   are expected to come in by PDF/CSV import or manual entry. The probe still tries the
   plan and billing endpoints and enables API retrieval if they answer.
3. **Numbers are kept until deleted by hand.** The default disposition is *retain*, with
   no expiry and no automatic release. Releasing a number back to Zoom happens only when
   someone explicitly deletes it. That action is marked irreversible and asks for
   confirmation. *Quarantine* is still available as a manual hold that does not expire.
4. **Lease trigger: off by default** (not yet confirmed). When turned on, it creates a
   case that needs approval and never runs actions unattended.

## Zoom integration (AJCore)

- Auth: one Server-to-Server OAuth app, created under the super admin (account ID, client
  ID, client secret). It is stored with the owner site's AJCore settings encryption
  (`ajenc2:`). The token is cached in a transient until it expires.
- Coverage to probe (Phone API, `/v2/phone/...`): account settings, sites, users and
  their settings, numbers, calling plans, devices (including reboot), common areas,
  provisioning and setting templates, auto receptionists and IVR, call queues, shared
  line groups, blocked list, emergency addresses and locations, call history. Also
  `/v2/users` for identity and `/v2/accounts/{id}/plans` and billing for subscriptions
  and invoices, where allowed.
- Rate limits: honour `Retry-After`, page with `next_page_token`, and keep a per-account
  request budget in the sync run.
- Sync: an hourly WP-Cron job plus *Sync now*. Changes are detected by comparing a hash
  per resource. Resources missing from Zoom get `removed_at` and are never deleted.
  Webhooks come in M002.

## Data model (AJCore)

| Table | Purpose |
|---|---|
| `aj_tel_accounts` | provider, label, external account id, owner site (credentials stay in that site's encrypted settings), sync lock, status, `capabilities` JSON (probe result), last sync, last success, last error |
| `aj_tel_resources` | account, `kind` (user, number, device, common_area, site, call_queue, auto_receptionist, shared_line_group, calling_plan, license, add_on, template), external id, display name, number/extension, status, parent, `data` JSON, hash, first/last seen, removed_at |
| `aj_tel_sync_runs` | account, start/finish, status, counts, errors |
| `aj_tel_changes` | audit of every write: user, resource, action, before/after, result, Zoom response |
| `aj_tel_subscriptions` | account, product category, plan, purchased qty, unit price, interval, renewal date, commitment end, status, source, as_of (history kept by row) |
| `aj_tel_billing_docs` | account, source (api/pdf/csv/manual), invoice no (unique per account), period, issue date, totals, tax, fees, paid status, storage object, content hash (dedup) |
| `aj_tel_billing_lines` | doc, product category, line type (license, number, device_rental, add_on, metered, international, messaging, tax, regulatory_fee, credit, discount, proration, one_time), qty, unit price, amount, service period, optional resource match |
| `aj_tel_assignments` | resource, assignee type (customer, internal, shared), customer id, `scope` JSON for extensions (RA: suite, lease service), start date, end date, note. Effective-dated, never overwritten |
| `aj_tel_offboard_cases` | customer, scope, trigger (manual, lease), status, scheduled for, approval (who, when), created by |
| `aj_tel_offboard_actions` | case, resource, action, number disposition (retain, quarantine until, transfer, release), reversible flag, effect flags (stops service, frees entitlement, reduces bill), status (pending, done, failed, manual_pending, skipped), Zoom response, billing effective date, verifying invoice |

Tables live in the shared portal DB (`ajcore_get_portal_db()`). They are created with the
self-ensuring `CREATE TABLE IF NOT EXISTS` and column-check pattern used in
`class-ajcore-mail-pipelines.php`.

## Extension hooks (AJCore → AJCore-RA)

The extension API goes up by one, with a note in `class-ajcore-extensions.php`:

- `ajcore_telephony_assignment_scopes`: RA adds suite and lease pickers, and labels for
  `scope`.
- `ajcore_telephony_offboarding_candidates`: RA returns leases ending within N days or
  already ended whose customer has active assignments.
- `ajcore_telephony_offboarding_guard`: RA rechecks the lease (renewed, extended,
  cancelled) right before scheduled actions run, and can block or defer them.
- `ajcore_telephony_resource_in_use`: RA flags resources tied to another active lease,
  so they are never offboarded with this one.

## REST (AJCore namespace, `can_manage_ops`)

`/ops/telephony/accounts` (CRUD, test, probe, sync), `/ops/telephony/resources`
(list/search/detail, filters: account, kind, status, assignee, site), `/ops/telephony/
resources/{id}/actions` (capability-gated writes), `/ops/telephony/billing/*`
(subscriptions, invoices, import, lines), `/ops/telephony/assignments`,
`/ops/telephony/offboarding/*` (cases, actions, approve, run, mark manual done),
`/ops/telephony/dashboard`. All of these are added to the `/docs` endpoint catalog.
`telephony` is added to the features `modules` list once an account exists.

## AJOps screens (`telephony` module)

Dashboard · Numbers · Users and extensions · Devices · Routing (auto receptionists, call
queues, shared line groups) · Settings (account and site) · Billing (subscriptions,
invoices, import, savings) · Offboarding · Accounts (connect, capabilities, sync log).
Each customer record gets a Telephony card: services, status, assignment dates, and costs
labelled actual, estimate or unknown. There is also a global search by tenant, suite,
number, extension, user and device. Screens are dense tables with inline filters (admin UI
rules).

## Checklist

Status 2026-12-05: items 2–12 are code complete and untested; they wait for the first live test against the Zoom account.

1. [x] Answer the open questions (decisions above)
2. [x] AJCore: tables, account storage, Zoom S2S auth, capability probe, connection test (built, untested)
3. [x] AJCore: sync engine (hourly job, Sync now, run log, removed_at, rate limiting) (built, untested)
4. [x] AJOps: Accounts screen (Settings, Telephony) and inventory screens with search (built, untested)
5. [x] Writes for users, numbers, devices, routing memberships and call handling, with audit, re-read after each write and portal-only fallbacks (built, untested)
6. [x] Subscriptions, invoice import (PDF/CSV/manual, dedup), billing API when probed (built, untested)
7. [x] Cost model: purchased/assigned/unused, monthly/annual, price changes, renewals, savings (built, untested)
8. [x] Effective-dated assignments, customer Telephony card, undesignated report (built, untested)
9. [x] AJCore-RA: lease scopes, candidates, guard, in-use check (built, untested)
10. [x] Offboarding cases, dispositions, effect flags, manual steps, bill-reduction verification, reminders, lease trigger (built, untested)
11. [x] AJOps: operational dashboard with filters (built, untested)
12. [x] Extension API 28 note, endpoint catalog, docs

## Implementation map

| Piece | Location |
|---|---|
| Schema, settings, helpers | `ajcore/modules/telephony/class-ajcore-telephony-store.php` |
| Zoom client, probe, action catalog | `…/class-ajcore-telephony-zoom.php` |
| Sync, hourly and daily jobs | `…/class-ajcore-telephony-sync.php` |
| Billing and cost model | `…/class-ajcore-telephony-billing.php` |
| Offboarding | `…/class-ajcore-telephony-offboarding.php` |
| REST `/ops/telephony/*` | `…/class-ajcore-telephony-api.php` |
| Lease side | `ajcore-ra/includes/class-ra-telephony.php` (uses `AJCore_RA_Suite_Sync::lease_rows()`) |
| AJOps | `src/app/(app)/telephony/*`, `src/components/telephony/*`, `src/app/api/telephony/[...path]`, Settings, Telephony tab, customer card |

## Zoom endpoints to confirm on first test

The probe confirms the read endpoints. These write paths and response keys are written from Zoom's API reference and
have not been exercised yet. If one fails, Zoom's message appears on the step and in the change log. The fix goes in
`AJCore_Telephony_Zoom::build()` or `AJCore_Telephony_Sync::kinds()`.

- `PATCH /phone/users/{id}/settings` and `PATCH /phone/extension/{extensionId}/call_handling/settings/{type}`
- Device extension assign/unassign: `POST /phone/devices/{id}/extensions`, `DELETE …/extensions/{extensionId}`. The unassign uses the assignee id from the device list as the extension id.
- List keys: `common_areas`, `setting_templates`/`templates`, `provision_templates`, and `call_logs` for call history
- Billing API: `/accounts/me/plans` and `/accounts/me/billing/invoices` (expected to be unavailable on a direct account)
- Number release and port-out are manual Zoom-portal steps by design; no API call is made.
- Add device: `POST /phone/devices` with `mac_address` (12 hex, no separators), `display_name`, `type` (brand), optional `model`, `provision_template_id`, `assigned_to` (extension id). Remove device: `DELETE /phone/devices/{id}`.
- Device online status comes from `status` (online / offline) in the device list; Devices → Refresh status re-reads only the device lists.

### Notes from the first sync (2026-12-05)

- A 429 during the probe no longer records the capability as unavailable: the previous result is kept and flagged `rate_limited` (billing API).
- Each calling-plan license includes one number, taken to be the holder's first listed number. The rest show as extra numbers (Billing → Licenses and numbers). Price them with a `numbers` subscription.
