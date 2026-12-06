# Finance & Banking

Status: requirements recorded 2026-12-06. Work starts with F001 (plain Plaid integration); see
[finance-f001-plan.md](finance-f001-plan.md) for the pending list.

## Goal

Build our own finance capabilities step by step, driven by real needs, instead of adopting an accounting platform.
The first practical milestone is preparing the 2026 taxes with this system. Each later tax year should need less
manual work, until most reports and the tax package come out with one click.

Plaid is only a data acquisition provider. Storage, classification, entity relationships, billing, automation and
reporting stay in our ecosystem, and other banking data providers can be added later.

## Placement (decided 2026-12-06)

Same split as Telephony:

| Piece | Where | Why |
|---|---|---|
| Engine: providers (Plaid, file import), institutions, accounts, transactions, sync, categories, rules, reports | AJCore module `modules/finance/`, off by default | Generic; nothing in it is specific to our businesses |
| Our entities: rental properties, leases, Rentec expense posting, Purchases orders | AJCore-RA, through `ajcore_finance_*` filters | RA already owns Rentec, leases and Purchases |
| HOAs, companies/LLCs, projects, personal | Local entity list in the finance module first; AJCore-HOA can add a filter later | AJCore-HOA runs on a different site |
| Customers, invoices | AJCore (existing customers and Stripe invoicing) | Already there |
| UI | AJOps `finance` module (Accounts, Transactions, Imports, Rules, Reports), proxied like Telephony | AJOps is the staff UI |

Data store: **shared portal DB** (`aj_fin_*` tables), the user's choice. Every site that shares that database can read
the transaction rows. Plaid access tokens and the Plaid secret are encrypted with the owner site's key (ajenc2), so
other sites cannot use them. Only the owner site (the one holding the credentials) talks to Plaid, as in Telephony.

## Requirements by phase

### Phase 1: Banking integration
- Plaid with our own developer credentials (self-use, free developer account; check the environment in the Plaid dashboard).
- Many institutions, bank accounts and credit cards (checking, savings, credit). The user links one bank or card at a time and then maps it.
- Request 730 days of history (institution permitting). Plaid only accepts this when an institution is linked; it cannot be raised later without re-linking.
- Import everything available for 2026 first.
- Automatic sync of new and changed transactions; manual sync.
- Balances, connection status, sync history.
- Reconnect a disconnected institution (Plaid update mode).
- No duplicate transactions.
- CSV, OFX, QFX and QBO import for missing history.
- Transactions kept independently of Plaid (a removed Plaid item or transaction never deletes our rows).

### Phase 2: Transaction management
Dashboard; search, filter, sort, bulk edit. Income/expense categories with subcategories, labels/tags, notes, receipts.
Splits across categories, businesses or properties. Assign to companies/LLCs, rental properties, HOAs, customers,
projects, personal. Detect internal transfers and card payments (no double counting). Uncategorized/unreviewed
queues. Classification history.

### Phase 3: Third-party billing
Billable/reimbursable flags; link to customer, property, HOA or other party. Several expenses into one invoice through
existing invoicing; markups and admin fees. Track unbilled, billed, reimbursed and outstanding. Keep the link from
bank transaction to invoice.

### Phase 4: Automation
Reusable rules with several conditions (merchant, description, account, amount, type, past classifications) that set
category, labels, business and property. Apply to history and future rows; manual overrides win. Suggestions learned
from past classifications.

### Phase 5: Reporting and tax
Income/expense, cash flow, P&L from classified rows. By company, property, HOA, account and tax year; consolidated and
per entity. Tax categories and mappings; rental income/expense; Schedule E and Schedule C reports. Review queue.
Reusable report templates. Export to CSV, Excel and PDF. One-click annual tax package.
