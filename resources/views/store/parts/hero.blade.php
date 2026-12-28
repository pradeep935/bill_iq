@php($shots = $banner ? collect() : $cards->pluck('image')->filter()->take(3)->values())
<section @class(['hero', 'has-pic' => $banner, 'has-shots' => $shots->isNotEmpty()])>
    @if ($banner)<img class="hero-pic" src="{{ $banner }}" alt="" fetchpriority="high">@endif
    <div class="wrap"><div class="hero-text"><h1>{{ $store->headline ?: $store->name }}</h1>@if ($store->tagline)<p>{{ $store->tagline }}</p>@endif<a class="btn" href="{{ $store->link('products') }}">Shop now @include('store.icon', ['icon' => 'arrow'])</a></div>
        @if ($shots->isNotEmpty())<div class="shots">@foreach ($shots as $shot)<img src="{{ $shot }}" alt="">@endforeach</div>@endif</div>
</section>
