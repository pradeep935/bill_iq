@if ($bestOffer || $store->offer_title)
<a class="offer" href="{{ $store->link($bestOffer ? 'products?offers=1' : 'products') }}"><div><strong>{{ $store->offer_title ?: "Save up to {$bestOffer}%" }}</strong>@if ($store->offer_text)<p>{{ $store->offer_text }}</p>@endif<span class="btn">See offers @include('store.icon', ['icon' => 'arrow'])</span></div>@if ($offerImage)<img src="{{ $offerImage }}" alt="">@endif</a>
@endif
