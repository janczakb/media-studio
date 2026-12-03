<?php

declare(strict_types=1);

namespace UseFlex\MediaStudio\Http;

use Illuminate\Contracts\Encryption\DecryptException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Pagination\Cursor;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use UseFlex\MediaStudio\Access\SourcePolicy;
use UseFlex\MediaStudio\Access\StudioPermissions;
use UseFlex\MediaStudio\Access\WorkspaceAccess;
use UseFlex\MediaStudio\Identity\Principal;
use UseFlex\MediaStudio\Intelligence\ImageInsights;
use UseFlex\MediaStudio\Library\BrowseOptions;
use UseFlex\MediaStudio\Library\Entries;
use UseFlex\MediaStudio\Library\EntryOperations;
use UseFlex\MediaStudio\Library\EntryTags;
use UseFlex\MediaStudio\Library\FilterChoices;
use UseFlex\MediaStudio\Library\MediaReferences;
use UseFlex\MediaStudio\Library\PersonalLibrary;
use UseFlex\MediaStudio\Library\PhotosOptions;
use UseFlex\MediaStudio\Library\TagDirectory;
use UseFlex\MediaStudio\Library\ThumbnailProjection;
use UseFlex\MediaStudio\Renditions\Renditions;
use UseFlex\MediaStudio\Search\SearchCards;
use UseFlex\MediaStudio\Search\SearchController;

final class StudioController
{
    public function __construct(private WorkspaceAccess $access, private Entries $entries, private SourcePolicy $sources, private PersonalLibrary $personal) {}

