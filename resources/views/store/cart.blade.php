@extends('store.layout')
@section('content')
<h1>Your cart</h1>
@if ($cart['removed'])<p class="alert">Some items are no longer sold and were left out.</p>@endif
@foreach ($cart['problems'] as $problem)<p class="alert" role="alert">{{ $problem }}</p>@endforeach
@if (!$cart['lines'])
<p class="empty">Your cart is empty. <a href="{{ $store->link('products') }}">See all products</a>.</p>
@else
<div class="split">
    <ul class="lines">
        @foreach ($cart['lines'] as $line)
        <li>
            <a class="thumb" href="{{ $line['url'] }}" tabindex="-1" aria-hidden="true">@if ($line['image'])<img src="{{ $line['image'] }}" alt="">@else<span class="no-pic">{{ mb_strtoupper(mb_substr($line['product']->name, 0, 1)) }}</span>@endif</a>
            <div><a href="{{ $line['url'] }}">{{ $line['product']->name }}</a><small>{{ $line['option']['label'] }} · ₹{{ number_format($line['unit_total'], 2) }}</small>
                <div class="line-forms">
                    <form method="post" action="{{ $store->link('cart') }}">@csrf<input type="hidden" name="product_id" value="{{ $line['product']->id }}"><input type="hidden" name="option" value="{{ $line['option']['key'] }}"><input type="number" name="count" value="{{ $line['count'] }}" min="0" max="99" aria-label="Quantity of {{ $line['product']->name }}" onchange="this.form.submit()"><button class="link">Update</button></form>
                    <form method="post" action="{{ $store->link('cart') }}">@csrf<input type="hidden" name="product_id" value="{{ $line['product']->id }}"><input type="hidden" name="option" value="{{ $line['option']['key'] }}"><input type="hidden" name="count" value="0"><button class="link" aria-label="Remove {{ $line['product']->name }}">Remove</button></form>
                </div>
            </div>
            <b>₹{{ number_format($line['line_total'], 2) }}</b>
        </li>
        @endforeach
    </ul>
    <aside class="box">@include('store.totals', ['items' => $cart['items_total'], 'delivery' => $cart['delivery'], 'grand' => $cart['grand_total']])
        @if (!$cart['problems'])<a class="btn wide" href="{{ $store->link('checkout') }}">Go to checkout</a>@endif
        <a class="more" href="{{ $store->link('products') }}">Add more items</a></aside>
</div>
@endif
@endsection
