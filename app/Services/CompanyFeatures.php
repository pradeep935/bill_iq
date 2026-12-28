<?php

namespace App\Services;

use App\Models\CompanyFeature;
use Illuminate\Support\Facades\Schema;

/** Paid modules a company has. Only the Super Admin changes them. */
class CompanyFeatures
{
    public const ONLINE_STORE = 'online_store';

    /** False until the update's tables exist, so the rest of the app keeps working before the migration is run. */
    public static function ready(): bool
    {
        return Schema::hasTable('company_features');
    }

    public function get(int $businessId, string $feature): ?CompanyFeature
    {
        return self::ready() ? CompanyFeature::query()->where('business_id', $businessId)->where('feature', $feature)->first() : null;
    }

    public function enabled(int $businessId, string $feature): bool
    {
        return self::isOn($this->get($businessId, $feature));
    }

    public static function isOn(?CompanyFeature $row): bool
    {
        return $row && $row->enabled && (!$row->expires_on || $row->expires_on->toDateString() >= now()->toDateString());
    }

    public function limit(int $businessId, string $feature, string $key, mixed $default = null): mixed
    {
        return $this->get($businessId, $feature)?->limits[$key] ?? $default;
    }
}
