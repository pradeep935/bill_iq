@if ($categories->isNotEmpty())
<nav class="tiles" aria-label="Shop by category">
    @foreach ($categories->take($categories->count() > 8 ? 7 : 8) as $category)<a href="{{ $store->categoryLink($category) }}"><span>@if ($categoryImages[$category->id] ?? null)<img src="{{ $categoryImages[$category->id] }}" alt="">@else @include('store.icon', ['icon' => \App\Services\StorefrontService::categoryIcon($category->name)])@endif</span>{{ $category->name }}</a>@endforeach
    @if ($categories->count() > 8)<a href="{{ $store->link('products') }}"><span>@include('store.icon', ['icon' => 'menu'])</span>All products</a>@endif
</nav>
@endif
