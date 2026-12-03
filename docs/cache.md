---
title: "Cache and shared services"
description: "Choose shared stores and understand cache invalidation in multi-server Studio deployments."
---

The choice of store matters when requests for one workspace can land on multiple web or worker processes.

## Cache

Studio can reuse configured filter catalogs across requests. Set `store` to the name of a Laravel cache store. For a Redis store, configure the Redis connection in your Laravel application first.

```php
return [
    // Other Studio settings...
    'cache' => [
        'store' => 'redis',
        'prefix' => 'media-studio',
        'catalog_ttl' => 300,
    ],
];
```

Set `store` to `null` to use the application's default store, or `catalog_ttl` to `0` to bypass catalog caching. Workspace authorization is checked on every request. When REST or browser extension middleware has already resolved the workspace on a read, Studio can reuse that resolution for the same principal and workspace within the request. The controller still checks its operation-specific permissions. Writes and background workers resolve their workspace independently.

REST usage summaries can be cached for up to 60 seconds with `api.usage_cache_seconds` (default 10, set to 0 for fresh reads). These summaries are scoped to the installation, workspace, tenant and principal. Token checks and quota enforcement use current data. Administrative permissions are evaluated on each request. When the configured store supports atomic locks, Administration serves a cached overview after 30 seconds and refreshes it after the response. The overview expires after 90 seconds. Health, storage and AI reports use a 30-second fresh window and a 60-second expiration. Activity trends use 60 seconds and 5 minutes. With Redis, web workers share the refresh lock. The maximum cache ages also apply to stores that lack atomic locks.


## Global store and subsystem overrides

`media-studio.cache.store` is the fallback for search/OCR locks, AI analysis locks
and video capability caching, as well as Studio catalogs, notification counts,
API usage summaries, audio waveform locks, trash-maintenance rotation and optional
picker location preferences. `search.cache_store`, `intelligence.cache_store` and
`video_editing.cache_store` can explicitly override the global store. Their null
value inherits Studio's store, then Laravel's default.

Set a distinct `cache.prefix` for separate Studio installations sharing a store.
Use the same stores and prefixes on all web and queue-worker processes. Changing
a lock's store/prefix while workers are running separates the old and new locks;
drain and restart those workers together when changing this configuration.
A persistent shared store with atomic locks is required for coordination across
servers; a process-local array store does not provide cross-request persistence.

Picker location hints are opt-in through PHP `rememberLocation()`. Their default
TTL is `cache.picker_location_ttl = 2592000` (30 days); see
[Picker navigation](/filament-picker-navigation) for user/tenant isolation,
workspace/folder options and stale-destination handling. Cache never replaces
current authorization or selection validation.
