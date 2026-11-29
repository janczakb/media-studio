<!doctype html>
<html lang="{{ str_replace('_', '-', app()->getLocale()) }}">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <meta name="csrf-token" content="{{ csrf_token() }}">
    <title>Media Studio</title>
    <style>
        html, body { margin: 0; height: 100%; overflow: hidden; }
        #media-studio { height: 100dvh; }
    </style>
</head>
<body>
<div id="media-studio"></div>
<script type="module">
    const options = {{ \Illuminate\Support\Js::from($studioOptions) }};
    const { createHttpTransport, mountMediaStudio } = await import(options.moduleUrl);
    mountMediaStudio(document.getElementById('media-studio'), {
        syncUrl: true,
        locale: options.locale,
        stylesheetUrl: options.stylesheetUrl,
        user: options.user,
        branding: options.branding,
        transport: createHttpTransport({
            baseUrl: options.baseUrl,
            csrfToken: () => document.querySelector('meta[name="csrf-token"]').content,
        }),
    });
</script>
</body>
</html>
