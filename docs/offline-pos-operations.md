# Offline POS pilot, reconciliation, and recovery

Use the [Phase 8 staging and controlled pilot procedure](offline-pos-phase-8.md) for Hostinger setup, manual SQL, release rehearsal, and pilot sign-off. That procedure supersedes any deployment rehearsal instruction that calls for Laravel migrations.

**Phase 7.2 decision: NO-GO for production enablement.** Keep `POS_OFFLINE_ENABLED=false`. The local browser-profile restore passed. Named key custody, backup operations, replacement-device audit retention, a production-matched staging rehearsal, and physical hardware sign-off remain open. The global flag stops catalog downloads, device registration and new offline posting. For an eligible, authenticated counter with its original credential, a committed offline UUID still returns its original invoice while the flag is off. UUID-bearing online checkout always uses the shared UUID registry. Ordinary online checkout uses the existing path.

## Pilot eligibility

An active Super Admin can list counter grants with `GET /app/platform/companies/{business}/offline-pos` and change a grant with `PUT` at that URL. Use the authenticated session and its CSRF token, and send JSON containing `operator_id`, `branch_id`, `warehouse_id`, and `enabled`. Each grant covers that exact scope. A missing or disabled grant denies access. Revocation leaves device registrations, audit records, and saved browser bills intact. Use synthetic records in staging first.

An authorized catalog download sets a deadline for new offline sales. `POS_OFFLINE_AUTHORIZATION_MINUTES` defaults to 480 minutes and accepts 1–1440 minutes. A shorter configured catalog age can expire access sooner. A catalog from before the introduction of the deadline requires an online refresh. Expiry blocks new sales and retains pending bills and stock adjustments. A disconnected device cannot receive revocation immediately. When a reachable counter observes revocation, it invalidates its local authorization. A truly disconnected counter can still take sales within its existing authorization window. Keep the system clock managed and correct.

## Verification Required

1. Open the saved bill and record its UUID, OFF reference if present, counter, amount, payment expectation, and time. Keep any printed receipt and record cash taken or refunded in the counter's controlled reconciliation record.
2. Use **Verify checkout** while signed in to the original counter. The server checks the original UUID, applicable OFF reference evidence, and the committed invoice and its payment records. Verification does not create a sale.
3. If the original invoice is confirmed, compare its payments with the cash already taken and retain the receipt and invoice numbers. If the server reports no match, that means no matching record was found at the time of verification. If the server reports manual review, evidence may exist without a usable invoice mapping. Finance should check the read-only records below in either case before authorizing further action.
4. For offline bills with a verified absence, the operator may use **Retry original after reconciling** with the original UUID. A fresh verification is performed before the retry. For an unconfirmed online checkout, leave the original attempt in place and escalate to the billing supervisor. Once an invoice is found, verification resolves it. Where evidence remains ambiguous, keep the counter closed to additional checkout until the supervisor resolves the discrepancy. Keep the original references throughout.

Use a restricted, read-only connection for supervisor investigations. Bind the original identifiers as parameters and scope every lookup to the authorized business and counter.

- Search `pos_online_attempts` by `business_id`, `operator_id`, and `transaction_uuid`.
- Search `pos_offline_sales` by `business_id` and the original `transaction_uuid` or `temporary_reference`. Join its `device_id` to `pos_offline_devices` for the original operator, branch, and warehouse. Select scope columns only and exclude `secret_hash`.
- Search `pos_offline_stock_events` in the same scope by UUID or OFF reference. Record any posted invoice number, conflict, and manual retry.
- Follow the mapped voucher ID or scoped invoice number into `sales_vouchers`, then inspect `sales_payments` by voucher ID and business. If mapping history is incomplete, review scoped invoices and payments in the relevant time window, with the payment evidence from the counter.

## Code rollback and database recovery

