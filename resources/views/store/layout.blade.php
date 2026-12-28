<!DOCTYPE html>
<html lang="en-IN">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title>{{ $title }}</title>
    @if ($description)<meta name="description" content="{{ $description }}">@endif
    @if ($noindex)<meta name="robots" content="noindex">@endif
    @if ($canonical)<link rel="canonical" href="{{ $canonical }}">@endif
    <meta name="theme-color" content="{{ $store->primary_color }}">
    <meta property="og:site_name" content="{{ $store->name }}">
    <meta property="og:title" content="{{ $title }}">
    @if ($description)<meta property="og:description" content="{{ $description }}">@endif
    @if ($canonical)<meta property="og:url" content="{{ $canonical }}">@endif
    @if ($share = $shareImage ?: ($banner ?: $logo))<meta property="og:image" content="{{ $share }}">@endif
    <meta property="og:type" content="{{ $shareImage ? 'product' : 'website' }}">
    @if ($store->search_console)<meta name="google-site-verification" content="{{ $store->search_console }}">@endif
    @if ($logo)<link rel="icon" href="{{ $logo }}">@endif
    @foreach (['store', $theme] as $sheet)<link rel="stylesheet" href="{{ asset("assets/storefront/$sheet.css") }}?v={{ substr((string) @md5_file(public_path("assets/storefront/$sheet.css")), 0, 10) }}">@endforeach

    <script defer src="{{ asset('assets/storefront/store.js') }}?v={{ substr((string) @md5_file(public_path('assets/storefront/store.js')), 0, 10) }}"></script>
    <style>:root{--brand:{{ $store->primary_color }};--on-brand:{{ \App\Support\StoreColor::textOn($store->primary_color) }};--brand-text:{{ \App\Support\StoreColor::readable($store->primary_color) }}}</style>
    @if ($schema)<script type="application/ld+json">{!! json_encode($schema, JSON_HEX_TAG | JSON_HEX_AMP | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES) !!}</script>@endif
    @if ($store->analytics_id && !$noindex)
        <script async src="https://www.googletagmanager.com/gtag/js?id={{ $store->analytics_id }}"></script>
        <script>window.dataLayer=window.dataLayer||[];function gtag(){dataLayer.push(arguments)}gtag('js',new Date());gtag('config','{{ $store->analytics_id }}');</script>
    @endif
</head>
<body class="theme-{{ $theme }}">
<a class="skip" href="#main">Skip to content</a>
@include('store.header')
<main id="main" class="@yield('main', 'wrap')">@yield('content')</main>
<footer class="foot" id="contact">
    <div class="wrap foot-row">
        <div class="foot-shop"><strong>{{ $store->name }}</strong>@if ($store->address)<p>{{ $store->address }}</p>@endif @if ($store->fssai)<p>FSSAI {{ $store->fssai }}</p>@endif</div>
        @if ($categories->isNotEmpty())<nav aria-label="Shop"><h2>Shop</h2>@foreach ($categories->take(5) as $category)<a href="{{ $store->categoryLink($category) }}">{{ $category->name }}</a>@endforeach<a href="{{ $store->link('products') }}">All products</a></nav>@endif
        <nav aria-label="Help"><h2>Help</h2><a href="{{ $store->link('track') }}">Track order</a>@if ($store->policy)<a href="{{ $store->link('policy') }}">Delivery and returns</a>@endif @if ($store->about)<a href="{{ $store->link('about') }}">About us</a>@endif</nav>
        @if ($store->phone || $store->whatsapp || $store->email)<div><h2>Contact</h2>
            @if ($store->phone)<a href="tel:{{ preg_replace('/[^\d+]/', '', $store->phone) }}">{{ $store->phone }}</a>@endif
            @if ($store->whatsapp)<a href="https://wa.me/91{{ $store->whatsapp }}" rel="noopener">WhatsApp</a>@endif
            @if ($store->email)<a href="mailto:{{ $store->email }}">{{ $store->email }}</a>@endif
        </div>@endif
    </div>
</footer>
<div class="toast" role="status" hidden><span></span><a href="{{ $store->link('cart') }}">View cart</a></div>
</body>
</html>
