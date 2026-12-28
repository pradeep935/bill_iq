@extends('store.layout')
@section('content')
<div class="list-head">
    <h1>{{ $search !== '' ? 'Results for “' . $search . '”' : $heading }}</h1>
    <form>@if ($search !== '')<input type="hidden" name="q" value="{{ $search }}">@endif @if ($onOffer)<input type="hidden" name="offers" value="1">@endif<label>Sort by <select name="sort" onchange="this.form.submit()"><option value="featured">Popular</option><option value="new" @selected($sort === 'new')>Newest</option><option value="name" @selected($sort === 'name')>Name</option></select></label><noscript><button>Sort</button></noscript></form>
</div>
@if ($cards->isEmpty())<p class="empty">No products found. Try another word or <a href="{{ $store->link('products') }}">see all products</a>.</p>@endif
<div class="grid">@foreach ($cards as $card)@include('store.card')@endforeach</div>
@if ($page->hasPages())
<nav class="pages" aria-label="Pages">
    @if ($page->previousPageUrl())<a class="btn quiet" rel="prev" href="{{ $page->previousPageUrl() }}">Previous</a>@endif
    <span>Page {{ $page->currentPage() }} of {{ $page->lastPage() }}</span>
    @if ($page->nextPageUrl())<a class="btn quiet" rel="next" href="{{ $page->nextPageUrl() }}">Next</a>@endif
</nav>
@endif
@endsection
