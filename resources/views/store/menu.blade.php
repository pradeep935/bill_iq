{{-- The whole menu for small screens. Works without scripts. --}}
<details class="menu"><summary aria-label="Menu">@include('store.icon', ['icon' => 'menu'])</summary>
    <nav aria-label="Menu"><a href="{{ $store->link() }}">Home</a>@if ($bestOffer)<a href="{{ $store->link('products?offers=1') }}">Offers</a>@endif
        @foreach ($categories as $category)<a href="{{ $store->categoryLink($category) }}">{{ $category->name }}</a>@endforeach
        <a href="{{ $store->link('products') }}">All products</a><a href="{{ $store->link('track') }}">Track order</a>@if ($store->about)<a href="{{ $store->link('about') }}">About us</a>@endif<a href="#contact">Contact</a></nav>
</details>
