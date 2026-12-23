<?php

namespace App\Services;

use Anthropic\Client;
use GuzzleHttp\Client as GuzzleClient;

/** Reads one supplier invoice page with Claude and returns the fields InvoiceExtractor uses. */
class ClaudeInvoiceReader
{
    private const HEADER = ['supplier_name', 'gstin', 'mobile', 'billing_address', 'invoice_number', 'invoice_date',
        'taxable_amount', 'cgst_amount', 'sgst_amount', 'igst_amount', 'round_off', 'grand_total'];

    private const ITEM = ['name', 'hsn_code', 'packing', 'quantity', 'unit', 'rate', 'discount_value', 'gst_rate', 'line_total'];

    private const PROMPT = <<<'TEXT'
This is one page of a supplier's purchase invoice from India. It may be printed or handwritten, in English or Hindi.
Copy what is printed or written on the page into the given fields. These figures are checked against the paper invoice and then posted to stock and accounts, so never calculate, guess or correct a value: if something is missing or unreadable, return an empty string for it.
- supplier_name and gstin belong to the seller who issued the invoice, not to the buyer.
- invoice_date as YYYY-MM-DD. Indian dates are written day first.
- Amounts, quantities and rates as plain numbers without currency signs or thousands separators.
- quantity and unit as billed (for example 16 and PCS). packing is the pack size, for example 500ml.
- rate is the price per billed unit before tax. discount_value is the line discount in rupees, not a percentage.
- gst_rate is the total GST percentage of the line (CGST plus SGST, or IGST).
- One entry in items for every product line, in the order shown. Totals and tax rows are not items.
- confidence is 0 to 100: how sure you are that the quantities, rates and totals were read correctly.
TEXT;

    public function read(string $path): array
    {
        $client = new Client(
            apiKey: (string) config('services.anthropic.key'),
            requestOptions: [
                'transporter' => app()->bound('purchase.claude.transporter')
                    ? app('purchase.claude.transporter') : new GuzzleClient(['timeout' => 120]),
                'maxRetries' => 1,
            ],
        );

        $message = $client->beta->messages->create(
            model: config('purchase_imports.claude.model'),
            maxTokens: 16000,
            messages: [['role' => 'user', 'content' => [
                ['type' => 'image', 'source' => ['type' => 'base64', 'media_type' => 'image/jpeg', 'data' => base64_encode($this->jpeg($path))]],
                ['type' => 'text', 'text' => self::PROMPT],
            ]]],
            outputConfig: ['effort' => 'medium', 'format' => ['type' => 'json_schema', 'schema' => $this->schema()]],
            fallbacks: 'default',
            betas: ['server-side-fallback-2026-07-01'],
        );

        // A refused or cut-off answer must not become a half-filled invoice.
        if ($message->stopReason !== 'end_turn') {
            throw new \RuntimeException('Invoice could not be read: '.$message->stopReason);
        }
        $json = '';
        foreach ($message->content as $block) {
            if ($block->type === 'text') {
                $json .= $block->text;
            }
        }
        $data = json_decode($json, true, 32, JSON_THROW_ON_ERROR);
        $filled = fn ($row) => array_filter($row, fn ($value) => is_scalar($value) && trim((string) $value) !== '');

        $result = $filled(array_intersect_key($data, array_flip(self::HEADER)));
        $result['items'] = array_values(array_filter(array_map(
            fn ($item) => $filled(array_intersect_key($item, array_flip(self::ITEM))), $data['items'] ?? [])));
        $result['confidence'] = max(0, min(100, (int) ($data['confidence'] ?? 0)));

        return $result;
    }

    /** Upright, at most 2200px, without camera metadata or the original file name. */
    private function jpeg(string $path): string
    {
        $image = @imagecreatefromstring(file_get_contents($path));
        if (! $image) {
            throw new \RuntimeException('Unable to decode the selected page.');
        }
        // Phones store the photo sideways and note the turn in EXIF, which re-encoding drops.
        $turn = function_exists('exif_read_data') ? [3 => 180, 6 => -90, 8 => 90][@exif_read_data($path)['Orientation'] ?? 0] ?? 0 : 0;
        if ($turn) {
            $image = imagerotate($image, $turn, 0);
        }
        $width = imagesx($image);
        $height = imagesy($image);
        $scale = min(1, 2200 / max($width, $height));
        // Copy onto white so a transparent PNG does not turn black.
        $page = imagecreatetruecolor((int) round($width * $scale), (int) round($height * $scale));
        imagefill($page, 0, 0, imagecolorallocate($page, 255, 255, 255));
        imagecopyresampled($page, $image, 0, 0, 0, 0, imagesx($page), imagesy($page), $width, $height);
        ob_start();
        imagejpeg($page, null, 85);

        return ob_get_clean();
    }

    private function schema(): array
    {
        $strings = fn (array $keys) => array_fill_keys($keys, ['type' => 'string']);
        $item = ['type' => 'object', 'properties' => $strings(self::ITEM), 'required' => self::ITEM, 'additionalProperties' => false];

        return ['type' => 'object', 'additionalProperties' => false,
            'properties' => $strings(self::HEADER) + ['items' => ['type' => 'array', 'items' => $item], 'confidence' => ['type' => 'integer']],
            'required' => [...self::HEADER, 'items', 'confidence']];
    }
}