    public function browse(Request $request, string $workspace): JsonResponse
    {
        $principal = Principal::fromUser($request->user());
        $w = $this->access->resolve($principal, $workspace);
        $data = $request->validate([
            'parent' => ['nullable', 'ulid'], 'cursor' => ['nullable', 'string', 'max:4096'],
            'limit' => ['nullable', 'integer', 'min:1', 'max:120'],
            'view' => ['nullable', 'in:files,photos,trash,folders,starred,recent,tagged'], 'search' => ['nullable', 'string', 'max:100'],
        ]);
        $view = $data['view'] ?? 'files';
        $options = BrowseOptions::from($request, $view);
        $photos = PhotosOptions::from($request, $view);
        if (in_array($view, ['starred', 'recent'], true)) {
            abort_if(isset($data['parent']), 422, 'Personal views are scoped to the whole workspace.');
            $this->access->rememberRead($principal, $w);
            $page = $this->personal->page($principal, $workspace, $view, $data['cursor'] ?? null, (int) ($data['limit'] ?? 60), $data['search'] ?? '');

            return response()->json($this->personalPage($request, $w, $page));
        }
        $parentId = $this->entries->parentId($w->id, $data['parent'] ?? null);
        $search = mb_strtolower(trim($data['search'] ?? ''), 'UTF-8');
        $scope = hash('sha256', json_encode([$principal->type, $principal->id, $workspace, $parentId, $view, $search, $options->scope(), $view === 'photos' ? $photos->scope() : null], JSON_THROW_ON_ERROR));
        $cursor = null;

        if (isset($data['cursor'])) {
            try {
                $payload = json_decode(Crypt::decryptString($data['cursor']), true, 8, JSON_THROW_ON_ERROR);
            } catch (DecryptException|\JsonException) {
                abort(422, 'Invalid browse cursor.');
            }

            abort_unless(is_array($payload) && ($payload['scope'] ?? null) === $scope && ($payload['expires'] ?? 0) > time(), 422, 'Cursor does not match this view.');
            $cursor = Cursor::fromEncoded($payload['cursor'] ?? null);
            abort_if($cursor === null, 422, 'Invalid browse cursor.');
        }

        $query = DB::table('fms_entries')->where('workspace_id', $w->id);
        if (config('media-studio.application_files.enabled') === true) {
            $query->where('source_kind', 'managed');
        }
        if ($view !== 'trash' && $w->tree_operation_id !== null) {
            $query->whereNotIn('id', DB::table('fms_tree_operation_nodes')->where('operation_id', $w->tree_operation_id)->whereExists(fn ($q) => $q->selectRaw('1')->from('fms_tree_operations')->whereColumn('fms_tree_operations.id', 'fms_tree_operation_nodes.operation_id')->where('operation', 'trash')->where('state', 'preparing'))->select('entry_id'));
        }
        if ($view === 'trash') {
            $query->whereNotNull('trashed_at')
                ->whereNotExists(fn ($q) => $q->selectRaw('1')->from('fms_entries as parent')->whereColumn('parent.id', 'fms_entries.parent_id')->whereNotNull('parent.trashed_at'));
        } elseif ($view === 'photos') {
            $photos->apply($query, $w, $principal);
        } elseif ($view === 'tagged') {
            $query->whereNull('trashed_at');
        } else {
            $query->whereNull('trashed_at')->where('parent_scope', $parentId ?? 0);
            if ($view === 'folders') {
                $query->where('kind', 'folder');
            }
        }

        if ($search !== '') {
            $query->whereRaw("normalized_name LIKE ? ESCAPE '!'", [str_replace(['!', '%', '_'], ['!!', '!%', '!_'], $search).'%']);
        }

        $options->apply($query, $w, $principal);
        if ($view === 'photos') {
            $photos->order($query);
        } else {
            $options->order($query);
        }
        $query->select(array_unique(['id', 'public_id', 'kind', 'sort_group', 'name', 'normalized_name', 'media_type', 'mime_type', 'note_excerpt', 'note_background', 'audio_waveform', 'audio_waveform_version', 'size_bytes', 'current_version_id', 'created_at', 'updated_at', 'photo_created', 'revision', 'trashed_at', 'width', 'height', 'thumbnail_state', 'thumbnail_version_id', 'thumbnail_key', 'preview_state', 'preview_version_id', 'preview_key', 'source_kind', $options->column()]));
        if ($view === 'folders') {
            $children = DB::table('fms_entries as children')->selectRaw('1')
                ->whereColumn('children.workspace_id', 'fms_entries.workspace_id')
                ->whereColumn('children.parent_scope', 'fms_entries.id')
                ->whereNull('children.trashed_at')->where('children.sort_group', 0)
                ->where('children.kind', 'folder')->where('children.source_kind', 'managed');
            $query->selectRaw('EXISTS ('.$children->toSql().') AS has_child_folders', $children->getBindings());
        }
        $page = $query->cursorPaginate($data['limit'] ?? 60, ['*'], 'cursor', $cursor);
        $next = $page->nextCursor()?->encode();
        $previous = $page->previousCursor()?->encode();
        $encode = fn (?string $value): ?string => $value === null ? null : Crypt::encryptString(json_encode(['scope' => $scope, 'cursor' => $value, 'expires' => time() + 3600], JSON_THROW_ON_ERROR));

        return response()->json([
            'items' => $this->visibleCards($request, $w, $principal, $page->items()),
            'nextCursor' => $encode($next),
            'previousCursor' => $encode($previous),
            'hasMore' => $page->hasMorePages(),
            'canWrite' => in_array($w->role, ['owner', 'admin', 'editor'], true) && app(StudioPermissions::class)->allows($request->user(), 'write', $w),
        ]);
    }

