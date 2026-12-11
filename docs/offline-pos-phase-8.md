# Offline POS Phase 8 staging and controlled pilot

**Production decision: NO-GO.** Keep production `POS_OFFLINE_ENABLED=false`. The steps below apply only to a separate staging environment. They require approval from the hosting, database, finance, security, and counter owners before execution.

## Provision staging on Hostinger

1. In hPanel, add `staging.billiq.co.in` as an independent PHP/HTML website. If DNS is managed elsewhere, add only the staging DNS record using the assigned staging IP. Install TLS for the staging hostname, confirm the complete certificate chain and HTTP-to-HTTPS redirect, and restrict access to the pilot team with an access gateway or approved network controls. Do not change the live site or its DNS. [Hostinger subdomain setup](https://www.hostinger.com/support/1583405-how-to-create-and-delete-subdomains-in-hostinger/)
2. Point the web root to the staging release's Laravel `public/` directory. If the plan fixes the web root to `public_html`, put only the staging release's public files and front controller there, with the application and `.env` outside that directory. Adjust the staging front-controller paths to the private application directory and bind Laravel's public path to the staging web root so Vite, service worker hashing, and asset checks see the deployed manifest. Verify this layout on a disposable release before proceeding. If the plan cannot provide separation, use a separate hosting account or VPS. Confirm compatible PHP in both web and CLI, and run `composer check-platform-reqs --no-dev`. [Hostinger framework capabilities](https://www.hostinger.com/support/which-programming-languages-and-frameworks-are-supported-at-hostinger/)
3. Create a staging-only database and account under **Databases → Management**. Use the actual hPanel-assigned database name and hostname, and grant access only to that schema. Use a separate DDL-capable operator for the approved SQL run and a least-privilege application account. Require an approved sanitized snapshot or a synthetic baseline with the existing BillIQ schema. Exclude production credentials, sessions, jobs, integrations, and personal data unless their sanitized use has been approved. [Hostinger database setup](https://www.hostinger.com/support/1583546-how-to-create-a-new-mysql-database/)
4. Set a new staging `APP_KEY` and a separate private `.env`. Populate database and mail sandbox credentials through the approved vault. The production example contains a different hostname and absolute Vite asset paths. Use the actual staging hostname and the relative Vite base. Do not copy production webhooks, payment credentials, or queue endpoints.

   ```dotenv
   APP_ENV=staging
   APP_DEBUG=false
   APP_URL=https://staging.billiq.co.in
   POS_OFFLINE_ENABLED=false
   POS_OFFLINE_AUTHORIZATION_MINUTES=480
   SESSION_DRIVER=file
   SESSION_COOKIE=billiq_staging_session
   SESSION_DOMAIN=null
   SESSION_PATH=/
   SESSION_SECURE_COOKIE=true
   SESSION_HTTP_ONLY=true
   SESSION_SAME_SITE=lax
   CACHE_STORE=file
   FILESYSTEM_DISK=local
   QUEUE_CONNECTION=database
   MAIL_MAILER=log
   VITE_ASSET_BASE=./
   ```

5. Give staging its own writable `storage/`, `bootstrap/cache/`, upload paths, file session/cache data, and private logs. Link the staging public storage directory only to staging files when uploads are needed. Use the staging jobs and failed-jobs tables or a distinct staging queue namespace. Leave workers and scheduled tasks disabled initially. The repository scheduler includes email and plan reminders. Enable only approved staging tasks, with an explicit staging PHP binary, absolute staging path, and mail sandbox; use plan-supported workers or a bounded staging-only queue runner. [Hostinger cron guidance](https://www.hostinger.com/support/1583514-troubleshooting-cron-jobs-at-hostinger/)

## Manual SQL and release rehearsal

1. Verify the staging database host, selected schema, account grants, and sanitized restore receipt before issuing SQL. Take a protected staging backup and record baseline invoice, payment, stock, accounting and existing POS table row counts. The database owner must confirm the full application schema matches the candidate. The provided SQL covers the five prior POS schema definitions, which create six tables. It does not initialize BillIQ's base schema.
2. Inspect the precheck in [the staging SQL](../database/sql/2026_12_07_offline_pos_staging.sql). For any existing POS table compare `SHOW CREATE TABLE` to the file, including nullability, indexed keys, engine, collation and foreign-key deletion rules. Stop on drift and request reviewed corrective SQL. Run the ordered `CREATE TABLE IF NOT EXISTS` statements manually on staging. Prechecks and postchecks are repeatable reads. Creates are repeatable for matching tables and do not repair drift. No seed records, grants, updates, or deletes are included. DDL commits independently. If interrupted, inspect which tables exist before retrying.
3. Record the SQL file hash, executor, schema, execution time, database version, and the six postcheck definitions. Confirm the UUID and OFF reference constraints, device foreign keys and default grant state. Compare protected row counts to the precheck. Use a manual schema ledger for change tracking. **Do not run Laravel migrations or migration rollback commands.**
4. Install dependencies and build a release artifact from the approved commit. Run `composer install --no-dev --prefer-dist --optimize-autoloader`, `npm ci`, and `npm run build:production` using the staging environment. Publish the Vite manifest, hashed assets, static offline shell, manifest icons, and service worker together. Refresh staging caches with `php artisan config:clear`, `php artisan route:clear`, `php artisan view:clear`, then the corresponding `:cache` commands. Keep the previous matching code and asset artifact. Do not expose `.env`, logs, backups, source maps containing secrets, or database exports through the document root.
5. With the flag off, verify ordinary checkout using cash and each enabled online payment method. Check numbering, stock movements, accounting entries, A4/thermal layouts, and the same period in sales reports. Record browser, counter, invoice reference, payment type, stock movement, and journal and report totals using sanitized evidence. Verify cookies, CSRF, session expiry, proxy response headers and production asset URLs. Confirm the manifest, icons, worker scope and version transitions at the actual mount. Test `/` for the proposed subdomain and `/bl` if it is an approved deployment path. Verify authenticated pages, login, catalog, and sync responses stay outside shared caches and worker Cache Storage. Use synthetic credentials to check application, proxy, WAF, monitoring, and session redaction.

## Controlled pilot and inspection

1. Keep every business online only initially. The global flag is an additional gate, and a missing or disabled grant denies offline access. On staging only, after a flag-off checkout smoke test and approval, use the standard Super Admin grant endpoint for the exact business, operator, branch, and warehouse. Registration still binds an individual device credential to that scope. A pilot grant covers the operator and counter scope, so it can allow another browser in that scope to register. For single-device pilot control, use a dedicated operator account, a supervised managed profile, an approved device inventory, and review registrations. A device UUID allowlist before enrollment is not supplied by the current implementation.
2. Authorize one desktop counter first. Verify checkout, printing, queue survival, manual archive export, and reconciliation. Add the single approved second device for a last-unit test. Confirm one invoice and supervised handling of the other device's stock conflict. Separately test an ambiguous response using the original UUID.
3. Keep an approval record with the company/operator/branch/warehouse, registered device UUIDs, incident or rollout ticket, owners, start/end time, expiry, and revocations. To withdraw pilot access, disable the scoped grant and revoke the affected credential through the approved staging procedure. Reconcile and preserve pending browser records first. Offline devices can observe revocation only when reachable or when their cached offline authorization expires.
4. For pending bills and sync status, review the POS pending-bills panel in the original authorized managed profile with the operator. Record totals and status counts in the restricted pilot register. Laravel does not have a central view of bills that have never reached it. A Super Admin can review grants and use approved read-only access to server-side device records, UUID mappings, stock events, and current recovery grants. Scope reads to the authorized company, operator, branch and warehouse and use only identifiers and status fields. Never select or export device hashes or session data. Capture the prior approval, renewal, or revocation in the separate append-only register because current grant rows are updated in place.
5. Reconcile original UUID and OFF references against invoices, payments, accounting and stock before resubmitting or closing an incident. Unresolved online checkouts remain in verification. Verify encrypted backup and repeat restore into a clean managed profile under the original scope with approved replacement-device grants. Finance must approve each reconciliation before expanding the pilot.
6. Hold a supervised pilot review with finance, security, and operations. Review cash mismatches, rejected and ambiguous bills, conflicts, device enrollment, backup coverage, and unresolved hardware or deployment gates. Make a separate production decision after final evidence is approved. No production pilot is authorized by this document.

## Backup, replacement, rollback, and hardware gates

Use the [operations runbook](offline-pos-operations.md) for the archive format, vault and key custody assignments, manual upload evidence, recovery approvals, emergency procedures, and hardware matrix. Export is manual and covers the queue at the export cutoff. Record the approved interval, export time, pending count, archive receipt and integrity inspection. New bills after the cutoff depend on the original browser until a subsequent verified export or successful sync. Never treat a failed archive or lost key as permission to clear the browser profile. Capture vault access and recovery approval before replacement.

For staging rollback, pause posting on affected counters and record all pending UUIDs. Back up staging data and retain the transaction, device, grant, and stock history tables. Roll back code and matching assets only. Keep UUID-bearing requests blocked at ingress before reverting to any older release that bypasses UUID handling. Reconcile stock, invoices, payments and queue entries before reopening. For disaster recovery, restore the protected backup into a different isolated schema first and compare post-backup transactions and local queue references. Do not destroy mapping tables or restore over active staging while checkout is open.

| Check | Automated evidence available | Manual gate |
| --- | --- | --- |
| Desktop Chrome and Edge | Chromium POS, worker installability and update at `/` and `/bl`. | Managed Chrome and Edge install, upgrade, offline reliability, cookie and print acceptance. |
| Android Chrome PWA and approved mobile browsers | Desktop Chromium evidence only. | Physical Android install/relaunch, download and restore, mobile storage behaviour and printing on each approved browser. |
| 58 mm, 80 mm and A4 | Browser thermal width and A4 PDF output. | Print actual receipts and multipage invoices on the selected drivers and devices. |
| Restart, reconnect and device replacement | Browser restart, offline API status, duplicate-safe sync and authorized repeat import. | Real network loss/reconnect and managed replacement using the approved vault and archive store. |

## Release decision

Keep production **NO-GO** until a complete release can be checked out, the staging environment exists, the sanitized base schema and SQL are accepted there, the live-path-equivalent online and offline rehearsals pass, archive custody is approved, the two-device pilot reconciles, and the hardware owner signs off. Preserve test output, sanitized invoice/stock evidence, and the signed decision in the restricted release record.

## Phase 8 local test evidence

- The standalone SQL created six tables on a schema-only clone of the disposable BillIQ test database. Two subsequent executions produced identical schema definitions and counts. Reapplying it to the populated synthetic recovery schema preserved nine UUID mappings, nine offline mappings, nine stock events, and three recovery grants.
- One Laravel calculation-parity test passed with 144 assertions. Thirty-nine focused Laravel feature probes passed with 395 assertions. They used transaction-isolated copies of the existing tests on the manually prepared MariaDB schema. Coverage included online cash posting and UUID replay, stock and accounting/report calculations, invoice printing and UPI output, catalog isolation, device authorization, credential redaction, and offline posting and recovery. Live payment integrations still require staging verification.
- Three existing MariaDB contention scenarios passed with 27 assertions on the already prepared synthetic schema. The schema-command portions of the original test were omitted from the temporary probe. The historical Phase 7.1 database rollback test was not rerun.
- Thirteen Chromium POS tests and one browser-to-Laravel restore drill passed. The restore runner reused a disposable schema and did not apply Laravel schema commands. The production Vite build passed. The approved vault, Hostinger proxy, and physical devices were outside these local tests.
- The full Laravel suite was not run because its database refresh hooks invoke prohibited schema commands. The client GSTR-1 fixture and separate MySQL batch integration were outside the selected run. Temporary test copies were removed after verification.
