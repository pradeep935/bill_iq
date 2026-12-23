<?php

return [
    'enabled' => env('PURCHASE_IMPORTS_ENABLED', false),
    'archive' => env('PURCHASE_ARCHIVE_DISK'),
    'connection' => env('PURCHASE_IMPORT_QUEUE', 'invoice_database'),
    'tesseract' => env('PURCHASE_TESSERACT', 'tesseract'),
    'pdfinfo' => env('PURCHASE_PDFINFO', 'pdfinfo'),
    'pdftotext' => env('PURCHASE_PDFTOTEXT', 'pdftotext'),
    'pdftoppm' => env('PURCHASE_PDFTOPPM', 'pdftoppm'),
    'defaults' => [
        'mb' => 10, 'pages' => 10, 'confidence' => 85, 'rate_change' => 5,
        'recognize' => true, 'prepare_products' => true, 'convert' => true,
        'mode' => 'local', 'retention_days' => 0, 'permissions' => [],
    ],
    // Reads photos with Claude, using the same ANTHROPIC_API_KEY as Ask BillIQ. Both switches are off by default.
    'claude' => [
        'model' => env('PURCHASE_CLAUDE_MODEL', 'claude-opus-5-5'),
        // true: read every upload with Claude straight away (no Tesseract, no credits; the key owner pays).
        'auto' => env('PURCHASE_CLAUDE_AUTO_READ', false),
    ],
    'cloud' => [
        // Paid "read again" from the review screen.
        'claude' => ['url' => 'https://api.anthropic.com', 'key' => env('PURCHASE_CLAUDE_ENABLED', false) ? env('ANTHROPIC_API_KEY') : null],
        'primary' => ['url' => env('PURCHASE_OCR_URL'), 'key' => env('PURCHASE_OCR_KEY')],
        'fallback' => ['url' => env('PURCHASE_OCR_FALLBACK_URL'), 'key' => env('PURCHASE_OCR_FALLBACK_KEY')],
    ],
    'gateway' => ['url' => env('PURCHASE_UPI_URL'), 'key' => env('PURCHASE_UPI_KEY'), 'secret' => env('PURCHASE_UPI_WEBHOOK_SECRET')],
];
