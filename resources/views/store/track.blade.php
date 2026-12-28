@extends('store.layout')
@section('content')
<div class="narrow">
    <h1>Track your order</h1>
    @if ($errors->any())<p class="alert" role="alert">{{ $errors->first() }}</p>@endif
    <form method="post" action="{{ $store->link('track') }}" class="stack">@csrf
        <label>Order number<input name="order_number" value="{{ old('order_number') }}" placeholder="WEB-1001" required maxlength="30" autocapitalize="characters"></label>
        <label>Mobile number used for the order<input name="mobile" value="{{ old('mobile') }}" inputmode="tel" autocomplete="tel" required maxlength="20"></label>
        <button class="btn">Find order</button>
    </form>
</div>
@endsection
