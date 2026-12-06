<?php

namespace App\Services;

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * The plans sold on the website (billiq.co.in/pricing), so the app lists the same ones.
 * Quarterly has no column of its own, so its price and months live in feature_limits.
 */
class PlanCatalog
{
    public const TRIAL_DAYS = 7;

    /** key => [name, price, months] */
    public const PLANS = ['monthly' => ['Monthly', 349, 1], 'quarterly' => ['Quarterly', 999, 3], 'yearly' => ['Yearly', 3499, 12]];

    /** Makes sure Free Trial, Monthly, Quarterly and Yearly exist. Existing plans are left as they are. */
    public static function ensure(): void
    {
        if (!Schema::hasTable('subscription_plans')) {
            return;
        }
        self::id('Free Trial', 0, 0);
        foreach (self::PLANS as [$name, $price, $months]) {
            self::id($name, $price, $months);
        }
    }

    /** Id of the plan with this name (created when missing). */
    public static function id(string $name, int $price, int $months): int
    {
        $found = DB::table('subscription_plans')->whereRaw('lower(name) = ?', [strtolower($name)])->value('id');
        if ($found) {
            return (int) $found;
        }

        return (int) DB::table('subscription_plans')->insertGetId([
            'name' => $name,
            'monthly_price' => $months === 1 ? $price : 0,
            'yearly_price' => $months === 12 ? $price : 0,
            'trial_days' => self::TRIAL_DAYS,
            'feature_limits' => $months === 3 ? json_encode(['price' => $price, 'months' => 3]) : null,
            'created_at' => now(), 'updated_at' => now(),
        ]);
    }
}
