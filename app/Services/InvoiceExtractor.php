<?php

namespace App\Services;

use Illuminate\Support\Arr;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Storage;
use PhpOffice\PhpSpreadsheet\IOFactory;
use Symfony\Component\Process\Process;

class InvoiceExtractor
{
    private const HEADERS = [
        'supplier_name' => 'supplier|supplier name|vendor|विक्रेता', 'gstin' => 'gstin|gst no|जीएसटी नंबर',
        'mobile' => 'mobile|phone', 'billing_address' => 'address|supplier address|पता',
        'invoice_number' => 'invoice number|invoice no|bill no|बिल नंबर', 'invoice_date' => 'invoice date|date|दिनांक',
        'taxable_amount' => 'taxable amount|taxable', 'cgst_amount' => 'cgst|cgst amount',
        'sgst_amount' => 'sgst|sgst amount', 'igst_amount' => 'igst|igst amount', 'round_off' => 'round off|roundoff',
        'grand_total' => 'grand total|invoice total|net amount|कुल राशि',
    ];

    private const ITEMS = [
        'name' => 'name|product|product name|item name|item|description|विवरण|वस्तु',
        'hsn_code' => 'hsn|hsn code', 'packing' => 'pack|packing|packing size|size',
        'quantity' => 'qty|quantity|मात्रा', 'unit' => 'unit|purchase unit|uom|इकाई',
        'rate' => 'purchase rate|price|rate|दर', 'discount_value' => 'discount|discount amount|छूट',
        'gst_rate' => 'gst rate|gst|tax rate', 'line_total' => 'line total|amount|राशि',
    ];

    private function run(string $name, array $args): string
    {
        $process = new Process([config('purchase_imports.'.$name), ...$args]);
        $process->setTimeout(35);
        $process->mustRun();

        return $process->getOutput();
    }

    public function pages(string $path, string $ext, int $limit): int
    {
        if ($ext === 'pdf') {
            if (file_get_contents($path, false, null, 0, 5) !== '%PDF-') {
                return 0;
            }
            try {
                preg_match('/^Pages:\s+(\d+)/mi', $this->run('pdfinfo', [$path]), $match);

                return (int) ($match[1] ?? 0);
            } catch (\Throwable) {
                // Some hosts provide only pdftotext. It emits one form feed per PDF page.
                return substr_count($this->run('pdftotext', ['-l', $limit + 1, $path, '-']), "\f");
            }
        }
        if (in_array($ext, ['xlsx', 'xls'])) {
            if ($ext === 'xlsx') {
                $zip = new \ZipArchive;
                if ($zip->open($path) !== true) {
                    return 0;
                }
                $size = 0;
                for ($i = 0; $i < $zip->numFiles; $i++) {
                    $size += $zip->statIndex($i)['size'];
                    if ($size > 32000000 || $i > 2000) {
                        return 0;
                    }
                }
                $zip->close();
            }
            $sheets = IOFactory::createReader(ucfirst($ext))->listWorksheetInfo($path);
            foreach ($sheets as $sheet) {
                if ($sheet['totalRows'] > 1000 || $sheet['totalColumns'] > 60) {
                    return 0;
                }
            }

            return count($sheets);
        }
        if ($ext === 'csv') {
            $sample = file_get_contents($path);

            return ! str_contains($sample, "\0") && mb_check_encoding($sample, 'UTF-8') && str_contains($sample, ',') && ! str_starts_with(ltrim($sample), '<') ? 1 : 0;
        }
        $info = @getimagesize($path);
        $types = ['jpg' => IMAGETYPE_JPEG, 'jpeg' => IMAGETYPE_JPEG, 'png' => IMAGETYPE_PNG, 'webp' => IMAGETYPE_WEBP];
        if (! $info || $info[0] * $info[1] > 24000000 || $info[2] !== ($types[$ext] ?? 0)) {
            return 0;
        }

        return function_exists('imagecreatefromstring') && ! @imagecreatefromstring(file_get_contents($path)) ? 0 : 1;
    }

