<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class OnlineStore extends Model
{
    public const THEMES = ['fresh' => 'Fresh', 'classic' => 'Classic', 'style' => 'Style', 'living' => 'Home & Living', 'beauty' => 'Beauty'];

    /** The colour a theme starts with. The shop can choose any other. */
    public const THEME_COLORS = ['fresh' => '#0b5d2e', 'classic' => '#0b3f9e', 'style' => '#cf1f5c', 'living' => '#7d4512', 'beauty' => '#6b2a9b'];

    protected $guarded = [];

    protected $casts = [
        'is_published' => 'boolean', 'cod_enabled' => 'boolean', 'upi_enabled' => 'boolean',
        'delivery_charge' => 'decimal:2', 'free_delivery_above' => 'decimal:2', 'minimum_order' => 'decimal:2',
    ];

    /** The shop's own web address, when the Super Admin has given it one. */
    public function domain(): ?string
    {
        return $this->domainValue ??= (\App\Support\StoreDomains::normalize(\App\Models\CompanyFeature::query()->where('business_id', $this->business_id)
            ->where('feature', \App\Services\CompanyFeatures::ONLINE_STORE)->first()?->limits['domain'] ?? null) ?: '');
    }

    private ?string $domainValue = null;

    /** The address a page is shown on right now: the shop's own address when the visitor came by it, otherwise Bill IQ's. */
    public function link(string $path = ''): string
    {
        $tail = $path === '' ? '' : '/' . ltrim($path, '/');
        $host = request()->getHost();
        if ($this->domain() && in_array($host, [$this->domain(), 'www.' . $this->domain()], true)) {
            return request()->getSchemeAndHttpHost() . $tail;
        }

        return url('/store/' . $this->slug . $tail);
    }

    /** The address of the page being shown, in the same form link() gives, so the two can be compared. */
    public function currentLink(): string
    {
        $host = request()->getHost();
        if ($this->domain() && in_array($host, [$this->domain(), 'www.' . $this->domain()], true)) {
            $path = request()->getPathInfo();
            $prefix = '/store/' . $this->slug;

            return request()->getSchemeAndHttpHost() . (str_starts_with($path, $prefix) ? substr($path, strlen($prefix)) : $path);
        }

        return url()->current();
    }

    /** The address search engines should list: the shop's own when it has one. */
    public function publicLink(string $path = ''): string
    {
        return $this->domain() ? 'https://' . $this->domain() . ($path === '' ? '' : '/' . ltrim($path, '/')) : $this->link($path);
    }

    public function categoryLink(object $category): string
    {
        return $this->link('c/' . $category->id . '-' . \App\Services\StorefrontService::slug($category->name));
    }

    /** @return string[] PIN codes served; empty means everywhere. */
    public function pincodeList(): array
    {
        preg_match_all('/\b\d{6}\b/', (string) $this->pincodes, $found);

        return array_values(array_unique($found[0]));
    }
}