1. Pause registrations and checkout on affected counters. Preserve the browser profiles and take a protected database backup. Record the current release, deployment base path, migration status, and pending checkout references.
2. Keep UUID-bearing checkout on a release that retains idempotency. If restoring earlier code that ignores UUIDs while the flag is off, block UUID-bearing checkout requests at the ingress **before** switching releases and leave those requests blocked until corrected code returns. Pause manual billing against ambiguous orders until reconciliation.
3. Deploy the compatible previous code and its matching assets. Refresh Laravel config, route, and view caches with the flag off. Keep the POS tables and their migration history. The migration rollback methods deliberately stop before changing POS history. Avoid `migrate:rollback`, `migrate:reset`, or `migrate:fresh` as rollback procedures for POS.
4. For database damage, keep writes paused and restore into an isolated database first. Recover invoices, payments, stock and accounting records, the shared UUID registry, device records, offline sales mappings, and stock audit events to the same recovery point. Compare invoices and mappings against later server backups and pending browser references. Have finance reconcile any post-backup bills before reopening the system. Do not infer that an absent restored mapping means money was never accepted.

## Managed profiles and device loss

Use one managed OS login and browser profile per counter or operator, with disk encryption, a screen lock, and profile access restricted to authorized staff. Use persistent site storage where the browser grants it. Avoid private browsing. Reconcile pending bills before changing the browser profile, application origin, or subdirectory. Confirm the queue is drained before ordinary device replacement.

If a device is lost, revoke both the server pilot grant and the affected device credential using the approved operations process. Preserve any available profile under restricted access. Record the outage window and investigate original UUIDs and OFF references against server mappings, cash records, and receipts. Avoid clearing site data or resetting the profile while bills remain unresolved. A replacement profile does not automatically inherit the lost queue.

## Recovery key custody

- Generate a fresh cryptographically random 256-bit key with **Generate recovery key** in POS or through the approved vault. Enter the 64 hex characters from the vault when exporting or inspecting an archive. A password or PIN does not meet the key requirement.
- Store the key in the approved vault under a record linked to the archive's inventory entry. Store the encrypted archive in a separate access-controlled location. Never put the key in a filename, browser storage, notes beside the backup, chat, or email. Clear the clipboard after vault entry where managed tooling does not do this automatically.
- Limit access to authorized recovery custodians and log each release of the key. The recommended arrangement is company-controlled vault custody with two named recovery administrators. The business must approve custody, key and file retention, access and emergency approval, backup cadence, and the process for verifying older unregistered browser identities.
- Rotate by generating a new key for new archives. Keep older keys under restricted recovery access through the corresponding archive retention period. After suspected exposure, pause deployment of the affected archive, assess whether files were exposed, and replace recoverable backups under a fresh key. Rotation cannot invalidate a copy already obtained with its key.
- If a key is lost, check approved secondary vault custody and the original managed profile. An intact original profile can create a fresh archive. The encrypted archive cannot be recovered without its key.

## Create an encrypted backup

1. Open the original counter's **Pending bill backup and recovery** panel. Use a newly generated key already saved into the approved vault.
2. Select **Download encrypted backup**. Export works on a managed browser with Web Crypto and local access to the saved counter. It takes one consistent snapshot of pending transactions, OFF references, original device UUIDs where available, bill/payment/tax details, print snapshots, stock deductions, and bill-related audit events. Export leaves the queue unchanged.
3. Store the `.billiq` file in the approved archive location. Record its counter, time, operator, and vault key record. Perform a controlled **Inspect archive** check before relying on the backup. Repeat after outages and before intentional profile changes. Keep the older tested copy until a newer copy has been verified.

The v1 envelope uses AES-256-GCM, a fresh random 96-bit nonce, and authenticated format/version metadata. IndexedDB schema version 3 is recorded in the encrypted payload. Neither the replacement credential nor the original device credential is exported. The archive contains business and customer data even though it is encrypted. It covers bills committed to the browser queue when the export was taken.

## Restore into a replacement profile

