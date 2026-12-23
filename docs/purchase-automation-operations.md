# Purchase automation operations

This branch is for local verification. Import entry points default to off. Keep the existing manual purchase workflow available throughout rollout.

## Prerequisites and configuration

Use the supported PHP 8.2+ runtime with PDO, fileinfo, Zip, GD and mbstring, existing Composer dependencies and Node for the Vue build. The Windows workspace also has an incompatible PHP 7.4 on PATH. Use MAMP PHP 8.3.1 for local tests. Ensure signed-in company access, active stock products, branches, warehouses and the normal Purchase workflow work first.

| Server variable | Setting |
|---|---|
| PURCHASE_IMPORTS_ENABLED | false until the migration, storage and worker checks pass |
| PURCHASE_IMPORT_QUEUE | invoice_database by default. Other async connections must have a visibility timeout longer than 1200 seconds |
| PURCHASE_TESSERACT | Tesseract executable with eng and hin language data |
| PURCHASE_PDFINFO | Poppler pdfinfo executable |
| PURCHASE_PDFTOTEXT | Poppler pdftotext executable. Also used to count pages when pdfinfo is absent |
| PURCHASE_PDFTOPPM | Poppler pdftoppm executable to rasterize scanned documents or individual pages for paid OCR |
| PURCHASE_ARCHIVE_DISK | purchase_archive or another disk explicitly configured with private visibility |
| PURCHASE_ARCHIVE_PATH | Separate protected storage mount outside the web root, writable only by the archival process |
| PURCHASE_OCR_URL, PURCHASE_OCR_KEY | Optional primary HTTPS document extraction adapter endpoint and bearer credential |
| PURCHASE_OCR_FALLBACK_URL, PURCHASE_OCR_FALLBACK_KEY | Optional second approved processor |
| PURCHASE_UPI_URL, PURCHASE_UPI_KEY, PURCHASE_UPI_WEBHOOK_SECRET | Verified UPI adapter base URL, bearer credential and independent random signing secret of at least 32 characters |

Do not use VITE variables for credentials. Keep APP_DEBUG off. Restrict egress to approved processors. Confirm data processing agreements, region and deletion rules before enabling cloud processing. No provider or merchant credentials are included. Use sandbox adapters and synthetic invoices for validation. Disable cloud and payments when contracts are unverified.

## Reading photos with Claude

Photos can be read without Tesseract. Set `ANTHROPIC_API_KEY` (shared with Ask BillIQ) and one or both switches, then rebuild the configuration cache and restart the worker.

* `PURCHASE_CLAUDE_AUTO_READ=true` reads every upload with Claude straight away. No credits are charged; the key owner pays for each page, for every company that has Smart Import.
* `PURCHASE_CLAUDE_ENABLED=true` offers Claude as the paid "read again" choice on the review screen (company mode hybrid, wallet credits).
* `PURCHASE_CLAUDE_MODEL` defaults to `claude-opus-5-5`.

The page image leaves the server, so tell the business before switching this on. Scanned PDFs still need Poppler. Run `composer install --no-dev` on the server after pulling, because this uses the `anthropic-ai/sdk` package.

## Storage and rollout

1. On an isolated copy of the production schema check schema compatibility, including companies, products, purchase_vouchers, purchase_items, order_notifications, stock_ledgers, audit logs, jobs and failed_jobs. Check available space, PHP upload_max_filesize, post_max_size, max_file_uploads and web server request limits. Ensure storage/app/private cannot be served as a public directory. Make the web document root public. Use a low-privilege worker with limited memory, CPU and temporary storage.
2. Take a consistent encrypted database backup and snapshot private files, current code and asset manifest. Verify a restore to an isolated database and disk before enabling. Keep the previous release available. No release or production migration is authorized by this document.
3. After approval, integrate with current master, preserving the later login fix. Run npm ci and npm run build:production locally for that revision with VITE_ASSET_BASE=/build/. Deliver public/build, including the manifest, together with PHP code. Never mix hashed files from different builds.
4. Review php artisan migrate:status and php artisan migrate --pretend. The new migration is database/migrations/2026_12_14_000001_create_purchase_automation.php. It creates purchase_imports, purchase_import_events, purchase_import_settings, purchase_import_aliases, purchase_credit_wallets, purchase_credit_entries and purchase_credit_payments. No existing stock, subscription or purchase table is changed. Apply only reviewed migrations after approval. Keep the feature disabled until the worker is ready.
5. Configure a supervised php artisan queue:work invoice_database --queue=purchase-imports --timeout=1200 --tries=1 --memory=384 worker. Restart it after each release or config change. Allow more than the job timeout for shutdown. Run Laravel schedule:run every minute. The maintenance task checks stale work and pending payment verification every ten minutes. Monitor queue latency, failed_jobs, held credits and the oldest pending payment. Avoid logging invoice or provider response bodies.
6. Rebuild configuration and route caches using the normal release procedure. Test the staff permission matrix. The purchase department starts with no import permissions. Enable history plus only needed actions under Smart Import → Settings. Keep review mandatory and duplicate checks on. Local OCR is free. Only a super admin sets per-page pricing and non-expiring credit packages in paise. Do not enable a real checkout until server verification and refund reconciliation have been tested.
7. After enabling, verify one synthetic invoice on isolated infrastructure. There is no production staging environment. Never post a test voucher to a real business without its approval.

