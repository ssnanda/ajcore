# Telephony Management: feature requirements and roadmap

Recorded 2026-12-05. Requirements as supplied. Build plan for Milestone 001:
[telephony-m001-plan.md](telephony-m001-plan.md). Ecosystem roadmap entry: AJCore-RA
`docs/architecture/roadmap.md`, Phase 4.

## Placement (decided 2026-12-05)

- **AJCore** (generic, any site): provider accounts and credentials, sync, resource
  inventory, settings management, billing and subscriptions, effective-dated assignments
  to customers / internal / shared, and the offboarding engine.
- **AJCore-RA**: suite and lease associations, expiring and expired lease detection,
  the lease-triggered offboarding trigger, and the lease recheck before scheduled actions.
  It plugs in through AJCore extension filters.
- **AJOps**: a `telephony` module (screens, plus a card on customer records). It is shown
  only when the site's features list includes it.
- AJPhone stays separate. A merger is considered only in Milestone 010.

## Objective

Add a Telephony Management module within the AJOps/AJCore ecosystem to centrally manage telephone providers, accounts, users, numbers, extensions, physical devices, configurations, subscriptions and expenses. Keep this module separate from AJPhone for now; a potential merger can be considered later.

The first iteration must deliver functional Zoom Phone settings management, general billing visibility, tenant associations and lease-related service offboarding. It must not be limited to a read-only inventory.

## Milestone 001 — Zoom Phone management, billing and tenant integration

### Account integration
- Connect one or more Zoom accounts using supported Zoom authentication and APIs.
- Display account identity, connection status, available permissions and supported management capabilities.
- Import existing resources and synchronize changes made through Zoom or Telephony Management.
- Provide on-demand and recurring synchronization, with visibility into failures and last successful refresh.

### Zoom Phone administration
Provide viewing and editing wherever supported by the account's Zoom APIs:
- Account-level and site-level phone settings, sites, locations and policies.
- Phone users, extensions, calling plans, licenses and add-ons.
- Direct, toll-free, assigned and unassigned numbers; number inventory, assignment, reassignment and release.
- Common-area phones, desk phones, ATAs, device assignments and provisioning templates.
- Device status, remote reboot and resynchronization where supported.
- Auto receptionists, IVR menus, call queues, shared line groups and their memberships.
- Business hours, closed hours, holidays, overflow handling, forwarding, routing and voicemail settings.
- Caller ID, calling permissions, international calling and emergency calling settings where supported.
- Call history and usage summaries for operational and cost visibility.
- Display settings that are available only in Zoom's administration portal as such; provide links or manual workflows rather than pretending unsupported actions succeeded.

### General billing and subscription visibility
- Provide an account-level billing dashboard covering Zoom Phone expenses and other Zoom subscription charges when available, with separate product categories.
- Display current subscriptions, plans, purchased quantities, contracted unit prices, billing intervals, renewal dates, commitment terms and subscription status.
- Retrieve or import current and historical invoices, invoice originals, payment status, credits, discounts, taxes, regulatory fees, prorations and one-time charges.
- Track recurring license charges, additional phone number charges, device rentals, add-ons, metered calling, international calling and messaging charges where applicable.
- Distinguish purchased licenses from assigned and unused licenses, and paid number inventory from active assignments.
- Show monthly and annual expenses, historical pricing changes, upcoming renewals and estimated future recurring costs based on known commitments.
- Identify unused licenses, idle or unassigned numbers, unnecessary add-ons and other potential savings.
- Distinguish actual invoiced amounts from estimates and unknown costs. Keep unallocated or shared charges visible rather than inventing per-number prices.
- Support invoice PDF/CSV or manual billing imports for information not exposed through supported Zoom APIs. Avoid duplicate invoices and show data source and last update.
- Where supported, allow management of subscription quantities and cancellation/nonrenewal; otherwise provide the corresponding manual Zoom billing workflow and track completion.
- Distinguish immediate service deactivation from actual billing cessation, including minimum commitments, renewal restrictions and effective cancellation dates.

### Tenant, property and lease associations
- Associate existing tenant records with Zoom users, phone numbers, extensions, licenses and physical phones.
- Associate services with existing properties, suites and leases where applicable.
- Support multiple users, numbers and devices per tenant, and distinguish tenant-specific services from internal business services and shared resources.
- Display assigned telephone services, status, provider, known recurring costs and assignment dates on tenant records.
- Allow searching by tenant, suite, phone number, extension, user or device.
- Preserve effective-dated assignment history, including reassignment between tenants.
- Show tenant-associated costs when directly attributable; clearly identify estimates and shared/unallocated costs.
- Identify services without a tenant or internal-business designation.

### Lease expiration and telephone offboarding
- Identify upcoming lease expirations and terminated or expired leases with active telephone services.
- Provide configurable advance reminders and an offboarding view listing affected users, numbers, licenses, devices and dependencies.
- Support manual offboarding and optional lease-triggered automation with configurable timing and approval controls.
- Allow disabling telephone access, removing tenant-specific routing and memberships, unassigning numbers, reclaiming devices and removing licenses where supported.
- Provide separate choices to retain a number for reuse, quarantine it temporarily, transfer it where supported, or permanently release it. Clearly distinguish reversible and irreversible actions.
- Avoid disabling shared resources or services associated with another active lease. Recheck lease renewals, extensions and cancellations before scheduled actions.
- Do not automatically delete a tenant's broader Zoom account or unrelated Zoom services as part of phone offboarding.
- Show whether each action stops service, frees an entitlement for reuse, or actually reduces the provider bill. Track outstanding subscription reductions and verify their effective dates and subsequent invoices.
- Record completion, partial failures, pending manual actions and historical offboarding events.

