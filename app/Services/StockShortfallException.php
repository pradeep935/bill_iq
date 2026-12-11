<?php

namespace App\Services;

use Illuminate\Validation\ValidationException;

class StockShortfallException extends ValidationException
{
    public function __construct(string $message, public readonly array $stock)
    {
        parent::__construct(ValidationException::withMessages(['quantity' => $message])->validator);
    }
}