## Import formats and review

Upload a separate file per invoice or combine related photos in page order. Uploading a PDF keeps all its pages in one import. For spreadsheets, use one invoice per file with a consistent header. Repeated invoice metadata must match. Example CSV with invoice-level tax totals and a rupee discount per line follows.

```csv
Supplier,Mobile,Invoice No,Date,Product,Qty,Unit,Packing,Rate,Discount,GST,Taxable,CGST,SGST,IGST,Round Off,Grand Total
Demo,9876543210,A10,2026-12-10,Oil,5,PACK,500ml,50,0,5,250,6.25,6.25,0,0.50,263
```

A 500ml fixed pack with factor 0.5 LTR produces 2.5 LTR at ₹100 per litre. Enter the exact tax split and round-off from the original. Check the supplier and product units. Use explicit conversion evidence when the master lacks the mapping. The service rejects unrepresentable values at the existing three-decimal stock and two-decimal rate precision. The original document, extracted content and approved edits are preserved separately. Use manual entry for unsupported serial, freight, cess or special invoice layouts. A failed import can be reviewed manually. No automatic posting is scheduled. Saving review edits prevents destructive OCR retries against the draft.

## Provider contracts

The audited project has a QR renderer and UPI references but no verified merchant checkout API. The following are BillIQ adapter contracts implemented by this branch. A vendor-specific bridge must support them before activation.

* OCR sends an authorized multipart POST with page, languages=eng+hin and mode normal or advanced. One selected page is transmitted at a time. PDF pages are sent as images. Identical requests carry the same Idempotency-Key. Return JSON with the canonical snake-case invoice fields and items defined in InvoiceExtractor. Confidence is optional on a 0–100 scale. Missing values must stay absent. No request is sent for a spreadsheet. If primary processing fails the fallback may receive the same selected page. Workers settle only successful pages. Verify data minimization, especially image metadata, on the approved bridge.
* UPI POST endpoints under the configured adapter URL are checkout, verify and refund. They take order_id, paise, currency INR, method upi and transaction_id when known. Echo the trusted amount, currency, order and method. Checkout must supply an upi://pay link with pa, cu and am. The app generates the QR locally where the payload fits. Verification must query the processor for the latest state on each call. Return status pending, failed, paid or refunded, a stable unique transaction_id and a refund_id after a completed full refund. Enforce idempotency on checkout and refund. Never cache a stale verification result.
* POST /api/purchase-credits/webhook with JSON order_id, X-Timestamp as Unix seconds, and X-Signature as the lowercase hex HMAC-SHA256 over timestamp, literal period and raw request body. The server checks the signature and time window and independently calls verify. Replayed events cannot add another ledger credit. The database associates each payment with exactly one business. Staff reports never expose credentials. Payment verification, uncredited-payment reconciliation and refund handling must be sandbox-tested before use. No actual gateway refund or money transfer was attempted.
* Refund requests are for full packages backed by available unused balance. The super admin approves in the appropriate business context. The balance remains reserved until the verified refund arrives. If a refund cannot be confirmed, investigate with the processor before retrying. Do not edit the wallet balance. A second distinct payment for the same order requires gateway-specific investigation. A duplicate webhook is not evidence of a second payment.

## Recovery and retention

Use php artisan purchase-imports:archive BUSINESS_ID to copy and checksum originals and JSON records on the private archive disk. Preserve encrypted database snapshots separately for the wallet, aliases, settings, ledger, stock and foreign keys. A retention value of 0 keeps the originals. A positive value makes submitted records eligible for the explicit --purge command only. It asks for confirmation. Do not execute purge until independent restoration has been verified and accounting record retention reviewed. Restrict archive access separately from the application. Keep backups according to the business policy.

Restore the database and originals together to a disconnected copy. Compare SHA-256 of each original with its archived page, verify the JSON hash in its filename, compare import IDs to voucher IDs and check that one successful submission produced one stock posting per line. Check reserved balances against unsettled holds. Do not replay copied production jobs, webhooks or provider calls.

For rollback, stop new imports, drain pending jobs and reconcile outstanding payments and holds first. Turn off PURCHASE_IMPORTS_ENABLED, restart workers, restore the previous code and its asset manifest and rebuild caches. Preserve all seven tables and the archive. The migration down method drops those tables and must never be used to roll back a live ledger. Reverse any incorrect approved purchase through BillIQ's existing reversal workflow.
