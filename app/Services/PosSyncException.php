<?php

namespace App\Services;

use Illuminate\Http\JsonResponse;
use RuntimeException;

class PosSyncException extends RuntimeException
{
    public function __construct(public readonly string $reason, string $message, public readonly int $status = 409, public readonly array $details = [])
    {
        parent::__construct($message);
    }

    public function render(): JsonResponse
    {
        return response()->json([
            'reason' => $this->reason, 'message' => $this->getMessage(), 'details' => $this->details,
            'verified_at' => now()->toISOString(),
        ], $this->status)
            ->header('Cache-Control', 'private, no-store');
    }
}
