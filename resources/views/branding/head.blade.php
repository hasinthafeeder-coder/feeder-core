@php
    $portalName = trim((string) ($portalName ?? 'Feeder')) ?: 'Feeder';
    $pageTitle = $pageTitle ?? trim($__env->yieldContent('title'));
    $portalFavicon = match ($portalName) {
        \Feeder\Core\Support\Branding\PortalBrand::ADMIN => 'assets/images/fav-admin.png',
        \Feeder\Core\Support\Branding\PortalBrand::SUPPLIER => 'assets/images/fav-supplier.png',
        \Feeder\Core\Support\Branding\PortalBrand::RESELLER => 'assets/images/fav-reseller.png',
        default => null,
    };
@endphp
@if ($portalFavicon)
<link rel="icon" type="image/png" href="{{ asset($portalFavicon) }}">
@else
<link rel="icon" href="{{ asset('favicon.ico') }}" sizes="any">
<link rel="icon" type="image/png" sizes="32x32" href="{{ asset('assets/images/favicon-32x32.png') }}">
<link rel="icon" type="image/png" sizes="16x16" href="{{ asset('assets/images/favicon.png') }}">
@endif
<link rel="apple-touch-icon" href="{{ asset('assets/images/apple-touch-icon.png') }}">
<title>{{ \Feeder\Core\Support\Branding\DocumentTitle::make($pageTitle, $portalName) }}</title>
@if (! empty($includeBrandingCss))
<link rel="stylesheet" href="{{ asset('assets/css/feeder-branding.css') }}">
@endif
