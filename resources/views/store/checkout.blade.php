@extends('store.layout')
@section('content')
<h1>Checkout</h1>
@if ($errors->any())<div class="alert" role="alert">@foreach ($errors->all() as $error)<p>{{ $error }}</p>@endforeach</div>@endif
<form method="post" action="{{ $store->link('checkout') }}" class="split" onsubmit="var b=this.querySelector('.place');setTimeout(function(){b.disabled=true},0)">
    @csrf
    <input type="hidden" name="submission_key" value="{{ $submissionKey }}"><input type="hidden" name="agreed_total" value="{{ $cart['grand_total'] }}">
    <div class="trap" aria-hidden="true"><label>Website <input name="website" tabindex="-1" autocomplete="off"></label></div>
    <div class="fields">
        <h2>Where should we deliver?</h2>
        <label>Full name<input name="customer_name" value="{{ old('customer_name') }}" required maxlength="120" autocomplete="name"></label>
        <label>Mobile number<input name="mobile" value="{{ old('mobile') }}" required inputmode="tel" maxlength="16" autocomplete="tel"></label>
        <label class="full">Email (optional)<input type="email" name="email" value="{{ old('email') }}" maxlength="255" autocomplete="email"></label>
        <label class="full">House, street and area<textarea name="address" rows="2" required minlength="8" maxlength="500" autocomplete="street-address">{{ old('address') }}</textarea></label>
        <label>City<input name="city" value="{{ old('city') }}" required maxlength="100" autocomplete="address-level2"></label>
        <label>PIN code<input name="pincode" value="{{ old('pincode') }}" required inputmode="numeric" pattern="[1-9][0-9]{5}" maxlength="6" autocomplete="postal-code"></label>
        @if ($states->isNotEmpty())<label class="full">State<select name="state_id" required><option value="">Choose state</option>@foreach ($states as $state)<option value="{{ $state->id }}" @selected((int) old('state_id') === (int) $state->id)>{{ $state->name }}</option>@endforeach</select></label>@endif
        <label class="full">Note for the shop (optional)<input name="note" value="{{ old('note') }}" maxlength="500"></label>
        <fieldset class="full sizes"><legend>How will you pay?</legend>@foreach ($payments as $key => $label)<label class="size"><input type="radio" name="payment_method" value="{{ $key }}" required @checked(old('payment_method', array_key_first($payments)) === $key)><span>{{ $label }}</span></label>@endforeach</fieldset>
    </div>
    <aside class="box"><h2>Your order</h2><ul class="mini">@foreach ($cart['lines'] as $line)<li><span>{{ $line['product']->name }} <small>{{ $line['option']['label'] }} × {{ $line['count'] }}</small></span><b>₹{{ number_format($line['line_total'], 2) }}</b></li>@endforeach</ul>
        @include('store.totals', ['items' => $cart['items_total'], 'delivery' => $cart['delivery'], 'grand' => $cart['grand_total']])
        <button class="btn wide place">Place order</button><p class="fine">The shop confirms every order before sending it.</p></aside>
</form>
@endsection
