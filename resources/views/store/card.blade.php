@php($first = collect($card['options'])->firstWhere('in_stock', true) ?? $card['options'][0])
<article class="card">@include('store.picture')
    <div class="card-body"><h3><a href="{{ $card['url'] }}">{{ $card['name'] }}</a></h3><small>{{ $first['label'] }}</small>@include('store.price')@include('store.buy')</div>
</article>
