# Purchase automation verification checklist

Run locally against synthetic records and isolated databases. The list describes checks for operators and developers. It does not certify live providers.

## Automated checks

* Use PHP 8.3, the project's phpunit.xml, DB_CONNECTION=sqlite and DB_DATABASE=:memory:. Run vendor/bin/phpunit tests/Feature/PurchaseImportTest.php. The suite uses private fake storage and Queue::fake, invokes the real job handlers, fakes provider responses, and prevents stray HTTP requests. It exercises upload, spreadsheet and PDF extraction, invalid documents, stock posting, replay, amount checks, tenant permissions, archives, credit holds and refunds.
* Use a newly created throwaway MySQL schema for both this test file and BatchDocumentIntegrationTest::test_batch_documents_post_and_reconcile_on_mysql. Never aim RefreshDatabase at a real tenant database. Verify an unsuccessful new-product submission followed by a successful correction. MySQL can allocate different unit IDs after a rollback.
* Run node --test tests/frontend/*.test.mjs and the existing Purchase, StockService, SalesInventoryFlow, PackPurchase, ProductMaster and PackingManagement suites.
* Generate a temporary build outside public/build with npm run build:production -- --outDir ABSOLUTE_TEMP_DIR. Run node tests/frontend/purchase-import.browser.mjs ABSOLUTE_TEMP_DIR. Headless Chromium uses simulated endpoints at desktop and mobile widths. It verifies the preview conversion and disabled submit before review.

## Manual checks before enabling

| Scenario | Expected result |
|---|---|
| Open Purchase as admin with flag off and on | Existing manual and supplier-network bill entries work in either mode |
| Turn on only history and wallet for purchase employees | Staff cannot access files, settings, submission, usage, checkout, or export by guessing URLs |
| Switch to another company with the same supplier name, invoice number and file | Different list, mappings, files, wallet and events. Old links fail |
| From a mobile browser capture a printed page and a second handwritten page | Group them in order and inspect both originals. Verify English/Hindi values, GSTIN, invoice number, date and every item |
| Upload two independent PDFs, one broken image and a spreadsheet | Separate history rows for valid invoices. An invalid file does not prevent the other uploads. Retry only the failed file |
| Use a digital two-page PDF, a scanned PDF and mixed-quality photos | Confirm page counts, image orientation, legibility, confidence warning, local worker timeouts and private download headers |
| Combine different invoice numbers accidentally | Review warning. Cancel and upload independently |
| Use duplicate GSTIN, conflicting alias, new supplier and unrecognized product | Resolve mapping before submit. Failed validation rolls back any supplier, product, stock and learning writes |
| Configure TIN 15 LTR, BOX 2 KG and 500ml packs | Verify 2 tins produce 30 LTR, 10 boxes produce 20 KG and 5 packs produce 2.5 LTR. Unknown sizes require evidence. Confirm exact previous stock-unit rate and percentage |
| Compare exempt, interstate, intrastate and inclusive tax bills | A one-paise discrepancy in tax, discount calculation, amount, round-off or an entered line total blocks submission |
| Save a draft, leave Purchase and return | Edits persist. No new purchase, stock movement, permanent alias or credit debit from review |
| Submit simultaneously from two tabs and resend after losing the response | Same voucher ID for the same import and no extra stock ledger writes. Duplicate uploads with a different import ID require justification |
| Stop a worker, then resume | A stale job is marked failed by maintenance, consumed pages are accounted for, unused holds are released. Retry leaves originals intact |
| Sandbox local, primary cloud, secondary fallback and partial failure | Paid processing requires selected pages and matching estimate. No credentials in browser responses. Local operations cost zero |
| Race two reservations against insufficient credits | At most one succeeds. No negative available balance or duplicate ledger entry |
| Sandbox pending, failed, mismatched amount, replayed webhook and confirmation without webhook | Only server-verified UPI credits. Reconciliation restores missing credits. Confirm receipt and revenue |
| Refund with insufficient balance, approved refund, duplicate callback | Reject insufficient funds, reserve during verification and debit once after success. Investigate second distinct payment IDs with the gateway |
| CSV and XLSX reports including formula-like supplier names | Only selected company data, appropriate permissions, spreadsheet-safe cells and date filters |
| Run archive without purge, restore to disconnected infrastructure | Compare hashes and voucher links, confirm ledger totals and originals, verify active files remain available |

Keep evidence of provider, backup, worker, permissions and concurrent-request checks with the release approval. Do not include customer invoices or secrets in test artifacts.