    public function librarySearch(Request $request, string $workspace): JsonResponse
    {
        $principal = Principal::fromUser($request->user());
        $scope = $this->access->resolve($principal, $workspace);
        $this->access->rememberRead($principal, $scope);
        $data = $request->validate([
            'q' => ['nullable', 'string', 'max:200'],
            'kind' => ['nullable', 'in:file,folder'],
            'mode' => ['nullable', 'in:exact,index,hybrid,semantic'],
            'cursor' => ['nullable', 'string', 'max:4096'],
            'limit' => ['nullable', 'integer', 'min:1', 'max:60'],
        ]);
        $term = trim($data['q'] ?? '');
        $options = BrowseOptions::from($request, 'files');
        if (($data['mode'] ?? 'exact') !== 'exact') {
            return app(SearchController::class)->library($request, $workspace, $options);
        }
        $kind = $data['kind'] ?? null;
        $fingerprint = hash('sha256', json_encode([$principal->key(), $workspace, $term, $kind, $options->scope()], JSON_THROW_ON_ERROR));
        $cursor = null;
        if (isset($data['cursor'])) {
            try {
                $decoded = json_decode(Crypt::decryptString($data['cursor']), true, 8, JSON_THROW_ON_ERROR);
            } catch (DecryptException|\JsonException) {
                abort(422, 'Invalid search cursor.');
            }
            abort_unless(is_array($decoded) && ($decoded['scope'] ?? null) === $fingerprint && ($decoded['expires'] ?? 0) > time(), 422);
            $cursor = Cursor::fromEncoded($decoded['cursor'] ?? null);
            abort_if($cursor === null, 422, 'Invalid search cursor.');
        }

        $query = DB::table('fms_entries')->where('workspace_id', $scope->id)->whereNull('trashed_at')->whereNull('purging_at');
        if (config('media-studio.application_files.enabled') === true) {
            $query->where('source_kind', 'managed');
        }
        if ($kind !== null) {
            $query->where('kind', $kind);
        }
        if ($term !== '') {
            $prefix = str_replace(['!', '%', '_'], ['!!', '!%', '!_'], mb_strtolower($term, 'UTF-8')).'%';
            if (str_starts_with($term, '#') && strlen($term) > 1) {
                $query->whereIn('fms_entries.id', fn ($tags) => $tags->select('entry_id')->from('fms_entry_tags')
                    ->join('fms_tags', 'fms_tags.id', '=', 'tag_id')->where('fms_tags.workspace_id', $scope->id)
                    ->whereRaw("fms_tags.normalized_name LIKE ? ESCAPE '!'", [substr($prefix, 1)]));
            } else {
                $query->whereRaw("normalized_name LIKE ? ESCAPE '!'", [$prefix]);
            }
        }
        $options->apply($query, $scope, $principal);
        if ($term === '') {
            $query->orderByDesc('created_at')->orderByDesc('id');
        } else {
            $query->orderBy('normalized_name')->orderBy('id');
        }
        $page = $query->cursorPaginate((int) ($data['limit'] ?? 36), SearchCards::COLUMNS, 'cursor', $cursor);
        $next = $page->nextCursor()?->encode();

        return response()->json([
            'items' => app(SearchCards::class)->present($scope, $principal, $this->sources->visible($scope, $principal, $page->items())),
            'hasMore' => $next !== null,
            'nextCursor' => $next === null ? null : Crypt::encryptString(json_encode([
                'scope' => $fingerprint, 'cursor' => $next, 'expires' => time() + 900,
            ], JSON_THROW_ON_ERROR)),
        ])->header('Cache-Control', 'private, no-store');
    }

    public function filterOptions(Request $request, string $workspace, FilterChoices $choices): JsonResponse
    {
        $principal = Principal::fromUser($request->user());
        $w = $this->access->resolve($principal, $workspace);

        return response()->json($choices->page($request, $w, $principal));
    }

    public function tagDirectory(Request $request, string $workspace, TagDirectory $tags): JsonResponse
    {
        $principal = Principal::fromUser($request->user());
        $resolved = $this->access->resolve($principal, $workspace);

        return response()->json($tags->page($request, $resolved, $principal));
    }

