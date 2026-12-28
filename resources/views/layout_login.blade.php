<?php $version = config('app.asset_version') ?: (is_file($loginCss = public_path('assets/css/login.css')) ? filemtime($loginCss) : time()); ?>
<!DOCTYPE html>
<html>
<head>
    <title>Bill IQ Login</title>
    <meta charset="utf-8">
    <meta name=viewport content="initial-scale=1">
    <meta name="theme-color" content="#2457d6">
    <meta name="mobile-web-app-capable" content="yes">
    <meta name="apple-mobile-web-app-capable" content="yes">
    <meta name="apple-mobile-web-app-title" content="Bill IQ">
    <link rel="manifest" href="{{ url('/manifest.webmanifest') }}">
    <link rel="apple-touch-icon" href="{{ url('/assets/images/billiq-app-192.png') }}">
    @php $buildManifest = public_path('build/manifest.json'); @endphp
    @if (config('pos.offline_enabled') && is_file($buildManifest) && !is_file(public_path('hot')))
        @php
            $offlineVersion = hash('sha256', md5_file($buildManifest)
                . md5_file(public_path('pos-service-worker.js'))
                . md5_file(public_path('pos-offline.html'))
                . md5_file(public_path('manifest.webmanifest')));
        @endphp
        <meta name="pos-service-worker" content="{{ url('/pos-service-worker.js') }}?v={{ $offlineVersion }}">
    @endif
    <link rel="icon" type="image/svg+xml" href="{{url('/assets/images/billiq-favicon.svg')}}">
    <link rel="stylesheet" type="text/css" href="{{url('assets/plugins/bootstrap/css/bootstrap.min.css')}}" />
    {{-- The font is loaded without blocking: a slow or blocked fonts.googleapis.com must never keep the login page white. --}}
    <link rel="preconnect" href="https://fonts.googleapis.com">
    <link rel="stylesheet" href="https://fonts.googleapis.com/css2?family=Inter:wght@300;400;500;600;700&display=swap" media="print" onload="this.media='all'">
    <link rel="stylesheet" type="text/css" href="{{url('/assets/css/login.css?v='.$version)}}">
</head>

<body>
    @yield('content')
    <script type="text/javascript">
        var base_url = "{{url('/')}}";
    </script>
    @yield('footer_scripts')
</body>

</html>
