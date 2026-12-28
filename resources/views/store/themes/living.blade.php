{{-- Furniture and decor: promises, then big category pictures. --}}
@include('store.highlights')
@include('store.parts.rooms')
@include('store.parts.featured', ['label' => 'For your home'])
@include('store.parts.offer')
@include('store.parts.on-offer')