    public function references(Request $request, string $workspace, MediaReferences $references): JsonResponse
    {
        $data = $request->validate(['references' => ['present', 'array', 'max:120'], 'references.*' => ['required', 'array:assetId,versionId,rendition'], 'references.*.assetId' => ['required', 'ulid'], 'references.*.versionId' => ['nullable', 'ulid'], 'references.*.rendition' => ['nullable', 'string', 'regex:/\A[a-zA-Z][a-zA-Z0-9_-]{0,63}\z/']]);

        return response()->json(['items' => $references->resolve(Principal::fromUser($request->user()), $workspace, $data['references'])]);
    }

    public function status(Request $request, string $workspace): JsonResponse
    {
        $principal = Principal::fromUser($request->user());
        $w = $this->access->resolve($principal, $workspace);
        $data = $request->validate(['ids' => ['required', 'array', 'max:120'], 'ids.*' => ['required', 'ulid']]);
        $pending = DB::table('fms_renditions')->selectRaw('1')->whereColumn('version_id', 'fms_entries.current_version_id')
            ->whereNotNull('replacement_recipe')->whereIn('state', ['queued', 'processing']);
        $rows = DB::table('fms_entries')->where('workspace_id', $w->id)->whereIn('public_id', $data['ids'])->whereNull('trashed_at')
            ->select(['id', 'public_id', 'kind', 'name', 'media_type', 'mime_type', 'note_excerpt', 'note_background', 'audio_waveform', 'audio_waveform_version', 'size_bytes', 'current_version_id', 'created_at', 'updated_at', 'photo_created', 'revision', 'trashed_at', 'width', 'height', 'thumbnail_state', 'thumbnail_version_id', 'thumbnail_key', 'preview_state', 'preview_version_id', 'preview_key', 'source_kind'])
            ->selectRaw('EXISTS ('.$pending->toSql().') AS renditions_refreshing', $pending->getBindings())
            ->get();
        $refreshing = $rows->keyBy('public_id');

        return response()->json(['items' => array_map(
            static fn (array $item): array => [...$item, 'renditionsRefreshing' => (bool) $refreshing[$item['id']]->renditions_refreshing],
            $this->visibleCards($request, $w, $principal, $rows),
        )]);
    }

