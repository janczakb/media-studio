<!doctype html>
<html lang="{{ str_replace('_', '-', app()->getLocale()) }}">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width,initial-scale=1">
    <title>{{ __($limited ? 'media-studio::pages.try_again' : ($sessionExpired ? 'media-studio::pages.refresh_session' : 'media-studio::pages.collection_unavailable')) }}</title>
    <style nonce="{{ $nonce }}">body{margin:0;padding:32px 20px;background:#fafafa;color:#202124;font:16px/1.5 system-ui,sans-serif}main{max-width:480px;margin:12vh auto;background:white;border:1px solid #e4e4e7;border-radius:16px;padding:28px}h1{font-size:24px;margin-top:0}p{color:#667085}a{color:#2551ba;text-underline-offset:3px}a:focus-visible{outline:3px solid #2551ba;outline-offset:3px}</style>
</head>
<body>
<main>
    @if ($limited)
        <h1>{{ __('media-studio::pages.try_again') }}</h1>
        <p>{{ __('media-studio::pages.limited_message') }}</p>
        <a href="{{ $collectionUrl }}">{{ __('media-studio::pages.back_to_collection') }}</a>
    @elseif ($sessionExpired)
        <h1>{{ __('media-studio::pages.refresh_session') }}</h1>
        <p>{{ __('media-studio::pages.session_expired') }}</p>
        <a href="{{ $collectionUrl }}">{{ __('media-studio::pages.open_collection') }}</a>
    @else
        <h1>{{ __('media-studio::pages.collection_unavailable') }}</h1>
        <p>{{ __('media-studio::pages.collection_unavailable_message') }}</p>
    @endif
</main>
</body>
</html>
