# Smart purchase imports

## Audit and implementation plan, 14 December 2026

The supplier branch starts at df6abbbb, the local version selected before this request. Master contains a later login fix. Integrate it before release.

## Local implementation record

The implementation is disabled by default. No existing business records were migrated or posted. See [operator setup and rollback](purchase-automation-operations.md) and [manual and automated checks](purchase-automation-qa.md).

| Area | Created | Modified |
|---|---|---|
| Schema and storage | database/migrations/2026_12_14_000001_create_purchase_automation.php, config/purchase_imports.php, app/Models/PurchaseImport.php, app/Console/Commands/ArchivePurchaseImports.php | config/filesystems.php, config/queue.php |
| Ingestion and accounting | app/Jobs/ProcessPurchaseImport.php, app/Services/InvoiceExtractor.php, app/Services/PurchaseImportService.php, app/Services/PurchaseCredits.php | app/Services/PurchaseService.php, app/Providers/AppServiceProvider.php |
| HTTP and scheduler | app/Http/Controllers/PurchaseImportController.php | app/Http/Controllers/PurchaseController.php, routes/web.php, routes/api.php, routes/console.php |
| Purchase UI under resources/js/Pages/Purchase | PurchaseImports.vue, ImportReview.vue, ImportSettings.vue | Purchases.vue |
| Receipts and tests | resources/views/purchase-credit-receipt.blade.php, tests/Feature/PurchaseImportTest.php, tests/frontend/purchase-import.browser.mjs | None |
| Documentation | docs/purchase-automation.md, docs/purchase-automation-operations.md, docs/purchase-automation-qa.md | None |

### Verification record

* Targeted SQLite regression run included 92 tests with 754 assertions. 91 passed and the MySQL-specific batch integration was skipped. The subsequent isolated MySQL rerun passed 10 tests including that batch case after correcting a rolled-back unit reference. A final SQLite import run passed 10 tests with 116 assertions, including additional department access and mismatch cases.
* 59 existing Node tests passed. The temporary Vite production build passed. The browser fixture passed at 390 and 1440 pixels with HTTP responses simulated. No tracked production assets were replaced.
* Actual CSV, generated Excel and digital two-page PDF files were processed. Hindi text parsing was tested. The local environment did not have a configured Tesseract engine with Hindi data or a PDF rasterizer. Photography, scanned pages and handwriting still need real representative examples and accuracy evaluation.
* Cloud OCR and payment tests used HTTP fakes. An approved vendor-specific bridge, sandbox, credentials, duplicate-payment policy and commercial validation are outstanding. Verified callback replay is covered. Automatic refund of an additional distinct payment for the same order is not connected to any gateway.
* Full restoration, simultaneous multi-worker races, live camera capture and long-running queue operations need operational verification. Locks and idempotent replay were exercised through sequential requests. Spreadsheet header mappings and invoice patterns are recorded with approvals. Automatic reuse currently applies to supplier item and variant aliases, not arbitrary unseen spreadsheet layouts. Confidence is a page-level estimate where supplied, not measured field accuracy.

### Existing paths and boundaries

* Authenticated routes in routes/web.php use RestrictDepartmentRole. DepartmentRole permits the purchase department under app/purchase. Use AppController::businessId and canOpen plus the existing request policies. A worker has no session and must receive its business ID explicitly.
* Purchases.vue already manages bills, receipt conversion and NetworkImport.vue. The latter trusts a resolved BillIQ supplier bill and uses NetworkService. Keep that workflow independent. Add a single review panel inside the bills page.
* PurchaseVoucherRequest validates line data. PurchaseCalculationService handles inclusive/exclusive GST, discounts, split taxes and whole-rupee rounding. PurchaseService::create validates ownership and posts approved vouchers through StockService. Do not write ledger rows or update master rates separately.
* SupplierRequest and SupplierService check supplier duplicates. ProductMasterRequest and ProductMasterService own SKU, HSN and product creation. PackPurchase::of reads configured larger packs. SalePacks contains fractional fixed packs. Require explicit confirmation for an invoice-specific conversion when the master cannot determine a unique factor.
* Private local disk is storage/app/private. PhpSpreadsheet is installed. Database queues are configured. Tesseract and Poppler were absent from this shell's PATH. Existing OrderNotification is order-specific. Use import activity for in-app notices and AuditLogger for business actions. BusinessSubscription is separate. UPI payment entries and invoice QR codes provide no verified checkout, refund or webhook service. No cloud extraction adapter found.

### Changes in order

1. Add database/migrations/2026_12_14_000001_create_purchase_automation.php, config/purchase_imports.php and app/Models/PurchaseImport.php. New business-scoped import, settings, approval history, learning, wallet, ledger and payment records. Keep existing purchase tables unchanged.
2. Add app/Jobs/ProcessPurchaseImport.php, app/Services/InvoiceExtractor.php and app/Services/PurchaseImportService.php. Validate private uploads, group pages, queue extraction, cache by tenant and content, match, validate and post under locks. No stock or learned aliases before final confirmation.
3. Add app/Http/Controllers/PurchaseImportController.php, extend routes/web.php and resources/js/Pages/Purchase/Purchases.vue, add PurchaseImports.vue beside it. Include dashboard, history, review, notifications, filters and exports. Reuse existing request validation for new masters.
4. Add app/Services/PurchaseCredits.php and payment integration only with server verification. Lock balances and use unique operation keys. Disable paid processing without configured providers. Require explicit estimates and approval. No secrets in Vue or audit logs.
5. Add tests/Feature/PurchaseImportTest.php and isolated fixtures. Run PHP 8.3 SQLite tests, Node regressions and a temporary production build. Exercise incorrect tax, duplicates, same-size packs, missing fields, retries, cross-company IDs, denied roles, wallet replay, private files and malformed uploads. Check mobile and desktop review, confirmed posting and reversals. Verify concurrent requests separately on MySQL.

### Operational risks

OCR quality varies with layout and handwriting. Retain originals, require review, block ambiguous totals and never infer a missing stock unit. Restrict parsing resources and external sharing. Host limits, private storage permissions, background workers, retry timing, provider contracts and recovery from interrupted payments require verification before enabling. Back up database and private files together. Restore to an isolated instance and compare checksums and voucher links. Release only after review. Roll back by disabling import entry points and stopping workers before reverting code. Preserve financial and audit records. Reverse posted purchases through the existing workflow.
