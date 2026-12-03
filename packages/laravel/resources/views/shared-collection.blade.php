<!doctype html>
<html lang="{{ str_replace('_', '-', app()->getLocale()) }}">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width,initial-scale=1">
    <title>{{ $share->title }}</title>
    <meta property="csp-nonce" nonce="{{ $nonce }}">
    <link rel="icon" href="{{ route('media-studio.shared.asset', ['file' => 'studio-mark.svg']) }}" type="image/svg+xml">
    @unless ($locked)
    <script nonce="{{ $nonce }}">
        document.documentElement.dataset.portalJs = "";
        try {
            if (localStorage.getItem('fms.shared.layout') === 'list') {
                document.documentElement.dataset.portalLayout = 'list';
            }
        } catch {}
    </script>
    @endunless
    @include('media-studio::shared-portal-styles')
</head>
@php
    $folders = $locked ? [] : array_filter($page['items'], fn ($item) => $item['kind'] === 'folder');
    $showSidebar = !$locked && ($parent || $folders !== []);
@endphp
<body class="{{ $locked ? 'portal-locked' : ($showSidebar ? '' : 'portal-compact') }}">
@if (!$locked)
    <aside class="portal-rail" aria-label="FLEX Media Studio">
        <a class="rail-home" href="{{ $collectionUrl }}" aria-label="{{ __('media-studio::pages.collection') }}">
            <img width="24" height="24" src="{{ route('media-studio.shared.asset', ['file' => 'studio-mark.svg']) }}" alt="">
        </a>
    </aside>
    @if ($showSidebar)<aside class="portal-sidebar">
        <div class="sidebar-heading">{{ $portalName ?: __('media-studio::pages.shared_collection') }}</div>
        <div class="portal-folder-slot">
        <nav id="portal-folder-fallback" aria-label="{{ __('media-studio::pages.collection_navigation') }}">
            <a href="{{ $collectionUrl }}" @if (!$parent) aria-current="page" @endif>
                @include('media-studio::shared-portal-icon', ['icon' => 'folder'])
                {{ __('media-studio::pages.collection') }}
            </a>
            @if ($parent)
                <div class="sidebar-folder" aria-current="page">
                    @include('media-studio::shared-portal-icon', ['icon' => 'folder'])
                    <span>{{ $folderName }}</span>
                </div>
            @endif
            @foreach ($folders as $folder)
                <a class="sidebar-folder" href="{{ $collectionUrl.'?'.http_build_query(['parent' => $folder['id']]) }}">
                    @include('media-studio::shared-portal-icon', ['icon' => 'folder'])
                    <span>{{ $folder['name'] }}</span>
                </a>
            @endforeach
        </nav>
        <div class="portal-folder-startup" aria-hidden="true"><span></span><span></span><span></span></div>
        <div id="portal-folder-tree"></div>
        </div>
        @if ($portalIntro)<p class="client-intro">{{ $portalIntro }}</p>@endif
        @include('media-studio::shared-portal-folder-tree')
    </aside>@endif
