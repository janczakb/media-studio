<dialog class="portal-preview" id="portal-preview" aria-labelledby="portal-preview-name">
    <header class="preview-toolbar">
        <form method="dialog">
            <button type="submit" class="control icon-only" aria-label="{{ __('media-studio::pages.close_preview') }}">
                @include('media-studio::shared-portal-icon', ['icon' => 'close'])
            </button>
        </form>
        <h2 id="portal-preview-name"></h2>
        @if ($mayComment)
            <button type="button" class="control" data-comments-toggle aria-label="{{ __('media-studio::pages.file_comments') }}" aria-controls="portal-file-comments" aria-expanded="false">
                @include('media-studio::shared-portal-icon', ['icon' => 'comments'])
                <span>{{ __('media-studio::pages.file_comments') }}</span>
            </button>
        @endif
        <div class="portal-preview-menu" data-preview-actions>
            <details data-preview-fallback>
                <summary class="control icon-only" aria-label="{{ __('media-studio::pages.preview_more_actions') }}">
                    @include('media-studio::shared-portal-icon', ['icon' => 'more'])
                </summary>
                <div class="portal-preview-menu-links">
                    <a data-open>{{ __('media-studio::pages.open_preview') }}</a>
                    <a data-download download hidden>{{ __('media-studio::pages.download') }}</a>
                </div>
            </details>
        </div>
    </header>
    <div class="preview-body">
        <div class="preview-stage"></div>
        @if ($mayComment)
            <aside id="portal-file-comments" class="preview-comments" aria-label="{{ __('media-studio::pages.file_comments') }}" hidden>
            </aside>
        @endif
    </div>
</dialog>
<script nonce="{{ $nonce }}">
(() => {
    const files = document.getElementById('portal-files');
    const picker = document.getElementById('portal-layout');
    const dialog = document.getElementById('portal-preview');
    const title = document.getElementById('portal-preview-name');
    const stage = dialog.querySelector('.preview-stage');
    const open = dialog.querySelector('[data-open]');
    const download = dialog.querySelector('[data-download]');
    const toolbarActions = dialog.querySelector('[data-preview-actions]');
    const fallbackActions = dialog.querySelector('[data-preview-fallback]');
    const menuLabels = {{ \Illuminate\Support\Js::from([
        'label' => __('media-studio::pages.preview_more_actions'),
        'openLabel' => __('media-studio::pages.open_preview'),
        'downloadLabel' => __('media-studio::pages.download'),
    ]) }};
    let trigger, actionsRequest, actionsHost;
    const resetActions = () => {
        actionsRequest?.abort();
        actionsHost?.remove();
        fallbackActions.open = false;
    };
    const showActions = async () => {
        const request = new AbortController();
        actionsRequest = request;
        const host = document.createElement('div');
        host.className = 'portal-preview-menu-host';
        toolbarActions.append(host);
        actionsHost = host;
        try {
            const {mountGuestPreviewMenu} = await import(commentOptions.moduleUrl);
            if (request.signal.aborted) return;
            await mountGuestPreviewMenu(host, {...menuLabels, stylesheetUrl:commentOptions.stylesheetUrl,
                fallback:fallbackActions, preview:open, download, signal:request.signal});
        } catch {
            if (!request.signal.aborted) host.remove();
        }
    };
    const commentToggle = dialog.querySelector('[data-comments-toggle]');
    const comments = document.getElementById('portal-file-comments');
    const commentOptions = {{ \Illuminate\Support\Js::from([
        ...$portalAssetUrls,
        'locale' => app()->getLocale(),
        'csrfToken' => $mayComment ? csrf_token() : '',
        'author' => __('media-studio::pages.comment_guest'),
        'loading' => __('media-studio::pages.loading_file_comments'),
        'error' => __('media-studio::pages.file_comments_error'),
    ]) }};
    let commentRequest;
    const resetComments = () => {
        if (!comments) return;
        commentRequest?.abort();
        commentToggle.setAttribute('aria-expanded', 'false');
        comments.hidden = true;
        comments.replaceChildren();
    };
    commentToggle?.addEventListener('click', async () => {
        if (!comments.hidden) {
            resetComments();
            return;
        }
        comments.hidden = false;
        commentToggle.setAttribute('aria-expanded', 'true');
        const request = new AbortController();
        commentRequest = request;
        const status = document.createElement('p');
        status.setAttribute('role', 'status');
        status.setAttribute('data-comment-startup', '');
        status.textContent = commentOptions.loading;
        const host = document.createElement('div');
        host.className = 'portal-comment-host';
        comments.replaceChildren(status, host);
        try {
            const {mountGuestFileComments} = await import(commentOptions.moduleUrl);
            if (request.signal.aborted) return;
            await mountGuestFileComments(host, {...commentOptions, endpoint:trigger.dataset.comments, signal:request.signal});
            if (!request.signal.aborted) status.remove();
        } catch {
            if (!request.signal.aborted) {
                status.setAttribute('role', 'alert');
                status.textContent = commentOptions.error;
            }
        }
    });

    const setLayout = layout => {
        document.documentElement.dataset.portalLayout = layout;
        for (const button of picker.querySelectorAll('button')) {
            button.setAttribute('aria-pressed', String(button.dataset.layout === layout));
        }
    };
    setLayout(document.documentElement.dataset.portalLayout === 'list' ? 'list' : 'grid');
    for (const button of picker.querySelectorAll('button')) button.disabled = false;
    picker.addEventListener('click', event => {
        const button = event.target.closest('button[data-layout]');
        if (!button) return;
        setLayout(button.dataset.layout);
        try { localStorage.setItem('fms.shared.layout', button.dataset.layout); } catch {}
    });

    const hideBrokenImage = event => {
        if (event.target instanceof HTMLImageElement && event.target.hasAttribute('data-thumbnail')) event.target.hidden = true;
    };
    files.addEventListener('error', hideBrokenImage, true);
    for (const image of files.querySelectorAll('img[data-thumbnail]')) {
        if (image.complete && image.naturalWidth === 0) image.hidden = true;
    }

    if (typeof dialog.showModal !== 'function') return;
    files.addEventListener('click', event => {
        const link = event.target.closest('a[data-preview]');
        if (!link || event.button !== 0 || event.ctrlKey || event.metaKey || event.shiftKey || event.altKey) return;
        const family = link.dataset.mime.split('/')[0];
        const element = {image: 'img', video: 'video', audio: 'audio'}[family]
            ?? (link.dataset.mime === 'application/pdf' && link.dataset.comments ? 'iframe' : null);
        if (!element) return;
        event.preventDefault();
        resetActions();
        resetComments();
        trigger = link;
        if (commentToggle) commentToggle.hidden = !link.dataset.comments;
        title.textContent = link.dataset.name;
        open.href = link.href;
        download.hidden = !link.dataset.download;
        if (link.dataset.download) download.href = link.dataset.download;
        else download.removeAttribute('href');

        const media = document.createElement(element);
        if (element === 'img') media.alt = link.dataset.name;
        else if (element === 'iframe') media.title = link.dataset.name;
        else {
            media.controls = true;
            media.preload = 'metadata';
        }
        media.addEventListener('error', () => {
            const fallback = open.cloneNode(true);
            fallback.removeAttribute('data-open');
            fallback.className = 'control';
            stage.replaceChildren(fallback);
        }, {once: true});
        media.src = link.href;
        stage.replaceChildren(media);
        dialog.showModal();
        void showActions();
    });
    dialog.addEventListener('close', () => {
        resetActions();
        resetComments();
        stage.replaceChildren();
        trigger?.focus();
    });
})();
</script>
