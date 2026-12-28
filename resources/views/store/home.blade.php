@extends('store.layout')
@section('main', 'full')
@section('content')
@include('store.parts.hero')
<div class="wrap">@include("store.themes.$theme")</div>
@if ($store->about)<section class="about"><div class="wrap"><h2>About {{ $store->name }}</h2><p>{{ \Illuminate\Support\Str::limit($store->about, 260) }}</p><a href="{{ $store->link('about') }}">Read more</a></div></section>@endif
@endsection
