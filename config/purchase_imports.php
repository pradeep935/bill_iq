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
    'cloud' => [
        'primary' => ['url' => env('PURCHASE_OCR_URL'), 'key' => env('PURCHASE_OCR_KEY')],
        'fallback' => ['url' => env('PURCHASE_OCR_FALLBACK_URL'), 'key' => env('PURCHASE_OCR_FALLBACK_KEY')],
    ],
    'gateway' => ['url' => env('PURCHASE_UPI_URL'), 'key' => env('PURCHASE_UPI_KEY'), 'secret' => env('PURCHASE_UPI_WEBHOOK_SECRET')],
];
