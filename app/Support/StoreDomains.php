<?php

namespace App\Support;

use App\Models\CompanyFeature;
use App\Models\OnlineStore;
use App\Services\CompanyFeatures;
use Illuminate\Support\Facades\Cache;

/**
 * A store can also be reached on the shop's own web address (www.theirshop.com). The Super Admin sets that address on the
 * company's online store feature. The store's normal link (/store/name) keeps working next to it.
 */
class StoreDomains
{
    /** One place for how an address is written: lower case, no http, no www, no path. Null when it is not an address. */
    public static function normalize(?string $value): ?string
    {
        $value = strtolower(trim((string) $value));
        $value = preg_replace('#^[a-z][a-z0-9+.-]*://#', '', $value);
        $value = preg_replace('#[/?\#].*$#', '', $value);
        $value = preg_replace('#^www\.#', '', rtrim($value, '.'));

        return preg_match('/^(?=.{4,190}$)([a-z0-9]([a-z0-9-]{0,61}[a-z0-9])?\.)+[a-z]{2,24}$/', $value) ? $value : null;
    }

    /** The addresses of Bill IQ itself. They can never be given to a store. */
    public static function appHosts(): array
    {
        $own = strtolower((string) parse_url((string) config('app.url'), PHP_URL_HOST));
        $more = array_filter(array_map('trim', explode(',', (string) env('STORE_RESERVED_HOSTS', ''))));

        return array_values(array_unique(array_filter([$own, preg_replace('#^www\.#', '', $own), 'localhost', '127.0.0.1', ...$more])));
    }

    /** True for Bill IQ's own addresses (and its plain "billiq.co.in" form when the app lives on app.billiq.co.in). */
    public static function reserved(string $domain): bool
    {
        foreach (self::appHosts() as $host) {
            $bare = preg_replace('#^(www|app)\.#', '', $host);
            if (in_array($domain, [$host, $bare, 'www.' . $bare, 'app.' . $bare], true)) {
                return true;
            }
        }

        return false;
    }

    /** The store name (slug) for a web address, or null when the address is not a store's own. Kept for a few minutes. */
    public static function slugFor(string $host): ?string
    {
        $host = self::normalize($host) ?? '';
        if ($host === '' || self::reserved($host)) {
            return null;
        }

        return Cache::remember(self::key($host), 300, function () use ($host) {
            try {
                if (!CompanyFeatures::ready()) {
                    return '';
                }
                $feature = CompanyFeature::query()->where('feature', CompanyFeatures::ONLINE_STORE)->where('limits->domain', $host)->first();
                if (!CompanyFeatures::isOn($feature)) {
                    return '';
                }

                return (string) OnlineStore::query()->where('business_id', $feature->business_id)->value('slug');
            } catch (\Throwable) {
                return '';
            }
        }) ?: null;
    }

    public static function forget(?string ...$domains): void
    {
        foreach (array_filter($domains) as $domain) {
            Cache::forget(self::key($domain));
        }
    }

    private static function key(string $host): string
    {
        return 'store-domain:' . $host;
    }
}
