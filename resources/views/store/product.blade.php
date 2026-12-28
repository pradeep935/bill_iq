@extends('store.layout')
@section('content')
<nav class="crumbs" aria-label="Breadcrumb"><a href="{{ $store->link() }}">Home</a> / @if ($card['category'])<a href="{{ $store->categoryLink((object) $card['category']) }}">{{ $card['category']['name'] }}</a> / @endif<span>{{ $card['name'] }}</span></nav>
<div class="detail">
    <div class="pics">
        @forelse ($card['images'] as $image)<img src="{{ $image }}" alt="{{ $card['name'] }}" @if (!$loop->first) loading="lazy" @endif>@empty<span class="no-pic">{{ mb_strtoupper(mb_substr($card['name'], 0, 1)) }}</span>@endforelse
    </div>
    <div>
        @if ($card['brand'])<p class="maker">{{ $card['brand'] }}</p>@endif
        <h1>{{ $card['name'] }}</h1>
        <form method="post" action="{{ $store->link('cart') }}" data-add>
            @csrf<input type="hidden" name="product_id" value="{{ $card['id'] }}"><input type="hidden" name="add" value="1">
            @php($chosen = collect($card['options'])->firstWhere('in_stock', true)['key'] ?? null)
            <fieldset class="sizes"><legend>Choose size</legend>
                @foreach ($card['options'] as $option)
                <label class="size"><input type="radio" name="option" value="{{ $option['key'] }}" @checked($option['key'] === $chosen) @disabled(!$option['in_stock']) required><span>{{ $option['label'] }}</span><b>₹{{ number_format($option['display'], 2) }}</b>@if ($option['mrp'] && $option['mrp'] > $option['display'])<s>₹{{ number_format($option['mrp'], 2) }}</s>@endif @if ($option['off'])<i class="off">{{ $option['off'] }}% off</i>@endif @if (!$option['in_stock'])<em>Out of stock</em>@endif</label>
                @endforeach
            </fieldset>
            <p class="fine">Prices include GST.</p>
            @if ($card['in_stock'])<div class="buy"><label>Quantity <input type="number" name="count" value="1" min="1" max="99" required></label><button class="btn">Add to cart</button></div>@endif
        </form>
        @include('store.highlights')
        @if ($card['description'])<h2>About this product</h2><p class="text">{{ $card['description'] }}</p>@endif
    </div>
</div>
@if ($more->isNotEmpty())<h2>You may also like</h2><div class="grid">@foreach ($more as $card)@include('store.card')@endforeach</div>@endif
@endsection
