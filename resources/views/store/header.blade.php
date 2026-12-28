<header class="top">
    <div class="strip"><div class="wrap">
        @if ($store->free_delivery_above > 0)<span>@include('store.icon', ['icon' => 'truck'])Free delivery above ₹{{ number_format((float) $store->free_delivery_above) }}</span>@endif
        @if ($store->phone)<a href="tel:{{ preg_replace('/[^\d+]/', '', $store->phone) }}">@include('store.icon', ['icon' => 'phone']){{ $store->phone }}</a>@endif
        @if ($store->email)<a class="wide-only" href="mailto:{{ $store->email }}">@include('store.icon', ['icon' => 'mail']){{ $store->email }}</a>@endif
        @if ($store->policy)<a class="wide-only end" href="{{ $store->link('policy') }}">Delivery and returns</a>@endif
    </div></div>
    <div class="wrap top-row">@include('store.menu')@include('store.brand')@include('store.search')@include('store.cart-link')<a class="btn wide-only" href="{{ $store->link('track') }}">Track order</a></div>
    <div class="wrap bar wide-only">
        @if ($categories->isNotEmpty() && in_array($theme, ['fresh', 'classic'], true))<details class="all"><summary class="btn">@include('store.icon', ['icon' => 'menu'])All categories</summary><nav aria-label="All categories">@foreach ($categories as $category)<a href="{{ $store->categoryLink($category) }}">{{ $category->name }}</a>@endforeach</nav></details>@endif
        <nav class="links" aria-label="Main">
            <a href="{{ $store->link() }}" @if (request()->routeIs('store.home')) aria-current="page" @endif>Home</a>
            @foreach ($categories->take(5) as $category)<a href="{{ $store->categoryLink($category) }}" @if (($current->id ?? null) === $category->id) aria-current="page" @endif>{{ $category->name }}</a>@endforeach
            @if ($bestOffer)<a href="{{ $store->link('products?offers=1') }}" @if ($onOffer ?? false) aria-current="page" @endif>Offers <span class="off">{{ $bestOffer }}% off</span></a>@endif
            @if ($store->about)<a href="{{ $store->link('about') }}">About us</a>@endif
            <a href="#contact">Contact</a>
        </nav>
    </div>
</header>
