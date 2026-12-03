<script nonce="{{ $nonce }}">
(() => {
    const collection = new URL({{ \Illuminate\Support\Js::from($collectionUrl) }});
    const page = document.querySelector('.portal-main');
    const files = document.getElementById('portal-files');
    let committed = new URL(location.href);
    let pending;

    const belongsToCollection = url => url.origin === collection.origin && url.pathname === collection.pathname;
    const replaceChildren = (id, next) => {
        document.getElementById(id).replaceChildren(...next.getElementById(id).childNodes);
    };

    async function navigate(url, {historyMove = false, followLink = false} = {}) {
        pending?.abort();
        if (url.href === committed.href) {
            files.removeAttribute('aria-busy');
            return;
        }
        const request = new AbortController();
        pending = request;
        files.setAttribute('aria-busy', 'true');
        try {
            const response = await fetch(url, {signal:request.signal, headers:{Accept:'text/html','X-FMS-Portal-Refresh':'1'}});
            if (!response.ok) throw new Error();
            const next = new DOMParser().parseFromString(await response.text(), 'text/html');
            if (request.signal.aborted) return;
            const nextPage = next.querySelector('.portal-main');
            if (nextPage?.dataset.shareRevision !== page.dataset.shareRevision || !next.getElementById('portal-files')) throw new Error();
            const capabilities = ['#client-upload', '#portal-archive', '#portal-archive-job', '[data-comments-toggle]'];
            if (capabilities.some(selector => Boolean(document.querySelector(selector)) !== Boolean(next.querySelector(selector)))) throw new Error();
            const folderPath = JSON.parse(nextPage.dataset.folderPath);
            const selected = url.searchParams.get('parent');

            if (!historyMove) history.pushState(null, '', url);
            committed = url;
            page.dataset.folderPath = nextPage.dataset.folderPath;
            page.dataset.currentParent = nextPage.dataset.currentParent;
            for (const id of ['portal-heading', 'portal-count', 'portal-breadcrumb', 'portal-files', 'portal-pager']) replaceChildren(id, next);
            document.getElementById('portal-empty').hidden = next.getElementById('portal-empty').hidden;
            const archive = document.getElementById('portal-archive');
            if (archive) {
                const link = next.getElementById('portal-archive');
                archive.href = link.href;
                archive.replaceChildren(...link.childNodes);
            }
            const archiveJob = document.getElementById('portal-archive-job');
            if (archiveJob) archiveJob.replaceChildren(...next.getElementById('portal-archive-job').childNodes);
            const uploadForm = document.getElementById('client-upload');
            uploadForm?.querySelector('[name="parent"]')?.remove();
            const parentField = next.getElementById('client-upload')?.querySelector('[name="parent"]');
            if (parentField) uploadForm?.append(parentField);
            document.dispatchEvent(new CustomEvent('fms-portal-folder-changed',{detail:{selected,path:folderPath}}));
            if (followLink) document.getElementById('portal-heading').focus({preventScroll:true});
        } catch {
            if (!request.signal.aborted) {
                if (historyMove) location.replace(url);
                else location.assign(url);
            }
        } finally {
            if (pending === request) {
                pending = undefined;
                files.removeAttribute('aria-busy');
            }
        }
    }

    document.addEventListener('fms-portal-follow-folder', event => {
        if (!belongsToCollection(event.detail)) return;
        event.preventDefault();
        void navigate(event.detail);
    });
    page.addEventListener('click', event => {
        if (event.defaultPrevented || event.button !== 0 || event.metaKey || event.ctrlKey || event.shiftKey || event.altKey) return;
        const link = event.target.closest('a[data-portal-folder], #portal-breadcrumb a, #portal-pager a');
        if (!link) return;
        const destination = new URL(link.href);
        if (!belongsToCollection(destination)) return;
        event.preventDefault();
        void navigate(destination, {followLink:true});
    });
    addEventListener('popstate', () => {
        const url = new URL(location.href);
        if (belongsToCollection(url)) void navigate(url, {historyMove:true});
    });
    addEventListener('pagehide', () => pending?.abort());
})();
</script>
