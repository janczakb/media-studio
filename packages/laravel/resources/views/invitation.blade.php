<!doctype html>
<html lang="{{ str_replace('_', '-', app()->getLocale()) }}">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width,initial-scale=1">
    <title>{{ __('media-studio::pages.invitation') }}</title>
</head>
<body>
<main>
    <h1>{{ __('media-studio::pages.invitation') }}</h1>
    <p>{{ __('media-studio::pages.invited_as', ['role' => __('media-studio::pages.role_'.$role)]) }}</p>
    <form method="post">
        @csrf
        <button type="submit">{{ __('media-studio::pages.accept_invitation') }}</button>
    </form>
</main>
</body>
</html>
