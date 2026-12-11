<!DOCTYPE html>
<html lang="{{ str_replace('_', '-', app()->getLocale()) }}">
    <head>
        <meta charset="utf-8">
        <meta name="viewport" content="width=device-width, initial-scale=1, maximum-scale=1">

        <title inertia>{{ config('app.name') }}</title>

        <meta name="application-name" content="{{ config('app.name') }}">

        <!-- Favicons -->
        <link rel="apple-touch-icon" sizes="180x180" href="/public-files/branding/apple-touch-icon.png">
        <link rel="icon" type="image/png" sizes="32x32" href="/public-files/branding/favicon-32x32.png">
        <link rel="icon" type="image/png" sizes="16x16" href="/public-files/branding/favicon-16x16.png">
        <link rel="manifest" href="/public-files/branding/site.webmanifest">
        <link rel="shortcut icon" href="/public-files/branding/favicon.ico">
        <meta name="msapplication-TileColor" content="#8050ff">
        <meta name="msapplication-config" content="/public-files/branding/browserconfig.xml">
        <meta name="theme-color" content="#8050ff">

        <!-- Scripts -->
        @routes
        @vite(\Nwidart\Modules\Module::getAssets())
        @inertiaHead
    </head>
    <body class="font-sans antialiased">
        @inertia
    </body>
</html>
