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
        // The website plans have the same features, so no limits. Only the untouched defaults are changed.
        DB::table('subscription_plans')
            ->whereIn(DB::raw('lower(name)'), ['free trial', 'monthly', 'quarterly', 'yearly'])
            ->where('user_limit', 1)->where('branch_limit', 1)->where('warehouse_limit', 1)->where('invoice_limit', 0)
            ->update(['user_limit' => 0, 'branch_limit' => 0, 'warehouse_limit' => 0, 'updated_at' => now()]);
    }

    /** Free trial length set on the Free Trial plan (falls back to 7). */
    public static function trialDays(): int
    {
        if (!Schema::hasTable('subscription_plans')) {
            return self::TRIAL_DAYS;
        }
        $days = DB::table('subscription_plans')->whereRaw('lower(name) = ?', ['free trial'])->value('trial_days');

        return $days === null ? self::TRIAL_DAYS : (int) $days;
    }

    /** Prices the website shows. A plan that is inactive or has no price is left out, so the website hides it. */
    public static function websitePrices(): array
    {
        self::ensure();
        $out = ['trial_days' => self::trialDays(), 'monthly' => 0, 'quarterly' => 0, 'yearly' => 0];
        foreach (DB::table('subscription_plans')->where('status', 'active')->get() as $p) {
            $name = strtolower($p->name);
            if ($name === 'monthly') {
                $out['monthly'] = (float) $p->monthly_price;
            } elseif ($name === 'yearly') {
                $out['yearly'] = (float) $p->yearly_price;
            } elseif ($name === 'quarterly') {
                $f = json_decode((string) $p->feature_limits, true);
                $out['quarterly'] = (float) ($f['price'] ?? 0);
            }
        }

        return $out;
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
