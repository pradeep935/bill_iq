<?php

namespace App\Http\Requests;

use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class BulkPurchasePaymentRequest extends FormRequest
{
    public function authorize(): bool
    {
        return $this->user() && ($this->user()->isSuperAdmin() || $this->user()->isAdmin());
    }

    public function rules(): array
    {
        return [
            'purchase_ids' => ['required', 'array', 'min:1', 'max:200'],
            'purchase_ids.*' => ['integer', 'distinct'],
            'payment_date' => ['required', 'date'],
            'payment_mode' => ['required', Rule::in(['cash', 'bank_transfer', 'upi', 'card', 'cheque', 'wallet'])],
            'cash_bank_account_id' => ['required', 'integer'],
            'reference_number' => ['nullable', 'string', 'max:255'],
            'remarks' => ['nullable', 'string', 'max:2000'],
        ];
    }
}