@endif
<main class="portal-main" @unless ($locked) data-folder-path="{{ json_encode($folderPath, JSON_THROW_ON_ERROR) }}" data-share-revision="{{ $share->revision }}" data-current-parent="{{ $parent }}" @endunless>
    <div class="portal-header">
    @unless ($locked)
        <nav class="portal-breadcrumb" id="portal-breadcrumb" aria-label="{{ __('media-studio::pages.collection_navigation') }}">
            @if ($portalName)<span class="portal-brand">{{ $portalName }}</span><span class="portal-brand" aria-hidden="true">/</span>@endif
            <a href="{{ $collectionUrl }}">{{ __('media-studio::pages.collection') }}</a>
            @if ($parent)<span aria-hidden="true">/</span><span aria-current="page">{{ $folderName }}</span>@endif
        </nav>
    @endunless
    <header class="portal-toolbar">
        <div class="portal-title">
            <h1 id="portal-heading" tabindex="-1">{{ $folderName ?? $share->title }}</h1>
            @unless ($locked)<span class="portal-count" id="portal-count">{{ count($page['items']) }}</span>@endunless
        </div>
        @unless ($locked)
            <div class="portal-tools">
                @if ($share->allow_upload) @include('media-studio::shared-portal-upload') @endif
                @if ($share->allow_download && $share->allow_archive)
                    <a class="control" id="portal-archive" href="{{ route('media-studio.shared.archive', array_filter(['token' => $token, 'parent' => $parent])) }}">
                        @include('media-studio::shared-portal-icon', ['icon' => 'download'])
                        {{ __($parent ? 'media-studio::pages.download_folder' : 'media-studio::pages.download_collection') }}
                    </a>
                @endif
                <div class="layout-picker" id="portal-layout">
                    @foreach (['grid', 'list'] as $layout)
                        <button type="button" class="control icon-only" data-layout="{{ $layout }}" disabled aria-pressed="{{ $layout === 'grid' ? 'true' : 'false' }}" aria-label="{{ __('media-studio::pages.'.$layout.'_view') }}" title="{{ __('media-studio::pages.'.$layout.'_view') }}">
                            @include('media-studio::shared-portal-icon', ['icon' => $layout])
                        </button>
                    @endforeach
                </div>
            </div>
        @endunless
    </header>
    </div>
    @unless ($locked)<div class="portal-content">
        @if ($portalIntro)<p class="client-intro mobile-intro">{{ $portalIntro }}</p>@endif
    @endunless
    @if (session('media-studio-share-success'))
        <p class="status" role="status">{{ session('media-studio-share-success') }}</p>
    @endif
    @if (session('media-studio-share-error') || $errors->any())
        <div class="status error" role="alert">
            @if (session('media-studio-share-error'))<p>{{ session('media-studio-share-error') }}</p>@endif
            @foreach ($errors->all() as $error)<p>{{ $error }}</p>@endforeach
        </div>
    @endif
    @if ($locked)
        <section class="panel lock">
            <p>{{ __('media-studio::pages.password_protected') }}</p>
            <form method="post" action="{{ route('media-studio.shared.unlock', ['token' => $token]) }}">
                @csrf
                <label>{{ __('media-studio::pages.password') }}<input type="password" name="password" required maxlength="128" autocomplete="current-password"></label>
                <button type="submit">{{ __('media-studio::pages.open_collection') }}</button>
            </form>
        </section>
    @else
        @if ($share->allow_download && $share->allow_archive && config('media-studio.downloads.background_enabled', false))
            <form class="actions" id="portal-archive-job" method="post" action="{{ route('media-studio.shared.archive-create', ['token' => $token]) }}">
                @csrf
                @if ($parent)<input type="hidden" name="parent" value="{{ $parent }}">@endif
                <button type="submit" class="control">{{ __($parent ? 'media-studio::pages.prepare_folder_archive' : 'media-studio::pages.prepare_collection_archive') }}</button>
            </form>
        @endif
        <div class="portal-files" id="portal-files">
            @foreach ($page['items'] as $item)
                @php
                    $isFolder = $item['kind'] === 'folder';
                    $url = $isFolder ? $collectionUrl.'?'.http_build_query(['parent' => $item['id']]) : $item['previewUrl'];
                    $extension = pathinfo($item['name'], PATHINFO_EXTENSION);
                    $title = !$isFolder && $extension !== '' ? pathinfo($item['name'], PATHINFO_FILENAME) : $item['name'];
                    $media = $item['previewMimeType'] ?? $item['mimeType'] ?? '';
                @endphp
                <article class="portal-entry" data-entry-id="{{ $item['id'] }}">
                    @if ($url)
                        <a class="portal-card" href="{{ $url }}" @if ($isFolder) data-portal-folder @endif @unless ($isFolder) data-preview data-name="{{ $item['name'] }}" data-mime="{{ $media }}" data-download="{{ $item['downloadUrl'] }}" @if ($mayComment) data-comments="{{ route('media-studio.shared.file-comments', ['token' => $token, 'entry' => $item['id']]) }}" @endif @endunless
                            aria-label="{{ __($isFolder ? 'media-studio::pages.folder_name' : 'media-studio::pages.preview_name', ['name' => $item['name']]) }}">
                    @else
                        <div class="portal-card">
                    @endif
                        <div class="card-art {{ $isFolder ? 'is-folder' : (str_starts_with($media, 'image/') ? 'is-image' : '') }}">
                            <img class="card-icon" width="{{ $isFolder ? 128 : 56 }}" height="{{ $isFolder ? 128 : 56 }}" src="{{ route('media-studio.shared.asset', ['file' => \UseFlex\MediaStudio\Sharing\SharedPortalAssets::icon($item)]) }}" alt="">
                            @if ($item['thumbnailUrl'])<img data-thumbnail loading="lazy" decoding="async" width="220" height="180" src="{{ $item['thumbnailUrl'] }}" alt="">@endif
                        </div>
                        <div class="card-caption">
                            <h2 title="{{ $item['name'] }}">{{ $title }}</h2>
                            @if (!$isFolder && ($extension || $item['sizeBytes'] !== null))
                                <span>{{ strtoupper($extension) }}@if ($extension && $item['sizeBytes'] !== null) · @endif @if ($item['sizeBytes'] !== null){{ \Illuminate\Support\Number::fileSize($item['sizeBytes'], precision: 1) }}@endif</span>
                            @endif
                        </div>
                    @if ($url)</a>@else</div>@endif
                    <div class="entry-actions">
                    @if ($item['downloadUrl'])
                        <a class="control icon-only" href="{{ $item['downloadUrl'] }}" download aria-label="{{ __('media-studio::pages.download') }}" title="{{ __('media-studio::pages.download') }}">
                            @include('media-studio::shared-portal-icon', ['icon' => 'download'])
                        </a>
                    @endif
                    @if ($mayCopy && $copyWorkspaces !== [] && $item['kind'] === 'file' && $item['editable'] && $item['downloadUrl'])
                        <details><summary>{{ __('media-studio::pages.copy_to_studio') }}</summary>
                            <form method="post" action="{{ route('media-studio.shared.copy', ['token' => $token, 'entry' => $item['id']]) }}">
                                @csrf
                                <label>{{ __('media-studio::pages.destination_workspace') }} <select name="workspace" required>
                                    @foreach ($copyWorkspaces as $destination)<option value="{{ $destination['id'] }}">{{ $destination['name'] }}</option>@endforeach
                                </select></label>
                                <button type="submit">{{ __('media-studio::pages.copy_file') }}</button>
                            </form>
                        </details>
                    @endif
                    @if ($mayRename && $item['editable'])
                        <details><summary>{{ __('media-studio::pages.rename') }}</summary>
                            <form method="post" action="{{ route('media-studio.shared.rename', ['token' => $token, 'entry' => $item['id']]) }}">
                                @csrf
                                <input type="hidden" name="revision" value="{{ $item['revision'] }}">
                                <input aria-label="{{ __('media-studio::pages.name') }}" name="name" required maxlength="191" value="{{ $item['name'] }}">
                                <button type="submit">{{ __('media-studio::pages.save_name') }}</button>
                            </form>
                        </details>
                    @endif
                    </div>
                </article>
            @endforeach
        </div>
        @if ($share->recipient_permission === 'review')
            <section class="panel">
                <h2>{{ __('media-studio::pages.review_title') }}</h2>
                @if ($share->review_decision !== null)
                    <p>{{ __('media-studio::pages.review_'.$share->review_decision) }}</p>
                @elseif (config('media-studio.sharing.client_reviews'))
                    <form method="post" action="{{ route('media-studio.shared.review', ['token' => $token]) }}">
                        @csrf
                        <button type="submit" name="decision" value="approved">{{ __('media-studio::pages.review_approve') }}</button>
                        <button type="submit" name="decision" value="changes_requested">{{ __('media-studio::pages.review_request_changes') }}</button>
                    </form>
                @endif
            </section>
        @endif
        <p id="portal-empty" class="muted empty" @if ($page['items'] !== []) hidden @endif>{{ __('media-studio::pages.no_files') }}</p>
        <nav class="pager" id="portal-pager" aria-label="{{ __('media-studio::pages.collection_pages') }}">
            @foreach (['previousCursor' => 'media-studio::pages.previous', 'nextCursor' => 'media-studio::pages.next'] as $key => $label)
                @if ($page[$key])<a href="{{ $collectionUrl.'?'.http_build_query(['parent' => $parent, 'cursor' => $page[$key]]) }}">{{ __($label) }}</a>@endif
            @endforeach
        </nav>
    @endif
    @unless ($locked)</div>@endunless
</main>
@unless ($locked)
    @include('media-studio::shared-portal-navigation')
    @include('media-studio::shared-portal-preview')
@endunless
@if ($engagementTicket ?? null)
<script nonce="{{ $nonce }}">
    (() => {
        const endpoint = {{ Illuminate\Support\Js::from(route('media-studio.shared.engagement', ['token' => $token])) }};
        const ticket = {{ Illuminate\Support\Js::from($engagementTicket) }};
        const csrf = {{ Illuminate\Support\Js::from(csrf_token()) }};
        let visibleSince = document.hidden ? null : performance.now();
        let visibleMs = 0;
        document.addEventListener('visibilitychange', () => {
            if (visibleSince !== null) visibleMs += performance.now() - visibleSince;
            visibleSince = document.hidden ? null : performance.now();
        });
        addEventListener('pagehide', () => {
            const seconds = Math.min(1800, Math.floor((visibleMs + (visibleSince === null ? 0 : performance.now() - visibleSince)) / 1000));
            if (seconds > 0) navigator.sendBeacon(endpoint, new URLSearchParams({_token: csrf, ticket, seconds: String(seconds)}));
        }, {once: true});
    })();
</script>
@endif
</body>
</html>