1. Preserve the old profile where possible. If it was lost, revoke its credential and disable the counter assignment while the incident is assessed. Re-enable only the exact pilot scope approved for supervised recovery. Sign in on the managed replacement profile as the original operator under the original company, branch, and warehouse.
2. In **Pending bill backup and recovery**, choose the archive and enter its key, then select **Inspect archive**. Review the original device UUIDs. Select **Prepare replacement device** and record the new device UUID.
3. An active Super Admin sends an authenticated, CSRF-protected JSON `PUT /app/platform/companies/{business}/offline-pos/recovery` with `source_uuid`, `target_uuid`, and `enabled: true` for each reported device pair. Grants last two hours. For a browser that never registered, independently compare the device UUID, receipt references, and counter records before explicitly adding `allow_unregistered_source: true`. Known devices from another scope are rejected. A revoked source credential remains revoked. Use `enabled: false` to revoke a grant. The replacement must have a valid registered credential and active pilot access. Ambiguous online attempts from a profile without a recorded device can be reconciled by the same authorized operator and counter.
4. Select **Restore pending bills**. Restore is atomic. Identical UUIDs and deductions are reported as already present. A different bill or deduction under an existing UUID, or a conflicting OFF reference, stops the import without overwriting the existing bill. Repeat the same archive after resolving an access or local-storage failure.
5. Verify every restored bill using the original identifiers. An already-posted bill resolves to its original invoice and payment records. An offline bill with no server match requires explicit cash and invoice reconciliation before **Retry original after reconciling**. An unresolved online attempt stays **Verification Required**. Confirm cash, payments, inventory movements, and invoice numbers before closing the incident. Renew an expired grant through the supervisor instead of changing the device UUID or OFF reference.
6. Recovery clears any existing offline checkout deadline in the replacement profile on the first import. Keep the counter in reconciliation until finance approves operation and perform a separate authorized catalog download to reopen offline checkout.

If the file fails integrity or scope checks, keep the original unchanged and obtain a known-good archive or recover from the original managed profile. If the archive and profile are both unavailable, use the incident process and server invoice, stock, audit, and cash records. A file cannot recover sales made after its snapshot. Immediate revocation still depends on connectivity. Recovery requires an authenticated connection and an eligible replacement device. If the original operator no longer has access, finance must handle reconciliation through the approved incident process and retain the original references.

### Disposable restore drill

Create a fresh empty MariaDB schema named `billiq_pos_recovery_test` on an isolated loopback test server. The optional suffix must be numeric. Start the test-only PHP router from the project directory with `APP_ENV=testing`, `BILLIQ_RECOVERY_DB_PORT` set to that server's port, and `BILLIQ_RECOVERY_DB_NAME` set to the disposable schema. The router uses synthetic users and an in-process feature override for this drill. Keep it outside deployments.

```text
php -S 127.0.0.1:18081 -t public tests/Support/pos-recovery-drill.php
```

Set `BILLIQ_RECOVERY_DRILL_URL=http://127.0.0.1:18081` and run the Chromium drill from a second terminal.

```text
npx playwright test tests/e2e/pos-recovery.spec.js --project chromium-desktop
```

## Phase 7.2 release checklist

Record the candidate release, environment, date, operator, result, and evidence location for each sign-off. Use ticket or evidence IDs in this runbook. Store the evidence in the approved restricted systems. Exclude keys, credentials, session values, and customer details.

### Key custody and backup operations

BillIQ implements manual authenticated encryption and decryption, archive integrity verification, and scope-checked restore. Vault custody, backup scheduling, operator completion evidence, and access auditing are operational controls. Their approval and verification are pending.

| Decision or control | Proposed responsibility and required evidence | Status |
| --- | --- | --- |
| Named key custodians | Business owner appoints a primary and a deputy by name. The primary controls the vault entry and key release. The deputy handles recovery when the primary is unavailable. Finance approves cash and invoice reconciliation. Record names and escalation contacts in the restricted approvals register. | Pending named appointments |
| Approved vault and archive storage | Security approves separate access-controlled locations for keys and encrypted archives, off the source counter. Verify individual accounts, MFA, least privilege, encrypted storage and transport, and audit-log retention. Record the two locations and an access test with an authorized and unauthorized account. | Pending storage approval and access evidence |
| Emergency access and lost key | Use a time-limited emergency release with a second approver and an incident ticket. Record requester, approver, custodian, key record ID, reason, time, and outcome. For a lost key, check secondary approved custody and the original profile. Export a fresh archive if the profile is intact. Otherwise use invoice, stock, cash, and receipt evidence for incident reconciliation. | Pending emergency-access drill |
| Rotation and retention | Generate a fresh random key for new archives. Keep each older key available for its archive's approved retention period and any legal hold. Security and finance must approve retention, destruction, and the response to a suspected disclosure. Record key creation, release, rotation, and retirement by identifier. | Pending policy and vault event evidence |
| Backup cadence and completion | Counter operator manually exports when taking offline payments, on the approved interval while the queue is nonempty, at shift handover, and before profile changes. Proposed pilot baseline is after each offline bill when feasible and at least every 30 minutes while the queue is nonempty. The shift supervisor verifies a successful **Inspect archive** check and signs off the handover. Record counter, operator, cutoff time, pending count, archive and key record IDs, storage receipt, and inspection result. | Pending cadence and evidence from operating counters |
| Recovery point between exports | Bills committed after the last export are held in the original browser until the next successful export or server synchronization. Keep the managed profile intact and reconcile the queue before a reset. If backup fails or the approved interval is missed, alert the supervisor and pause new offline payments until a fresh verified export or synchronization succeeds. Permanent profile loss in that window can lose unsynced bills. | Verified implementation limit. Operating policy pending |
| Periodic integrity and restore | Inspect each backup before sign-off. The recovery owner should run a clean-profile restore at the approved cadence and after material browser or application changes. Audit examples should include a wrong key, a corrupted file, and invoice/payment and stock reconciliation. Record the drill date, archive ID, result, and follow-up owner. | Local synthetic drill passed. Approved vault and periodic operating evidence pending |

