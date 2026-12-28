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

    /** The only place that knows where a store lives, so a store's own domain can be added here later. */
    public function link(string $path = ''): string
    {
        return url('/store/' . $this->slug . ($path === '' ? '' : '/' . ltrim($path, '/')));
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
