{{-- Grocery: categories and promises first, the offer stands beside the products. --}}
@include('store.parts.circles')
@include('store.highlights')
<div class="feature">@include('store.parts.offer')@include('store.parts.featured', ['label' => 'Featured products'])</div>
@include('store.parts.on-offer')