### Operational dashboard
- Total current Zoom spending, monthly recurring costs and annual spending.
- Pricing changes, upcoming renewals and billing anomalies.
- Purchased, assigned and unused licenses; assigned and unassigned numbers.
- Tenant-associated, internal and shared services.
- Upcoming lease expirations and expired leases with active telephone services.
- Pending offboarding actions and potential savings, separated from confirmed savings.
- Filters by provider account, property, tenant, site, service status and date range.

This milestone does not require a separate tenant invoicing, payment collection or profitability system.

## Milestone 002 — Expanded Zoom administration
- Expand supported settings and management coverage, bulk resource changes, configuration history and comparisons.
- Number acquisition, porting status and supported number lifecycle operations.
- Expanded call quality, usage, device health and operational reports.
- Webhook-based updates where available and reconciliation of external configuration changes.
- Visibility into resource dependencies before changes, including emergency calling, shared routing and number assignments.

## Milestone 003 — Physical telephone inventory and discovery
- Inventory desk phones, cordless phones, ATAs, conference phones, softphones and other SIP endpoints.
- Support Poly/Polycom, OBi, Yealink, Grandstream, Cisco and generic SIP devices, expanding by model capability.
- Track model, hardware revision, serial number, MAC address, IP address, firmware, location, provider, tenant and assigned extension.
- Discover authorized devices on office networks, including multiple locations, and identify duplicates, offline and unknown devices.
- Provide device capability and provider compatibility information.

## Milestone 004 — Device provisioning and firmware
- Device-specific configuration profiles, SIP settings, provisioning templates, backups, restore and configuration comparison.
- Manual and supported remote provisioning, reprovisioning, reboot and factory reset.
- Firmware inventory, compatible firmware versions, official and community firmware identification, update and recovery workflows.
- Validate device model, hardware revision, firmware compatibility and available integrity information before flashing; expose risks and recovery options.
- Include the Polycom OBi200 as an initial device for investigating supported SIP provisioning and community firmware compatibility.
- Support repurposing compatible devices across providers without assuming every device works with every provider.

## Milestone 005 — Google Voice Business
- Integrate the existing paid Google Voice account associated with Google Workspace.
- Manage available account information, users, numbers, licenses, assignments, locations, desk phones, routing, auto attendants and ring groups.
- Display subscription costs, license utilization, renewal information and available billing records.
- Support tenant associations and lease-related offboarding for Google Voice services.
- Distinguish supported API operations from administration-console-only functionality and provide manual workflows for unsupported operations.

## Milestone 006 — Google Voice Personal
- Support the three existing free personal Google Voice accounts independently.
- Track account identities, numbers, linked devices, available settings and service status.
- Explore compatible physical endpoint integration, including the OBi200, and distinguish official support from experimental community methods.
- Provide account and device management features only where legitimately accessible; personal Google Voice has no general-purpose supported administration API.
- Track any available paid calling credits or charges separately from free service.
- Clearly identify manual-only capabilities and limitations; do not imply that unsupported Google Voice functions can be managed automatically.

## Milestone 007 — Twilio
- Connect Twilio accounts and subaccounts; inventory numbers, SIP resources and voice/messaging services.
- Manage supported number acquisition, assignment, configuration, release, routing, SIP trunks, domains, credentials, webhooks and application associations.
- Display account balances, usage, invoices where accessible, number rental, voice and messaging charges, and recurring expenses.
- Support tenant and lease associations, service offboarding, unused-resource identification and billing cessation tracking.

## Milestone 008 — Asterisk and FreePBX
- Connect and manage one or more authorized Asterisk/FreePBX installations.
- Inventory extensions, endpoints, trunks, registrations, inbound/outbound routes, queues, IVR, voicemail and device assignments.
- Manage supported settings and configuration changes through available interfaces.
- Display system health, registration status, call detail records and usage.
- Associate upstream SIP providers and known costs with resources, tenants and leases.
- Support physical device provisioning and lease-related offboarding.

## Milestone 009 — Unified cross-provider management
- Unified account, number, user, extension, device and tenant inventories with provider-specific details.
- Unified expense dashboard, subscription and renewal tracking, historical costs and unused-resource reporting.
- Consistent tenant lifecycle management across providers, with provider-specific offboarding actions and billing outcomes.
- Compare provider capabilities and known costs; support number migration or porting workflows where available.
- Support additional SIP providers and generic SIP endpoints as needed.
- Maintain clear distinctions between supported, manual-only, experimental and unavailable operations.

## Milestone 010 — Potential AJPhone integration
- Evaluate future integration or merger with AJPhone after Telephony Management is established.
- Potentially share telephone number, account, routing and device information with AJPhone communications and AI assistant features.
- Keep the current Telephony Management scope separate from AJPhone until a merger is explicitly selected.