    public function extract(array $file, int $page, ?string $cloudKey = null, string $mode = 'local'): array
    {
        $path = Storage::disk('local')->path($file['path']);
        $ext = $file['ext'];
        if ($ext === 'csv') {
            $rows = [];
            $stream = fopen($path, 'rb');
            while (($row = fgetcsv($stream, 0, ',', '"', '')) !== false) {
                if (count($rows) >= 1000 || count($row) > 60) {
                    throw new \RuntimeException;
                }
                $rows[] = $row;
            }
            fclose($stream);

            return $this->table($rows);
        }
        if (in_array($ext, ['xlsx', 'xls'])) {
            $reader = IOFactory::createReader(ucfirst($ext));
            $reader->setReadDataOnly(true);
            $reader->setLoadSheetsOnly([$reader->listWorksheetNames($path)[$page - 1]]);
            $book = $reader->load($path);
            try {
                return $this->table($book->getSheet(0)->toArray(null, false, false));
            } finally {
                $book->disconnectWorksheets();
            }
        }
        $temp = null;
        $auto = ! $cloudKey && $mode !== 'manual' && config('purchase_imports.claude.auto') && config('services.anthropic.key');
        try {
            if ($ext === 'pdf') {
                $args = ['-f', $page, '-l', $page];
                if (! $cloudKey && ! $auto && $mode !== 'manual') {
                    $text = trim($this->run('pdftotext', [...$args, '-layout', $path, '-']));
                    if (mb_strlen($text) > 30) {
                        return $this->text($text);
                    }
                }
                $temp = dirname($path).'/'.bin2hex(random_bytes(16));
                $this->run('pdftoppm', [...$args, '-singlefile', '-scale-to', '2200', '-png', $path, $temp]);
                $path = $temp.'.png';
            }
            if ($cloudKey) {
                return $this->cloud($path, $cloudKey, $mode);
            }
            if ($auto) {
                return app(ClaudeInvoiceReader::class)->read($path);
            }
            $tsv = $this->run('tesseract', [$path, 'stdout', '-l', 'eng+hin', 'tsv']);
            $lines = $scores = [];
            foreach (explode("\n", $tsv) as $row) {
                $cols = explode("\t", trim($row), 12);
                if (count($cols) !== 12 || $cols[0] !== '5') {
                    continue;
                }
                $lines[implode('-', array_slice($cols, 1, 4))][] = $cols[11];
                $scores[] = (float) $cols[10];
            }

            return $this->text(implode("\n", array_map(fn ($line) => implode(' ', $line), $lines)),
                $scores ? (int) round(array_sum($scores) / count($scores)) : 0);
        } finally {
            if ($temp && is_file($temp.'.png')) {
                unlink($temp.'.png');
            }
        }
    }

    private function cloud(string $path, string $key, string $mode): array
    {
        // Only pixels from this page leave the server. Discard camera metadata and original filenames.
        $image = imagecreatefromstring(file_get_contents($path));
        if (! $image) {
            throw new \RuntimeException('Unable to decode the selected page.');
        }
        ob_start();
        try {
            if (! imagepng($image)) {
                throw new \RuntimeException('Unable to prepare the selected page.');
            }
            $pixels = ob_get_contents();
        } finally {
            ob_end_clean();
            unset($image);
        }
        foreach (config('purchase_imports.cloud') as $name => $provider) {
            if (! $provider['key'] || ! str_starts_with((string) $provider['url'], 'https://')) {
                continue;
            }
            try {
                if ($name === 'claude') {
                    $result = app(ClaudeInvoiceReader::class)->read($path);
                } else {
                    $response = Http::withToken($provider['key'])->withoutRedirecting()->timeout(30)
                        ->withHeaders(['Idempotency-Key' => $key])->attach('page', $pixels, 'page.png', ['Content-Type'=>'image/png'])
                        ->post($provider['url'], ['languages' => 'eng+hin', 'mode' => $mode]);
                    if (! $response->successful()) {
                        continue;
                    }
                    $result = $response->json();
                }
                if (! is_array($result)) {
                    continue;
                }
                $clean = Arr::only($result, array_keys(self::HEADERS));
                $clean['items'] = array_map(fn ($r) => Arr::only($r, array_keys(self::ITEMS)), $result['items'] ?? []);
                if (count($clean['items']) > 300 || (! array_filter($clean['items'], fn ($item) => filled($item['name'] ?? null)) &&
                    ! filled($clean['invoice_number'] ?? null) && ! is_numeric($clean['grand_total'] ?? null))) {
                    continue;
                }
                foreach ([Arr::except($clean, 'items'), ...$clean['items']] as $row) {
                    foreach ($row as $value) {
                        if (! is_scalar($value) && $value !== null) {
                            throw new \RuntimeException;
                        }
                    }
                }
                $clean['confidence'] = is_numeric($result['confidence'] ?? null) ? max(0, min(100, (int) $result['confidence'])) : null;

                return $clean;
            } catch (\Throwable) {
                // Never persist a provider response, credential or exception body in logs.
            }
        }
        throw new \RuntimeException('Extraction unavailable');
    }

