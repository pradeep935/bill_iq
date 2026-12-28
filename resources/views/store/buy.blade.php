@if (!$card['in_stock'])
<span class="out">Out of stock</span>
@elseif (count($card['options']) > 1)
<a class="btn quiet" href="{{ $card['url'] }}" aria-label="Choose size of {{ $card['name'] }}">Choose size</a>
@else
<form method="post" action="{{ $store->link('cart') }}" data-add>@csrf<input type="hidden" name="product_id" value="{{ $card['id'] }}"><input type="hidden" name="option" value="{{ $first['key'] }}"><input type="hidden" name="count" value="1"><input type="hidden" name="add" value="1"><button class="btn" aria-label="Add {{ $card['name'] }} to cart">Add to cart</button></form>
@endif
