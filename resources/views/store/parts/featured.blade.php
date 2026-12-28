<section><div class="sec"><h2>{{ $label }}</h2><a href="{{ $store->link('products') }}">View all</a></div>
    @if ($cards->isEmpty())<p class="empty">Products are being added. Please come back soon.</p>@endif
    <div class="grid">@foreach ($cards as $card)@include('store.card')@endforeach</div></section>