    public function table(array $rows): array
    {
        $out = ['items' => [], 'confidence' => null];
        $keys = [];
        foreach ($rows as $row) {
            $row = array_map(fn ($v) => trim((string) $v), $row);
            if (! array_filter($row, 'strlen')) {
                continue;
            }
            $columns = [];
            foreach ($row as $i => $cell) {
                $label = mb_strtolower(trim(str_replace(["\xEF\xBB\xBF", '_', '%', ':', '.'], ['', ' ', '', '', ''], $cell)));
                foreach (self::HEADERS + self::ITEMS as $key => $labels) {
                    if (in_array($label, explode('|', $labels), true)) {
                        $columns[$i] = $key;
                    }
                }
            }
            if (in_array('name', $columns, true) && in_array('quantity', $columns, true)) {
                $keys = $columns;
                $out['columns'] = $keys;

                continue;
            }
            if (isset($columns[0], self::HEADERS[$columns[0]]) && count(array_filter($row, 'strlen')) === 2) {
                $values = array_values(array_filter($row, 'strlen'));
                if (isset($out[$columns[0]]) && $out[$columns[0]] !== $values[1]) {
                    $out['conflict'] = true;
                }
                $out[$columns[0]] = $values[1];

                continue;
            }
            $item = [];
            foreach ($keys as $i => $key) {
                if (($row[$i] ?? '') === '') {
                    continue;
                }
                if (isset(self::HEADERS[$key])) {
                    if (isset($out[$key]) && $out[$key] !== $row[$i]) {
                        $out['conflict'] = true;
                    }
                    $out[$key] ??= $row[$i];
                } else {
                    $item[$key] = $row[$i];
                }
            }
            if (! $item) {
                continue;
            }
            if (in_array($item['name'] ?? '', ['〃', '"', 'ditto', 'वही'], true) && $out['items']) {
                $item['name'] = $out['items'][array_key_last($out['items'])]['name'] ?? null;
                $item['ditto'] = true;
            }
            $out['items'][] = $item;
        }
        $out['raw'] = mb_substr(implode("\n", array_map(fn ($r) => implode(' | ', $r), $rows)), 0, 30000);
        if (! empty($out['invoice_date']) && preg_match('~^(\d{1,2})[./-](\d{1,2})[./-](\d{4})$~', $out['invoice_date'], $parts)
            && checkdate((int) $parts[2], (int) $parts[1], (int) $parts[3])) {
            $out['invoice_date'] = sprintf('%04d-%02d-%02d', $parts[3], $parts[2], $parts[1]);
        }

        return $out;
    }

    public function text(string $text, ?int $confidence = null): array
    {
        $rows = [];
        foreach (preg_split('/\R/u', mb_substr($text, 0, 30000)) as $line) {
            $line = trim($line);
            foreach (self::HEADERS as $key => $labels) {
                if (preg_match('/^(?:'.$labels.')\.?\s*[:#-]?\s+(.+)$/iu', $line, $match)) {
                    $rows[] = [explode('|', $labels)[0], trim($match[1])];

                    continue 2;
                }
            }
            if (preg_match('/^(.+?)\s+(\d+(?:\.\d+)?)\s+([\p{L}\p{M}]+)\s+(\d+(?:\.\d+)?)\s+(\d+(?:\.\d+)?)$/u', $line, $m)) {
                $rows[] = ['name', 'qty', 'unit', 'rate', 'amount'];
                $rows[] = array_slice($m, 1);
            } else {
                $rows[] = preg_split('/\s{2,}|\t|\|/u', $line);
            }
        }
        $data = $this->table($rows);
        $data['raw'] = mb_substr($text, 0, 30000);
        $data['confidence'] = $confidence;

        return $data;
    }
}