    public function neighbors(Request $request, string $workspace, string $entry): JsonResponse
    {
        $principal = Principal::fromUser($request->user());
        $w = $this->access->resolve($principal, $workspace);
        $data = $request->validate([
            'parent' => ['nullable', 'ulid'], 'view' => ['nullable', 'in:files,photos,starred,recent'],
            'search' => ['nullable', 'string', 'max:100'], 'direction' => ['required', 'in:next,previous'],
            'limit' => ['nullable', 'integer', 'min:1', 'max:120'], 'cursor' => ['nullable', 'string', 'max:4096'],
        ]);
        $view = $data['view'] ?? 'files';
        $options = BrowseOptions::from($request, $view, neighbors: true);
        $photos = PhotosOptions::from($request, $view);
        if (in_array($view, ['starred', 'recent'], true)) {
            abort_if(isset($data['parent']), 422, 'Personal views are scoped to the whole workspace.');
            $this->access->rememberRead($principal, $w);
            $page = $this->personal->neighbors($principal, $workspace, $entry, $view, $data['search'] ?? '', $data['direction'], $data['cursor'] ?? null, (int) ($data['limit'] ?? 60));

            return response()->json($this->personalPage($request, $w, $page));
        }
        $parentId = $this->entries->parentId($w->id, $data['parent'] ?? null);
        $query = DB::table('fms_entries')->where('workspace_id', $w->id)->where('kind', 'file')->where('sort_group', 1)->whereNull('trashed_at');
        if (config('media-studio.application_files.enabled') === true) {
            $query->where('source_kind', 'managed');
        }
        if ($view === 'photos') {
            $photos->apply($query, $w, $principal);
        } else {
            $query->where('parent_scope', $parentId ?? 0);
        }
        $search = mb_strtolower(trim($data['search'] ?? ''), 'UTF-8');
        if ($search !== '') {
            $query->whereRaw("normalized_name LIKE ? ESCAPE '!'", [str_replace(['!', '%', '_'], ['!!', '!%', '!_'], $search).'%']);
        }
        $options->apply($query, $w, $principal);
        $column = $view === 'photos' ? 'photo_created' : $options->column();
        $anchor = (clone $query)->where('public_id', $entry)->first(['id', 'source_kind', $column]);
        abort_if($anchor === null, 404);
        $this->sources->readable($w, $principal, $anchor);

        $next = $data['direction'] === 'next';
        $ascending = $next === (($view === 'photos' ? 'desc' : $options->direction) === 'asc');
        $comparison = $ascending ? '>' : '<';
        $order = $ascending ? 'asc' : 'desc';
        $scope = hash('sha256', json_encode(['neighbors', $principal->key(), $workspace, $parentId, $view, $search, $data['direction'], $options->scope(), $view === 'photos' ? $photos->scope() : null], JSON_THROW_ON_ERROR));
        $value = $anchor->{$column};
        $id = $anchor->id;
        if (isset($data['cursor'])) {
            try {
                $payload = json_decode(Crypt::decryptString($data['cursor']), true, 8, JSON_THROW_ON_ERROR);
            } catch (DecryptException|\JsonException) {
                abort(422, 'Invalid preview cursor.');
            }
            abort_unless(is_array($payload) && ($payload['scope'] ?? null) === $scope
                && ($payload['anchor'] ?? null) === $entry && ($payload['expires'] ?? 0) > time(), 422, 'Cursor does not match this preview.');
            $value = $payload['value'];
            $id = $payload['id'];
        }
        $query->where(function ($q) use ($column, $value, $id, $comparison): void {
            $q->where($column, $comparison, $value)
                ->orWhere(fn ($tie) => $tie->where($column, $value)->where('id', $comparison, $id));
        });
        $limit = (int) ($data['limit'] ?? 60);
        $rows = $query->orderBy($column, $order)->orderBy('id', $order)->limit($limit + 1)
            ->get(array_unique(['id', 'public_id', 'kind', 'name', 'normalized_name', 'media_type', 'mime_type', 'note_excerpt', 'note_background', 'audio_waveform', 'audio_waveform_version', 'size_bytes', 'current_version_id', 'created_at', 'updated_at', 'photo_created', 'revision', 'trashed_at', 'width', 'height', 'thumbnail_state', 'thumbnail_version_id', 'thumbnail_key', 'preview_state', 'preview_version_id', 'preview_key', 'source_kind', $column]));
        $hasMore = $rows->count() > $limit;
        $scanned = $rows->take($limit);
        $items = $this->sources->visible($w, $principal, $scanned);
        $visibleEdge = last($items);
        $scannedEdge = $scanned->last();
        $cursor = null;
        if ($hasMore && $scannedEdge->id !== ($visibleEdge->id ?? null)) {
            $cursor = Crypt::encryptString(json_encode([
                'scope' => $scope, 'anchor' => $visibleEdge->public_id ?? $entry,
                'value' => $scannedEdge->{$column}, 'id' => $scannedEdge->id, 'expires' => time() + 3600,
            ], JSON_THROW_ON_ERROR));
        }

        return response()->json([
            'items' => $this->cardsWithPersonalState($request, $w, $principal, $next ? $items : array_reverse($items)),
            'nextCursor' => $next ? $cursor : null, 'previousCursor' => $next ? null : $cursor,
            'hasMore' => $hasMore, 'canWrite' => in_array($w->role, ['owner', 'admin', 'editor'], true) && app(StudioPermissions::class)->allows($request->user(), 'write', $w),
        ]);
    }

    /** @return list<array<string, mixed>> */
    private function visibleCards(Request $request, object $workspace, Principal $principal, iterable $rows): array
    {
        return $this->cardsWithPersonalState($request, $workspace, $principal, $this->sources->visible($workspace, $principal, $rows));
    }

