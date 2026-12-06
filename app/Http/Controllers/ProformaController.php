<?php

namespace App\Http\Controllers;

use App\Http\Requests\QuotationRequest;
use App\Models\Branch;
use App\Models\Warehouse;
use App\Services\InvoiceDocumentRenderer;
use App\Services\ProformaService;
use App\Services\WhatsAppShareService;
use Illuminate\Http\Request;
use Inertia\Inertia;

class ProformaController extends Controller
{
    public function __construct(private ProformaService $proformas)
    {
    }

    public function index()
    {
        if ($redirect = AppController::guardPage('sales')) {
            return $redirect;
        }

        return Inertia::render('Sales/Proforma', ['page' => 'proforma', 'title' => 'Proforma Invoices']);
    }

    public function list(Request $request)
    {
        $this->allow();

        return response()->json($this->proformas->list($request->all()));
    }

    public function references()
    {
        $this->allow();
        $businessId = AppController::businessId();

        return response()->json([
            'branches' => Branch::query()->where('business_id', $businessId)->where('status', 'active')->orderBy('name')->get(['id', 'name']),
            'warehouses' => Warehouse::query()->where('business_id', $businessId)->where('status', 'active')->orderBy('id')->get(['id', 'branch_id', 'name']),
        ]);
    }

    public function show(int $proforma)
    {
        $this->allow();

        return response()->json(['proforma' => $this->proformas->present($this->proformas->find($proforma))]);
    }

    public function save(QuotationRequest $request, ?int $proforma = null)
    {
        $this->allow();
        $row = $this->proformas->save($request->validated(), $proforma);

        return response()->json(['message' => "Proforma {$row->quotation_number} saved.", 'proforma' => $this->proformas->present($row)], $proforma ? 200 : 201);
    }

    public function preview(QuotationRequest $request, InvoiceDocumentRenderer $renderer, ?int $proforma = null)
    {
        $this->allow();

        return response($renderer->renderSalesInvoice($this->proformas->preview($request->validated(), $proforma)))->header('Content-Type', 'text/html; charset=UTF-8');
    }

    public function status(Request $request, int $proforma)
    {
        $this->allow();
        $data = $request->validate(['status' => ['required', 'in:sent,accepted,cancelled']]);
        $row = $this->proformas->setStatus($proforma, $data['status']);

        return response()->json(['message' => "Proforma {$row->quotation_number} updated.", 'proforma' => $this->proformas->present($row)]);
    }

    public function invoice(int $proforma)
    {
        $this->allow();
        $voucher = $this->proformas->convertToInvoice($proforma);

        return response()->json(['message' => 'Draft invoice made. Check it, then post it.', 'sale' => ['id' => $voucher->id, 'invoice_number' => $voucher->invoice_number]], 201);
    }

    public function print(int $proforma, InvoiceDocumentRenderer $renderer)
    {
        $this->allow();

        return response($renderer->renderSalesInvoice($this->proformas->document($this->proformas->find($proforma))));
    }

    public function pdf(int $proforma, InvoiceDocumentRenderer $renderer)
    {
        $this->allow();

        return $renderer->salesInvoicePdf($this->proformas->document($this->proformas->find($proforma)));
    }

    public function whatsapp(Request $request, int $proforma, WhatsAppShareService $whatsApp)
    {
        $this->allow();
        $data = $request->validate(['whatsapp_number' => ['nullable', 'string', 'max:20']]);

        return response()->json($whatsApp->quotationShare($this->proformas->find($proforma), $data['whatsapp_number'] ?? null));
    }

    private function allow(): void
    {
        abort_unless(AppController::canOpen('sales'), 403);
    }
}