### Profile loss and replacement approval

| Check | Evidence and outstanding work |
| --- | --- |
| Original profile loss | Phase 7.1 closed the original isolated Chromium context and restored into a fresh context with an empty queue using only the encrypted archive and a separately supplied key. The browser test did not use a real vault or erase a physical device. It verified the original UUIDs, OFF references, bill and payment details, deductions, and audit events. |
| Synchronization and repeat import | The drill restored four records. Two offline bills posted, one already-posted bill resolved to its existing invoice, and one ambiguous online attempt stayed pending. Repeat import reported four existing records and zero new imports. MariaDB ended with three invoices, three payments, and three stock movements. |
| Company, branch, warehouse, and operator | The restore scope must match the archive and the authenticated counter. The browser drill rejected a wrong warehouse. The Phase 7.2 Laravel probe rejected independently altered company, branch, warehouse, and operator IDs. Repeat those negative cases through the actual staging entry point. |
| Super Admin and device pair | Local tests rejected a non-Super-Admin grant request and accepted a supervised grant for the matching pair. Before approval, require an incident ticket, operator identity and company membership, original counter and warehouse, original device UUID or documented exception, replacement UUID and managed-device inventory reference, archive/key record IDs, outstanding bill/receipt references, and finance's reconciliation owner. Review the exact pair and expiration before approving. |
| Device-pair approval history | BillIQ stores the source/target pair, current approver, expiry, revocation timestamp, and creation/update timestamps. Renewal updates the current row. It does not retain each past grant or identify the actor who revoked it. Keep a separate append-only approval register containing grant, renewal, and revocation events, with actor, time, pair, scope, incident ID, reason, and result. Demonstrate this evidence end to end before production. |
| Expiry, revocation, and checkout eligibility | Local tests rejected expired grants and revoked replacement credentials. Restoration invalidated the replacement's existing offline checkout deadline. Local pilot revocation also denied future server operations. The Phase 7.2 probe revoked the exact device pair, confirmed rejection, and verified the original invoice, mapping, and stock audit row remained. On staging, capture the rejection, retained queue, and external revocation record. Immediate revocation still depends on connectivity. A separate authorized catalog refresh is required for new offline sales. |

### Production-matched staging rehearsal

**Blocked pending an approved, access-controlled production backup and an isolated staging target.** The local MariaDB drill used synthetic data. Do not connect to the live production database. The database owner must supply the approved snapshot and authorize its handling and retention. Verify the staging host, schema, account, and network isolation before restoring or running commands. Disable production integrations, mail, and jobs in the rehearsal environment. Leave the production feature flag off throughout.

