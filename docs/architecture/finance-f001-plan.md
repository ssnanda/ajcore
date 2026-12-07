# Finance F001: plain Plaid integration (pending list)

Requirements and placement: [finance-banking.md](finance-banking.md). Status: F001 items 1–10 code complete 2026-12-06, untested.
No wp-admin screens: AJCore holds the engine and API, AJOps holds every screen (user's rule).

Order of work: link one bank or the AmEx card, see its accounts and transactions, then map accounts to entities (F002).
Everything else comes later, driven by the 2026 tax preparation.

## Pending list

F001: Plaid basics
1. [x] Settings: Plaid client ID, secret (encrypted, first 5 characters shown), environment (sandbox / production), history days, hourly sync, optional OAuth redirect URI, webhook URL. AJOps Settings → Finance tab with linked setup steps. (No wp-admin page.)
2. [x] Schema in the shared portal DB: `aj_fin_items` (institution connection), `aj_fin_accounts`, `aj_fin_transactions`, `aj_fin_sync_runs`, `aj_fin_changes` (audit). Created with CREATE TABLE IF NOT EXISTS, as Telephony does.
3. [x] Link flow: AJCore creates a link token (products: transactions; 730 days requested; webhook URL) → Plaid Link opens in AJOps → the public token is exchanged on AJCore → item, institution and accounts stored. Access token encrypted.
4. [x] Accounts and balances from Plaid's account list (balances as Plaid last saw them; no paid real-time balance call).
5. [x] Transaction sync with Plaid's cursor endpoint: added / modified / removed, paged and resumable across cron ticks. Unique on provider transaction ID; a posted row replaces its pending row (pending transaction ID). Removed rows are flagged, never deleted. Raw Plaid data kept on each row.
6. [x] Hourly cron, Sync now (one item or all), sync history (counts, errors).
7. [x] Webhook: a nudge only (it triggers a sync; no data is trusted from it). Item status from Plaid errors and webhooks: ok, login required, expiring, error.
8. [x] Reconnect: Plaid Link in update mode for an item that needs login.
9. [x] Remove institution: removes the item at Plaid and stops syncing. Accounts and transactions stay.
10. [x] AJOps `finance` module: Accounts page (institutions, accounts, balances, status, last sync, Link / Reconnect / Sync now / Remove) and a plain Transactions list (date, account, merchant, description, amount, pending, Plaid category) with header sort and filter.

F002: mapping (after the first bank is linked)
11. [ ] Entity list: companies/LLCs, properties (RA filter), HOAs, projects, personal, customers (AJCore).
12. [ ] Default entity per account (e.g. AmEx → company X); per-transaction override comes in Phase 2.

F003: file imports
13. [ ] CSV (column mapping saved per account), OFX / QFX / QBO parsing.
14. [ ] Dedupe against Plaid rows (same account, date, amount, description fingerprint) with a review list for near matches.

Later (from finance-banking.md, picked up as the 2026 taxes need them)
15. [ ] Phase 2: categories, tags, notes, receipts, splits, transfers/card payments, review queues, history.
16. [ ] Phase 3: billable expenses → invoices.
17. [ ] Phase 4: rules and suggestions.
18. [ ] Phase 5: reports, tax mappings, Schedule E/C, exports, tax package.
19. [x] SimpleFIN Bridge as a second provider, built 2026-12-06, untested. Labelled paid ($1.50/month or $15/year) with a link to its site; Setup Token claim; syncs every 6 hours; 90-day windows filled back to 730 days; pending settled once posted. Was: Maybe later: SimpleFIN Bridge as a second provider (personal-use, read-only; up to 25 institutions and 25 apps for $1.50/month or $15/year plus tax, per its signup page 2026-12-06) if more than Plaid's 10 free Trial connections are needed.

## Notes

- Pending (2026-12-06): pending charges are imported and settled when posted (Plaid: pending_transaction_id + removed list; SimpleFIN: same id updated, or flagged pending_gone when no longer returned; the recent window reaches back to the oldest open pending row). Lists and totals show posted only unless Include pending is ticked.

- Plaid sign convention: positive = money out. Stored as Plaid sends it plus a normalized signed amount (inflow positive).
- 730 days is fixed per item at link time. An item linked with less history needs a re-link to get more.
- Plaid plan (2026-12-06): free Trial plan, Transactions only, 10 Production Items (one Item = one bank login, may hold several accounts). No paid production application submitted. Beyond 10: Pay As You Go, billed per connected account per month (rate shown in the Plaid Dashboard), or SimpleFIN (item 19), or file imports (F003).

## Implementation map (F001)

- AJCore `modules/finance/`: `class-ajcore-finance-store.php` (settings, schema, rows), `class-ajcore-finance-plaid.php`
  (API client), `class-ajcore-finance-sync.php` (link, exchange, accounts, transaction sync, cron, webhook),
  `class-ajcore-finance-api.php` (REST `/ops/finance/*`, public `/finance/plaid-webhook?k=`), `bootstrap.php`.
  Loaded from `ajcore.php` after telephony.
- AJOps: `/finance` (Accounts) and `/finance/transactions`; components in `src/components/finance/`; proxy
  `src/app/api/finance/[...path]`; `lib/finance/`; Settings → Finance; sidebar Work → Finance (module `finance`).
  Plaid Link loads from cdn.plaid.com at click time (no npm package). Shared `src/components/ui/SortTable.tsx`.

## To confirm on first test

- Sandbox first: Settings → Finance → Sandbox keys → Link account → test bank (user_good / pass_good).
- Production: whether the free self-use account has Production access for Transactions.
- OAuth banks (e.g. Chase): Link should handle them in a popup on desktop. If one demands a redirect URI, set it in
  Settings → Finance and in the Plaid Dashboard.

### Link account selection (2026-12-06)

- Settings → Finance → step 4: account types offered in Plaid Link (`account_types`, default bank + credit; sent as `account_filters`; all four = no filter) and "Name shown in Plaid" (`link_name`, blank = site name → `client_name`).
- Reconnect uses update mode with `update.account_selection_enabled`, so accounts can be added or dropped on an existing item.
- Per-account checkboxes in Link depend on the Plaid Dashboard setting Customization → Link → Account Select = "Enabled for multiple accounts". Production consent text may show the Dashboard company/application profile name rather than `client_name`.
- Save and Test are separate: Test checks the saved keys only.

### Transaction review (2026-12-06, schema 3) — built, untested

- [x] 20. Remove & purge an account (`accounts.excluded_at`; transactions deleted; sync skips it; Restore re-reads history)
- [x] 21. Our own category / memo / kind on transactions (`/transactions/update`, bulk); carried from pending to posted (Plaid)
- [x] 22. Finance page: dashboard tiles, top expense categories, by-month bars; expenses only by default; debits red, credits blue
- [x] 23. Transaction side panel with Save & next, "apply to similar", bulk category / type, CSV export
- [x] 24. Category rules (schema 5, `aj_fin_rules`): description contains → category / type; applied on save and after each sync; never overwrite a staff category. Edited in Settings → Finance or from a transaction ("Always use this category…")
- [ ] 25. Receipts / attachments on a transaction; split one transaction across categories
- Two-way sync is not possible: Plaid and SimpleFIN are read-only; bank-side memos are not exposed either.

### Entities (2026-12-06, schema 4) — built, untested

- [x] 26. Entities (businesses) entered in Settings → Finance, stored in `aj_fin_entities` (shared portal DB; names are data, never code). EIN last 4 only.
- [x] 27. `accounts.entity_id`; Finance page entity filter, "By entity" totals, entity column.
- [ ] 28. Expense report per entity and period (category totals, Schedule E layout, CSV/PDF).
- [x] 29. Statement import for accounts Plaid / SimpleFIN cannot reach (e.g. store-brand commercial cards): provider `import` item + account, browser-side .xlsx/.csv reader with column matching and preview, re-imports skip existing rows (bank reference, else date|description|amount + position among identical rows). Never synced. Untested.
