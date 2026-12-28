@extends('store.layout')
@section('content')
@php($says = ['new' => ['Order received', 'The shop will confirm it soon.'], 'accepted' => ['Order confirmed', 'The shop is packing your items.'], 'billed' => ['Order packed', 'It will be sent soon.'], 'dispatched' => ['On the way', 'Your order has left the shop.'], 'delivered' => ['Delivered', 'Thank you for shopping with us.'], 'cancelled' => ['Order cancelled', 'Please contact the shop if you have a question.']][$order->status])
<section class="status"><h1>{{ $says[0] }}</h1><p>{{ $says[1] }}</p><p>Order number <b>{{ $order->order_number }}</b>. Save this page to check your order later.</p>
    @if ($store->whatsapp)<a class="btn quiet" rel="noopener" href="https://wa.me/91{{ $store->whatsapp }}?text={{ rawurlencode("Hello, my order number is {$order->order_number}, total ₹" . number_format((float) $order->grand_total, 2) . '.') }}">Message the shop on WhatsApp</a>@endif</section>
<div class="split">
    <div>
        <ul class="mini big">@foreach ($order->items as $item)<li><span>{{ $item->product_name }} <small>{{ $item->option_label }} × {{ $item->count }}</small></span><b>₹{{ number_format((float) $item->line_total, 2) }}</b></li>@endforeach</ul>
        @include('store.totals', ['items' => (float) $order->items_total, 'delivery' => (float) $order->delivery_charge, 'grand' => (float) $order->grand_total])
        <p>Payment: {{ $order->payment_method === 'cod' ? 'Cash on delivery' : 'UPI' }}</p>
    </div>
    @if ($upi)<aside class="box pay"><h2>Pay ₹{{ number_format((float) $order->grand_total, 2) }} by UPI</h2>@if ($qr)<img src="{{ $qr }}" alt="UPI QR code" width="200" height="200">@endif<p>{{ $upi }}</p><a class="btn wide" href="{{ $upiLink }}">Open UPI app</a><p class="fine">The shop checks the payment before sending your order. If you have already paid, do not pay again.</p></aside>@endif
</div>
@endsection
