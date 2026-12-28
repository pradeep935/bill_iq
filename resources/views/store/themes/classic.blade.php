{{-- Electronics and general store: straight to the products, offers after them. --}}
@include('store.parts.circles')
@include('store.highlights')
@include('store.parts.featured', ['label' => 'Our products'])
@include('store.parts.offer')
@include('store.parts.on-offer')
