<?php

namespace App\Http\Controllers;

use App\Models\SalesDebitNote;
use App\Models\SalesReturnVoucher;
use App\Services\NoteDocumentRenderer;
use App\Services\SalesAdjustmentNoteService;
use Illuminate\Http\Request;
use Inertia\Inertia;

/** Amount-only credit notes and debit notes on customers, against a posted invoice. */
class SalesNoteController extends Controller
{
    public function __construct(private SalesAdjustmentNoteService $notes)
    {
    }

    public function index()
    {
        if ($redirect = AppController::guardPage('sales-returns')) {
            return $redirect;
        }

        return Inertia::render('Sales/SalesNotes', ['page' => 'sales-notes', 'title' => 'Credit / Debit Notes', 'role_id' => AppController::roleId()]);
    }

    public function list(Request $request)
    {
        abort_unless(AppController::canOpen('sales-returns'), 403);

        return response()->json(['notes' => $this->notes->list($request->only(['search', 'type']))]);
    }

    public function searchInvoices(Request $request)
    {
        abort_unless(AppController::canOpen('sales-returns'), 403);
        $search = trim((string) $request->query('q', ''));

        return response()->json(mb_strlen($search) < 2 ? [] : $this->notes->searchInvoices($search));
    }

    public function invoice(int $sale)
    {
        abort_unless(AppController::canOpen('sales-returns'), 403);

        return response()->json($this->notes->invoice($sale));
    }

    public function storeCredit(Request $request)
    {
        $this->authorizeWrite();
        $note = $this->notes->createCreditNote($this->validated($request));

        return response()->json(['message' => "Credit note {$note->credit_note_number} saved.", 'note' => $this->notes->presentCredit($note)], 201);
    }

    public function storeDebit(Request $request)
    {
        $this->authorizeWrite();
        $note = $this->notes->createDebitNote($this->validated($request));

        return response()->json(['message' => "Debit note {$note->debit_note_number} saved.", 'note' => $this->notes->presentDebit($note)], 201);
    }

    public function reverseDebit(Request $request, int $note)
    {
        $this->authorizeWrite();
        $data = $request->validate(['remarks' => ['required', 'string', 'max:500']]);
        $note = $this->notes->reverseDebitNote($this->debitNote($note), $data['remarks']);

        return response()->json(['message' => "Debit note {$note->debit_note_number} reversed.", 'note' => $this->notes->presentDebit($note)]);
    }

    public function printCredit(int $note, NoteDocumentRenderer $renderer)
    {
        abort_unless(AppController::canOpen('sales-returns'), 403);
        $query = SalesReturnVoucher::query()->whereKey($note);
        AppController::applyTenantScope($query, 'sales_return_vouchers');

        return response($renderer->salesCredit($query->firstOrFail()));
    }

    public function printDebit(int $note, NoteDocumentRenderer $renderer)
    {
        abort_unless(AppController::canOpen('sales-returns'), 403);

        return response($renderer->salesDebit($this->debitNote($note)));
    }

    private function validated(Request $request): array
    {
        return $request->validate([
            'sales_voucher_id' => ['required', 'integer'],
            'note_date' => ['required', 'date'],
            'reason' => ['required', 'string', 'max:500'],
            'remarks' => ['nullable', 'string', 'max:2000'],
            'lines' => ['required', 'array', 'min:1', 'max:250'],
            'lines.*.sales_item_id' => ['required', 'integer'],
            'lines.*.amount' => ['required', 'numeric', 'gt:0', 'max:999999999'],
            'lines.*.description' => ['nullable', 'string', 'max:255'],
        ], ['lines.required' => 'Enter an amount on at least one line.', 'lines.*.amount.gt' => 'Amount must be more than zero.']);
    }

    private function debitNote(int $id): SalesDebitNote
    {
        return SalesDebitNote::query()->where('business_id', AppController::businessId())->whereKey($id)->firstOrFail();
    }

    private function authorizeWrite(): void
    {
        abort_unless(AppController::canOpen('sales-returns') && AppController::roleId() !== 3, 403);
    }
}
