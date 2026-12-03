<div class="portal-upload-slot">
<details class="portal-upload-fallback" id="portal-upload-fallback">
    <summary class="control" id="portal-upload-trigger">
        @include('media-studio::shared-portal-icon', ['icon' => 'upload'])
        {{ __('media-studio::pages.upload_action') }}
        @include('media-studio::shared-portal-icon', ['icon' => 'chevron'])
    </summary>
    <form id="client-upload" method="post" enctype="multipart/form-data" action="{{ route('media-studio.shared.upload', ['token' => $token]) }}">
        @csrf
        <input type="hidden" name="uploadKey" value="{{ (string) \Illuminate\Support\Str::ulid() }}">
        @if ($parent)<input type="hidden" name="parent" value="{{ $parent }}">@endif
        <label>{{ __('media-studio::pages.upload_files') }}
            <input type="file" name="file" accept="{{ $uploadAccept }}" required>
        </label>
        <button type="submit">{{ __('media-studio::pages.upload_file') }}</button>
    </form>
</details>
<div id="portal-upload"></div>
</div>
<script type="module" nonce="{{ $nonce }}">
    const options = {{ \Illuminate\Support\Js::from([
        ...$portalAssetUrls,
        'baseUrl' => $collectionUrl,
        'csrfToken' => csrf_token(),
        'accept' => $uploadAccept,
        'allowFolders' => (bool) $share->allow_upload_folders,
        'locale' => app()->getLocale(),
    ]) }};
    let refreshTimer, refreshRequest;
    const refresh = () => {
        clearTimeout(refreshTimer);
        refreshTimer = setTimeout(async () => {
            refreshRequest?.abort();
            const request = new AbortController();
            refreshRequest = request;
            try {
                const url = location.href;
                const response = await fetch(url, {signal: request.signal, headers: {'X-FMS-Portal-Refresh': '1'}});
                if (!response.ok) return;
                const page = new DOMParser().parseFromString(await response.text(), 'text/html');
                if (location.href !== url || request.signal.aborted) return;
                const current = document.getElementById('portal-files');
                const updated = page.getElementById('portal-files');
                if (!updated || !current) return;
                const existing = new Map(Array.from(current.children, entry => [entry.dataset.entryId, entry]));
                const entries = Array.from(updated.children, entry => {
                    const before = existing.get(entry.dataset.entryId);
                    return before?.isEqualNode(entry) ? before : entry;
                });
                entries.forEach((entry, i) => {
                    if (current.children[i] !== entry) current.insertBefore(entry, current.children[i] ?? null);
                });
                while (current.children.length > entries.length) current.lastElementChild.remove();
                document.getElementById('portal-empty').hidden = entries.length !== 0;
                document.querySelector('.portal-count').textContent = page.querySelector('.portal-count').textContent;
                document.dispatchEvent(new Event('fms-portal-entries-changed'));
            } catch {
                // A refresh failure must preserve the transfer receipt and current listing.
            }
        }, 300);
    };
    try {
        const {mountGuestUploads} = await import(options.moduleUrl);
        await mountGuestUploads(document.getElementById('portal-upload'), {
            ...options, trigger: document.getElementById('portal-upload-trigger'),
            currentParent: () => document.querySelector('.portal-main').dataset.currentParent || null, onComplete: refresh,
        });
    } catch {
        // The native single-file form stays available if the enhanced interface fails.
    }
</script>
