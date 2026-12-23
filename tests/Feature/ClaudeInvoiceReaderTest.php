<?php

namespace Tests\Feature;

use App\Services\ClaudeInvoiceReader;
use App\Services\InvoiceExtractor;
use GuzzleHttp\Client as GuzzleClient;
use GuzzleHttp\Handler\MockHandler;
use GuzzleHttp\HandlerStack;
use GuzzleHttp\Psr7\Response;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

class ClaudeInvoiceReaderTest extends TestCase
{
    private MockHandler $api;

    protected function setUp(): void
    {
        parent::setUp();
        Storage::fake('local');
        $image = imagecreatetruecolor(3000, 1500);
        ob_start();
        imagepng($image);
        Storage::disk('local')->put('bill.png', ob_get_clean());
        config(['services.anthropic.key' => 'test-key', 'purchase_imports.tesseract' => 'not-installed']);
        $this->api = new MockHandler;
        app()->instance('purchase.claude.transporter', new GuzzleClient(['handler' => HandlerStack::create($this->api)]));
    }

    private function reply(array $data, string $stop = 'end_turn'): void
    {
        $this->api->append(new Response(200, ['Content-Type' => 'application/json'], json_encode([
            'id' => 'msg_1', 'type' => 'message', 'role' => 'assistant', 'model' => 'claude-opus-5-5',
            'content' => [['type' => 'text', 'text' => json_encode($data)]], 'stop_reason' => $stop, 'stop_sequence' => null,
            'usage' => ['input_tokens' => 10, 'output_tokens' => 10],
        ])));
    }

    private function bill(): array
    {
        return ['supplier_name' => 'Demo', 'gstin' => '', 'invoice_number' => 'A10', 'invoice_date' => '2026-12-10',
            'grand_total' => '263', 'confidence' => 92,
            'items' => [['name' => 'Oil', 'quantity' => '5', 'unit' => 'PACK', 'rate' => '50', 'hsn_code' => '']]];
    }

    private function upload(): array
    {
        return ['path' => 'bill.png', 'ext' => 'png'];
    }

    public function test_auto_read_fills_fields_and_leaves_missing_values_out(): void
    {
        config(['purchase_imports.claude.auto' => true]);
        $this->reply($this->bill());

        $result = app(InvoiceExtractor::class)->extract($this->upload(), 1);

        $this->assertSame('A10', $result['invoice_number']);
        $this->assertSame(['name' => 'Oil', 'quantity' => '5', 'unit' => 'PACK', 'rate' => '50'], $result['items'][0]);
        $this->assertArrayNotHasKey('gstin', $result);
        $this->assertSame(92, $result['confidence']);

        $sent = json_decode((string) $this->api->getLastRequest()->getBody(), true);
        $this->assertSame('claude-opus-5-5', $sent['model']);
        $this->assertSame('json_schema', $sent['output_config']['format']['type']);
        $size = getimagesizefromstring(base64_decode($sent['messages'][0]['content'][0]['source']['data']));
        $this->assertSame([2200, 1100, 'image/jpeg'], [$size[0], $size[1], $size['mime']]);
    }

    public function test_cut_off_or_refused_answer_is_not_used(): void
    {
        foreach (['max_tokens', 'refusal'] as $stop) {
            $this->reply($this->bill(), $stop);
            try {
                app(ClaudeInvoiceReader::class)->read(Storage::disk('local')->path('bill.png'));
                $this->fail("A {$stop} answer was accepted.");
            } catch (\RuntimeException $e) {
                $this->assertStringContainsString($stop, $e->getMessage());
            }
        }
    }

    public function test_paid_read_again_uses_claude(): void
    {
        config(['purchase_imports.cloud' => ['claude' => ['url' => 'https://api.anthropic.com', 'key' => 'test-key']]]);
        $this->reply($this->bill());

        $result = app(InvoiceExtractor::class)->extract($this->upload(), 1, 'attempt-1', 'normal');

        $this->assertSame('263', $result['grand_total']);
    }

    public function test_nothing_is_sent_while_both_switches_are_off(): void
    {
        try {
            app(InvoiceExtractor::class)->extract($this->upload(), 1);
        } catch (\Throwable) {
            // Tesseract is deliberately missing here.
        }

        $this->assertNull($this->api->getLastRequest());
    }
}