| Gate | Evidence required before sign-off |
| --- | --- |
| Snapshot backup and restore | Verify the snapshot checksum and timestamp. Restore into the isolated staging database. Record engine/version, schema and migration history, restore time, and reconciliation of invoice, payment, stock, accounting, UUID mapping, and audit counts. Retain the pre-migration staging snapshot for rehearsal rollback. |
| Migration rehearsal | With the feature flag off, capture `php artisan migrate:status` and review DDL with `php artisan migrate --pretend` on the restored copy. Apply `php artisan migrate --force` on staging only. Capture status again and compare data before and after. Check execution time, locks, required privileges, and partial-DDL failure handling. The five POS migrations reject backward migration in repository code. Use the local disposable proof and rehearse the supported code rollback below. |
| Code, assets, and deployment path | Build the release with `npm run build:production` for the actual staging mount path and deploy the same manifest and hashed assets. Verify same-origin manifest, assets, and worker URLs below the intended scope, including `/bl` where applicable. Refresh Laravel config, route, and view caches. Verify ordinary billing with the master flag off and record the release ID and URLs. |
| HTTPS, proxy, cookies, cache, and worker | Verify HTTPS redirects, forwarded scheme and prefix, cookie domain/path and security attributes, session expiry, and CSRF. Inspect origin and proxy/CDN responses for authenticated HTML, login, catalog, sync, and errors. Confirm that private data and CSRF tokens stay outside shared caching and service-worker Cache Storage. Check worker installation, version transition, offline shell fallback, service removal with the flag off, and behaviour across an open tab. Use the approved isolated test harness for enabled-path checks. |
| Logging and monitoring | Exercise malformed JSON, validation errors, denied authorization, and an unexpected failure with synthetic marker secrets. Review application, proxy, WAF, session, APM, and error-reporting records with security. Record where redaction and access controls were confirmed. Laravel's local redaction test covers application/session output only. |
| Rollback across a release | Roll back to a UUID-compatible code and asset release while preserving tables and browser queues. Reconcile before retrying. If the previous release ignores UUIDs, prove the ingress block on UUID-bearing checkout before restoring that release. Compare invoice, payment, UUID and audit records and prove a committed UUID still resolves to its original invoice. Follow the code rollback and database recovery procedure above. |

### Hardware and managed-browser sign-off

Record device model, OS/browser build, installed versus browser mode, printer/driver, counter scope, and evidence ID for each test. Use staging and synthetic bills. Agree on the supported mobile browsers before the pilot.

| Device or workflow | Manual acceptance check | Evidence status |
| --- | --- | --- |
| Desktop Chrome PWA | Install from the actual mount path, cold launch, upgrade the worker, restart offline, and resume normal checkout after reconnection. | Local automated Chromium evidence at `/` and `/bl`. Managed production target pending. |
| Desktop Edge PWA | Repeat installation, offline launch, storage persistence, update, and restart under the managed Edge profile. | Manual hardware/browser check pending. |
| Android PWA | Install on the supported Android build, restart or background the app, reopen with no connection, and reconcile after reconnecting. | Physical device check pending. |
| Supported mobile browsers | Verify secure-context access, responsive checkout, offline limitations, local storage, file export/import, and browser download/print dialogs for each approved browser and OS. | Browser support approval and physical checks pending. |
| 58 mm and 80 mm thermal | Verify paper width, margins, totals, legibility, cutting/feed behaviour, and pending versus official invoice markings on the actual drivers and printer models. | Both PDF widths verified locally. Physical checks pending. |
| A4 printer | Print and reprint a multipage bill. Verify pagination, page size, line totals, and invoice references. | Browser PDF verified locally. Physical print check pending. |
| Internet disconnect and reconnect | Test Wi-Fi loss, reachable network with unavailable API, session expiry, reconnect, and lost-response verification without a duplicate invoice. | Local automated evidence. Actual network/proxy check pending. |
| Browser restart and device replacement | Restart the managed browser with pending bills. Replace the profile, use the approved vault and archive storage, restore the queue, and reconcile server invoices and stock. | Local restart and isolated profile replacement passed. Real managed device and vault drill pending. |

### Evidence and decision

- Phase 7.1 full Laravel suite had 259 passes and 1,948 assertions. Five cases were skipped in that run. The three MariaDB concurrency and rollback cases passed separately with 41 assertions. The client GSTR-1 fixture and separate MySQL batch integration remained skipped.
- Phase 7.1 Chromium passed 13 POS tests and one separate restore drill against Laravel and disposable MariaDB. The production Vite build passed locally. These results do not certify actual deployment configuration or physical printers.
- Phase 7.2 reran three Laravel cases for recovery grants, pilot revocation, and credential redaction (54 assertions), and ran a disposable Laravel probe for all four scope mismatches and explicit device-pair grant revocation (22 assertions). All four passed against isolated test data. The temporary probe was removed after the check.
- Production remains **NO-GO** until every pending gate has recorded evidence and business, finance, security, deployment, and hardware owners sign off. Keep the production feature flag off.
