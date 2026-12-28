@if ($categories->isNotEmpty())
<div class="sec"><h2>Top categories</h2><a href="{{ $store->link('products') }}">View all</a></div>
<nav class="rooms" aria-label="Shop by category">@foreach ($categories->take(5) as $category)<a href="{{ $store->categoryLink($category) }}"><span>@if ($categoryImages[$category->id] ?? null)<img src="{{ $categoryImages[$category->id] }}" alt="">@else @include('store.icon', ['icon' => \App\Services\StorefrontService::categoryIcon($category->name)])@endif</span>{{ $category->name }}</a>@endforeach</nav>
@endif
