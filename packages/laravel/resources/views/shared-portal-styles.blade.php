<style nonce="{{ $nonce }}">
    *{box-sizing:border-box}
    html{scrollbar-gutter:stable}
    :root{
        color-scheme:light dark;
        --surface:#fff;--sidebar:#fff;--ink:#1b1c20;--muted:#626570;--line:#e8e8eb;
        --control:#ededee;--hover:#e2e3e5;--tile:#f6f6f5;--preview:#f4f4f5;
        --accent:{{ $portalAccent ?? '#0866ff' }};
        --focus:#0866ff;
        font:14px/1.5 -apple-system,BlinkMacSystemFont,"Segoe UI",sans-serif;
    }
    @media(prefers-color-scheme:dark){
        :root{--surface:#1b1d20;--sidebar:#191b1e;--ink:#fafafa;--muted:#abadb6;--line:#383a40;--control:#2e3035;--hover:#393c42;--tile:#24262b;--preview:#151619;--focus:#7aaaff}
    }
    [hidden]{display:none!important}
    body{margin:0;background:var(--surface);color:var(--ink);display:grid;grid-template-columns:48px 248px minmax(0,1fr);min-height:100dvh}
    .portal-compact{grid-template-columns:48px minmax(0,1fr)}
    a{color:inherit;text-decoration:none}
    button,input,select{font:inherit}
    button{cursor:pointer}
    :is(a,button,input,select,summary):focus-visible{outline:2px solid var(--focus);outline-offset:2px}
    :is(h1,h2,p){margin:0}
    svg{width:18px;height:18px;flex:none}
    .portal-rail,.portal-sidebar{position:sticky;inset-block-start:0;height:100dvh;background:var(--sidebar);border-inline-end:1px solid var(--line)}
    .portal-rail{padding:10px 6px}
    .rail-home{display:grid;place-items:center;width:36px;height:36px;border-radius:8px;background:var(--control)}
    .rail-home svg{width:24px;height:24px}
    .portal-sidebar{display:flex;flex-direction:column;padding:0 12px;overflow:hidden}
    .portal-folder-slot{position:relative;flex:1;min-height:0}
    #portal-folder-tree{position:absolute;inset:0;display:flex;visibility:hidden}
    #portal-folder-fallback{height:100%;overflow:auto}
    .portal-folder-startup{display:none;position:absolute;inset:0;padding:12px;gap:12px;flex-direction:column}
    .portal-folder-startup span{height:28px;border-radius:8px;background:var(--control);flex:none}
    .portal-folder-startup span:nth-child(2){width:75%;margin-inline-start:14px}
    .portal-folder-startup span:nth-child(3){width:60%;margin-inline-start:28px}
    [data-portal-js] .portal-folder-slot:not([data-tree-fallback]) #portal-folder-fallback{display:none}
    [data-portal-js] .portal-folder-slot:not([data-tree-ready],[data-tree-fallback]) .portal-folder-startup{display:flex}
    [data-tree-ready] #portal-folder-tree{visibility:visible}
    .sidebar-heading{display:flex;min-height:56px;align-items:center;padding:9px 8px;font-weight:650;overflow-wrap:anywhere}
    .portal-sidebar nav a{display:flex;align-items:center;gap:8px;padding:8px 10px;min-height:36px;border-radius:8px}
    .portal-sidebar nav a:hover,.portal-sidebar nav a[aria-current]{background:var(--control)}
    .portal-sidebar nav a[aria-current]{box-shadow:inset 3px 0 var(--accent)}
    :dir(rtl) .portal-sidebar nav a[aria-current]{box-shadow:inset -3px 0 var(--accent)}
    .client-intro{padding:14px 8px;color:var(--muted);white-space:pre-line;overflow-wrap:anywhere}
    .mobile-intro{display:none}
    .portal-compact .mobile-intro{display:block;padding:0 0 12px}
    .portal-sidebar nav .sidebar-folder{display:flex;align-items:center;gap:8px;margin-block-start:3px;margin-inline-start:10px;padding:7px 10px;min-height:34px;border-radius:8px}
    .sidebar-folder span{min-width:0;overflow:hidden;text-overflow:ellipsis;white-space:nowrap}
    .sidebar-folder[aria-current]{background:var(--control)}
    .portal-main{min-width:0}
    .portal-header{position:sticky;inset-block-start:0;z-index:2;background:var(--surface)}
    .portal-breadcrumb,.portal-toolbar{display:flex;align-items:center;gap:12px;padding-inline:24px;border-block-end:1px solid var(--line)}
    .portal-breadcrumb{min-height:52px;color:var(--muted);overflow-wrap:anywhere}
    .portal-breadcrumb a{font-weight:550;color:var(--ink)}
    .portal-toolbar{min-height:62px;padding-block:10px;justify-content:space-between}
    .portal-title,.portal-tools{display:flex;gap:8px;align-items:center;min-width:0}
    .portal-title h1{font-size:21px;line-height:1.25;font-weight:670;overflow-wrap:anywhere}
    .portal-count{font-size:12px;font-variant-numeric:tabular-nums;color:var(--muted);background:var(--control);padding:2px 7px;border-radius:20px}
    .portal-tools{--portal-control-width:104px;flex-wrap:wrap;justify-content:flex-end}
    .layout-picker{display:flex;align-items:center;gap:2px;padding:3px;height:36px;width:var(--portal-control-width);flex:none;border-radius:10px;background:var(--control)}
    .control,button[type=submit]{display:inline-flex;align-items:center;justify-content:center;gap:6px;min-height:34px;padding:5px 10px;border:0;border-radius:8px;background:var(--control);color:var(--ink);font-weight:550}
    .control:hover,button[type=submit]:hover{background:var(--hover)}
    .control.icon-only{width:34px;padding:0}
    .layout-picker .control{height:30px;min-height:0;width:0;flex:1;background:transparent}
    :root:not([data-portal-layout=list]) .layout-picker [data-layout=grid],
    :root[data-portal-layout=list] .layout-picker [data-layout=list]{background:var(--surface);box-shadow:0 1px 3px #0002}
    .portal-content{padding:16px 24px 32px}
    .portal-files{display:grid;grid-template-columns:repeat(auto-fill,minmax(min(170px,100%),1fr));gap:16px 14px;align-items:start}
    .portal-entry{position:relative;min-width:0}
    .portal-card{display:block;min-width:0;border-radius:12px}
    .card-art{position:relative;height:162px;display:grid;place-items:center;overflow:hidden;border:1px solid var(--line);border-radius:11px;background:var(--tile);color:var(--muted)}
    .card-art{background:#f5f5f3;border-color:#efefec}
    .card-art.is-folder{background:#f6f3ed;border-color:#f0ede6}
    .card-art.is-image{background:#eef1f0;border-color:#e7edeb}
    .card-art .card-icon{object-fit:contain;width:56px;height:56px}
    .card-art.is-folder .card-icon{width:min(128px,95%);height:min(128px,95%)}
    .card-art:has([data-thumbnail]:not([hidden])) .card-icon{visibility:hidden}
    .card-art [data-thumbnail]{position:absolute;inset:0;display:block;width:100%;height:100%;object-fit:cover;background:var(--tile)}
    a.portal-card:hover .card-art{filter:brightness(.98)}
    @media(prefers-color-scheme:dark){
        .card-art{background:#26292b;border-color:#34383a}
        .card-art.is-folder{background:#302e28;border-color:#3e3b32}
        .card-art.is-image{background:#24302c;border-color:#33433b}
    }
    .card-caption{padding:10px 3px;min-width:0;display:flex;flex-direction:column}
    .card-caption h2{font-size:12px;font-weight:500;overflow:hidden;text-overflow:ellipsis;white-space:nowrap}
    .card-caption span{font-size:10px;color:var(--muted);margin-block-start:2px}
    .entry-actions:empty{display:none}
    .entry-actions>.icon-only{position:absolute;inset-block-start:8px;inset-inline-end:8px;background:var(--surface);box-shadow:0 1px 5px #0003}
    .entry-actions>details{font-size:12px;color:var(--muted);margin-block:4px}
    .entry-actions>details form{display:grid;gap:6px;padding-block:6px}
    :root[data-portal-layout=list] .portal-files{display:block}
    :root[data-portal-layout=list] .portal-entry{min-height:64px;border-block-end:1px solid var(--line)}
    :root[data-portal-layout=list] .portal-card{display:grid;grid-template-columns:44px minmax(0,1fr);align-items:center;gap:14px;padding:8px 40px 8px 4px}
    :root[data-portal-layout=list] .card-art{height:44px;border-radius:6px}
    :root[data-portal-layout=list] .card-art .card-icon{width:24px;height:24px}
    :root[data-portal-layout=list] .card-art.is-folder .card-icon{width:32px;height:32px}
    :root[data-portal-layout=list] .card-caption{padding:0}
    .panel{max-width:700px;border:1px solid var(--line);border-radius:12px;padding:16px;margin-block:14px;background:var(--surface)}
    .panel h2{font-size:15px;margin-bottom:8px}
    .panel p+p{margin-top:8px}
    .panel form{margin-block-start:8px}
    input,select{max-width:100%;min-width:0;background:var(--control);color:var(--ink);padding:7px 10px;border:1px solid transparent;border-radius:8px}
    .actions,.pager{display:flex;flex-wrap:wrap;align-items:center;gap:10px;margin-block:0 14px}
    .portal-upload-slot{position:relative;width:var(--portal-control-width);height:36px;flex:none}
    .portal-upload-slot > details,.portal-upload-slot > #portal-upload{position:absolute;inset:0}
    #portal-upload{pointer-events:none}
    .portal-upload-fallback > summary.control{width:100%;height:36px;gap:8px;border-radius:10px;font-weight:500}
    .portal-upload-fallback > summary > svg:last-child{width:16px;height:16px}
    .portal-upload-fallback > summary::-webkit-details-marker{display:none}
    .portal-upload-fallback>summary{list-style:none}
    .portal-upload-fallback form{position:absolute;inset-inline-end:0;inset-block-start:calc(100% + 6px);width:min(300px,80vw);padding:12px;display:grid;gap:8px;background:var(--surface);border:1px solid var(--line);border-radius:10px;box-shadow:0 8px 24px #0002}
    .portal-upload-fallback label{display:grid;gap:5px}
    .pager{justify-content:flex-end;margin-block:14px 0}
    .pager a{padding:5px 10px;border-radius:8px;background:var(--control)}
    .status{margin-block:0 12px;padding:10px 12px;border:1px solid var(--line);border-radius:8px}
    .error{border-color:#be5858}
    .empty{text-align:center;color:var(--muted);padding:34px 12px}
    .portal-locked{display:block}
    .portal-locked main{width:min(440px,calc(100% - 32px));margin:10dvh auto}
    .portal-locked .portal-toolbar{padding-inline:0}
    .portal-locked .portal-header{position:static}
    .lock input{display:block;width:100%;margin:5px 0 12px}
    .portal-preview{inset:0;width:100%;height:100%;max-width:none;max-height:none;margin:0;border:0;padding:0;background:var(--preview);color:var(--ink)}
    .portal-preview[open]{display:grid;grid-template-rows:auto minmax(0,1fr)}
    .preview-toolbar{min-height:56px;display:flex;align-items:center;gap:10px;padding:8px 16px;background:var(--surface);border-bottom:1px solid var(--line)}
    .preview-toolbar h2{flex:1;min-width:0;overflow:hidden;text-overflow:ellipsis;white-space:nowrap;font-size:14px;font-weight:600}
    .portal-preview-menu{position:relative;flex:none;width:34px;height:34px}
    .portal-preview-menu summary{list-style:none;background:transparent;cursor:pointer}
    .portal-preview-menu summary::-webkit-details-marker{display:none}
    .portal-preview-menu-host{position:absolute;inset:0}
    .portal-preview-menu details:not([hidden]) + .portal-preview-menu-host{visibility:hidden}
    .portal-preview-menu-links{z-index:2;position:absolute;inset-block-start:100%;inset-inline-end:0;width:max-content;padding:4px;border:1px solid var(--line);border-radius:10px;background:var(--surface)}
    .portal-preview-menu-links a{display:block;padding:7px 10px;border-radius:6px;cursor:pointer}
    .portal-preview-menu-links a:hover{background:var(--hover)}
    .preview-body{display:grid;grid-template-columns:minmax(0,1fr);min-height:0}
    .preview-body:has(.preview-comments:not([hidden])){grid-template-columns:minmax(0,1fr) minmax(260px,320px)}
    .preview-comments{min-height:0;min-width:0;box-shadow:none;border-inline-start:1px solid var(--line);background:var(--surface)}
    .portal-comment-host{height:100%;min-height:0}
    .preview-comments [data-comment-startup]{padding:16px;color:var(--muted)}
    .preview-stage iframe{width:100%;height:100%;border:0}
    .preview-stage{display:grid;place-items:center;padding:18px;min-height:0;overflow:auto}
    .preview-stage :is(img,video){max-width:100%;max-height:100%;object-fit:contain;min-height:0}
    .preview-stage audio{max-width:100%}
    @media(max-width:650px){
        .preview-body:has(.preview-comments:not([hidden])){grid-template-columns:minmax(0,1fr);grid-template-rows:minmax(0,1fr) min(47dvh,360px)}
        .preview-comments{border-inline-start:0;border-block-start:1px solid var(--line)}
        .preview-toolbar [data-comments-toggle] span{display:none}
    }
    @media(max-width:800px){
        body{grid-template-columns:48px minmax(0,1fr)}
        .portal-sidebar{display:none}
        .mobile-intro{display:block;padding:0 0 12px}
        .portal-breadcrumb,.portal-toolbar,.portal-content{padding-inline:14px}
        .portal-files{grid-template-columns:repeat(auto-fill,minmax(min(128px,100%),1fr));gap:12px 8px}
        .card-art{height:134px}
    }
</style>
