<script type="module" nonce="{{ $nonce }}">
    const options = {{ \Illuminate\Support\Js::from([
        ...$portalAssetUrls,
        'collectionUrl' => $collectionUrl,
        'foldersUrl' => route('media-studio.shared.folders', ['token' => $token]),
        'locale' => app()->getLocale(),
        'scope' => $sharePublicId,
        'selected' => $parent,
        'path' => $folderPath,
        'collectionLabel' => __('media-studio::pages.collection'),
    ]) }};
    const host = document.getElementById('portal-folder-tree');
    const desktop = matchMedia('(min-width:801px)');
    const mount = async () => {
        if (!desktop.matches) return;
        desktop.removeEventListener('change', mount);
        try {
            const {mountGuestFolderTree} = await import(options.moduleUrl);
            await mountGuestFolderTree(host, options);
        } catch {
            host.parentElement.setAttribute('data-tree-fallback', '');
        }
    };
    desktop.addEventListener('change', mount);
    void mount();
</script>