    /** @param list<object> $rows @return list<array<string, mixed>> */
    private function cardsWithPersonalState(Request $request, object $workspace, Principal $principal, array $rows): array
    {
        $states = $this->personal->hydrate($principal, $workspace, $rows);

        $cards = array_map(fn (object $row): array => [
            ...$this->entries->card($row, $workspace->public_id),
            'starred' => $states[$row->public_id]['starred'] ?? false,
        ], $rows);
        $thumbnail = $request->validate(['thumbnailPreset' => ['nullable', 'string', 'regex:/\A[a-zA-Z][a-zA-Z0-9_-]{0,63}\z/']]);

        return app(ThumbnailProjection::class)->apply($workspace->public_id, $cards, $thumbnail['thumbnailPreset'] ?? null);
    }

    /** @param array{items: list<object>, nextCursor: ?string, previousCursor?: ?string, hasMore: bool} $page */
    private function personalPage(Request $request, object $workspace, array $page): array
    {
        return [
            'items' => array_map(fn (object $row): array => [
                ...$this->entries->card($row, $workspace->public_id),
                'starred' => $row->personal_starred_at !== null,
            ], $page['items']),
            'nextCursor' => $page['nextCursor'],
            'previousCursor' => $page['previousCursor'] ?? null,
            'hasMore' => $page['hasMore'],
            'canWrite' => in_array($workspace->role, ['owner', 'admin', 'editor'], true) && app(StudioPermissions::class)->allows($request->user(), 'write', $workspace),
        ];
    }

    public function details(Request $request, string $workspace, string $entry, EntryOperations $operations): JsonResponse
    {
        $principal = Principal::fromUser($request->user());
        $w = $this->access->resolve($principal, $workspace);
        $row = $operations->resolveDetails($w, $entry);
        $this->sources->readable($w, $principal, $row);
        $states = $this->personal->hydrate($principal, $w, [$row]);

        $renditions = $row->current_version_id === null ? [] : Renditions::published()
            ->where('entry_id', $row->id)->where('version_id', $row->current_version_id)
            ->orderBy('preset')->limit(64)->get(['preset', 'mime_type', 'size_bytes', 'width', 'height'])->map(
                fn (object $variant): array => [
                    'name' => $variant->preset,
                    'mimeType' => $variant->mime_type,
                    'bytes' => (int) $variant->size_bytes,
                    'width' => $variant->width,
                    'height' => $variant->height,
                ],
            )->all();

        $details = $operations->formatDetails($w, $row);
        $details['tags'] = app(EntryTags::class)->forEntry((int) $row->id);
        $permissions = app(StudioPermissions::class);
        $actor = $request->user();
        $details['canEditTags'] = $row->source_kind === 'managed' && $details['trashedAt'] === null
            && in_array($w->role, ['owner', 'admin', 'editor'], true)
            && $permissions->allows($actor, 'write', $w) && $permissions->allows($actor, 'tags.manage', $w);
        if (in_array($row->media_type, ['image', 'video'], true) && $details['versionId'] === $row->current_version_id && $details['trashedAt'] === null
            && $permissions->allows($actor, 'ai.view', $w)) {
            $insights = app(ImageInsights::class)->forEntry($row, $permissions->allows($actor, 'ai.review', $w));
            if ($insights !== []) {
                $details['imageInsights'] = $insights;
            }
        }

        return response()->json([...$details, 'starred' => $states[$entry]['starred'] ?? false, 'renditions' => $renditions])
            ->header('Cache-Control', 'private, no-store');
    }

    public function star(Request $request, string $workspace, string $entry): JsonResponse
    {
        $data = $request->validate(['starred' => ['required', 'boolean']]);

        return response()->json($this->personal->setStar(Principal::fromUser($request->user()), $workspace, $entry, (bool) $data['starred']));
    }

    public function visit(Request $request, string $workspace, string $entry): JsonResponse
    {
        $this->personal->recordView(Principal::fromUser($request->user()), $workspace, $entry);

        return response()->json(null, 204);
    }
}
