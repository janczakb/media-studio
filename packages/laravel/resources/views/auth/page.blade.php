@php
    $authBase = url(trim(config('media-studio.auth.prefix', 'studio/auth'), '/'));
    $locale = str_replace('_', '-', app()->getLocale());
    $authOptions = [
        'locale' => $locale,
        'localization' => ['bootstrap' => ['retry' => __('media-studio::pages.retry')]],
        'screen' => $screen,
        'token' => $token,
        'email' => $email,
        'prefix' => $authBase,
        'home' => url(config('media-studio.auth.home', 'studio')),
        'registration' => config('media-studio.auth.registration', false),
        'primaryColor' => config('media-studio.appearance.primary_color', '#0866ff'),
        'stylesheetUrl' => $authBase.'/assets/studio.css',
    ];
@endphp
<!doctype html>
<html lang="{{ $locale }}">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width,initial-scale=1">
    <meta name="csrf-token" content="{{ csrf_token() }}">
    <title>{{ __('media-studio::pages.account_title') }}</title>
    <style>html,body{margin:0;min-height:100%;background:#f7f7f8}#studio-auth{min-height:100dvh}</style>
</head>
<body>
<div id="studio-auth"></div>
<script type="module">
    const { mountStudioAuth } = await import({{ \Illuminate\Support\Js::from($authBase.'/assets/studio.js') }});
    mountStudioAuth(document.getElementById('studio-auth'), {{ \Illuminate\Support\Js::from($authOptions) }});
</script>
</body>
</html>
