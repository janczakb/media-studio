<?php

declare(strict_types=1);

namespace UseFlex\MediaStudio\Http;

use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use UseFlex\MediaStudio\Access\SourcePolicy;
use UseFlex\MediaStudio\Access\StudioPermissions;
use UseFlex\MediaStudio\Access\WorkspaceAccess;
use UseFlex\MediaStudio\Identity\Principal;
use UseFlex\MediaStudio\Integrations\Spatie\SourceIndexer;
use UseFlex\MediaStudio\Library\AssetRights;
use UseFlex\MediaStudio\Library\BulkEntries;
use UseFlex\MediaStudio\Library\CopiedOriginal;
use UseFlex\MediaStudio\Library\Entries;
use UseFlex\MediaStudio\Library\EntryOperations;
use UseFlex\MediaStudio\Library\EntryTags;
use UseFlex\MediaStudio\Library\FileReplacement;
use UseFlex\MediaStudio\Library\ImageDrawing;
use UseFlex\MediaStudio\Library\UploadAsset;
use UseFlex\MediaStudio\Navigation\NavigationOperations;
use UseFlex\MediaStudio\Processing\ThumbnailProcessor;
use UseFlex\MediaStudio\Trash\TreeOperations;
use UseFlex\MediaStudio\Uploads\AcceptedFiles;

final class FileOperationsController
{
    public function __construct(private WorkspaceAccess $access, private Entries $entries, private SourcePolicy $sources) {}

    public function upload(Request $request, string $workspace, UploadAsset $uploads): JsonResponse
    {
        $principal = Principal::fromUser($request->user());
        $w = $this->access->resolve($principal, $workspace, write: true);
        $data = $request->validate([
            'parent' => ['nullable', 'ulid'],
            'file' => ['required', 'file', 'max:'.config('media-studio.upload.max_kilobytes')],
        ]);
        $key = self::uploadKey($request);
        $parentId = $this->entries->parentId($w->id, $data['parent'] ?? null);
        $entry = $uploads->execute($w, $principal, $parentId, $data['file'], $key);

        return response()->json($this->entries->card($entry, $w->public_id), 201);
    }

    public function replaceFile(Request $request, string $workspace, string $entry, UploadAsset $uploads): JsonResponse
    {
        $principal = Principal::fromUser($request->user());
        $data = $request->validate([
            'revision' => ['required', 'integer', 'min:1'],
            'file' => ['required', 'file', 'max:'.config('media-studio.upload.max_kilobytes')],
        ]);
        $destination = function (bool $lock) use ($request, $principal, $workspace): object {
            $current = $this->access->resolve($principal, $workspace, write: true, lock: $lock);
            $permissions = app(StudioPermissions::class);
            $permissions->authorize($request->user(), 'view', $current);
            $permissions->authorize($request->user(), 'uploads.create', $current);

            return $current;
        };
        $w = $destination(false);
        $row = $this->managedOriginal($w, $entry);
        $updated = $uploads->execute($w, $principal, $row->parent_id, $data['file'], self::uploadKey($request),
            workspaceResolver: $destination, replacement: new FileReplacement((int) $row->id, (int) $data['revision'], $row->name));

        return response()->json($this->entries->card($updated, $w->public_id));
    }

    public function duplicateFile(Request $request, string $workspace, string $entry, UploadAsset $uploads): JsonResponse
    {
        $principal = Principal::fromUser($request->user());
        $data = $request->validate([
            'revision' => ['required', 'integer', 'min:1'],
            'name' => ['required', 'string', 'max:191'],
        ]);
        $key = self::uploadKey($request);
        $destination = function (bool $lock) use ($request, $principal, $workspace): object {
            $current = $this->access->resolve($principal, $workspace, write: true, lock: $lock);
            app(StudioPermissions::class)->authorize($request->user(), 'files.download', $current);
            app(StudioPermissions::class)->authorize($request->user(), 'view', $current);

            return $current;
        };
        $w = $destination(false);
        $row = $this->managedOriginal($w, $entry);
        AssetRights::assertAvailable([(int) $row->id]);
        $uploads->validateName(trim($data['name']));
        abort_unless((int) $row->revision === (int) $data['revision'], 409, 'The source file changed. Reload before duplicating it.');
        $version = DB::table('fms_asset_versions')->where('entry_id', $row->id)->where('id', $row->current_version_id)->firstOrFail();
        AcceptedFiles::assertAllowed($w, trim($data['name']), $version->mime_type);
        $maximum = (int) config('media-studio.upload.max_kilobytes', 25600) * 1024;
        abort_if($version->size_bytes > $maximum, 422, 'This file exceeds the copy size limit.');
        $temp = tmpfile();
        abort_unless(is_resource($temp), 503);
        try {
            $stream = Storage::disk($version->disk)->readStream($version->object_key);
            abort_unless(is_resource($stream), 404);
            try {
                $bytes = stream_copy_to_stream($stream, $temp, (int) $version->size_bytes + 1);
            } finally {
                fclose($stream);
            }
            $path = stream_get_meta_data($temp)['uri'];
            abort_unless($bytes === (int) $version->size_bytes && $bytes <= $maximum, 409, 'The source changed during copying.');
            $copy = $uploads->execute(
                $w, $principal, $row->parent_id, new UploadedFile($path, $data['name'], null, null, true), $key,
                beforePublish: function () use ($w, $entry, $row): void {
                    $source = $this->managedOriginal($w, $entry);
                    AssetRights::assertAvailable([(int) $source->id]);
                    abort_unless($source->revision === $row->revision && $source->current_version_id === $row->current_version_id, 409,
                        'The source file changed. Reload before duplicating it.');
                },
                workspaceResolver: $destination,
                copySource: new CopiedOriginal($version->id, $version->sha256),
            );
            abort_if($copy->trashed_at !== null || $copy->purging_at !== null, 410, 'The copy is no longer available.');

            return response()->json($this->entries->card($copy, $w->public_id), 201);
        } finally {
            fclose($temp);
        }
    }

    public function optimize(Request $request, string $workspace, string $entry, ThumbnailProcessor $processor): JsonResponse
    {
        $principal = Principal::fromUser($request->user());
        $data = $request->validate([
            'revision' => ['required', 'integer', 'min:1'],
            'replace' => ['sometimes', 'boolean'],
            'retention' => ['sometimes', 'in:keep,prune'],
        ]);
        $row = DB::transaction(function () use ($principal, $workspace, $entry, $data, $processor): object {
            $resolved = $this->access->resolve($principal, $workspace, write: true, lock: true);
            $row = $this->entries->resolve($resolved->id, $entry);
            $this->sources->managed($row);
            abort_if($row->trashed_at !== null, 404);
            abort_unless((int) $row->revision === (int) $data['revision'], 409, 'This item changed. Refresh before optimizing.');
            abort_unless($processor->supports($row), 422, 'Image conversion is unavailable for this file.');
            $processor->schedule($resolved, $row, $principal, replace: ($data['replace'] ?? false) ? ($data['retention'] ?? 'keep') : null);

            return $row;
        }, 3);

        $fresh = DB::table('fms_entries')->where('id', $row->id)->first();
        abort_if($fresh === null, 404);
        $refreshing = DB::table('fms_renditions')->where('version_id', $fresh->current_version_id)
            ->whereNotNull('replacement_recipe')->whereIn('state', ['queued', 'processing'])->exists();

        return response()->json([...$this->entries->card($fresh, $workspace), 'renditionsRefreshing' => $refreshing]);
    }

    public function bulk(Request $request, string $workspace, BulkEntries $bulk): JsonResponse
    {
        $data = $request->validate([
            'operation' => ['required', 'in:move,trash,restore'],
            'items' => ['required', 'array', 'list', 'min:1', 'max:'.BulkEntries::MAX_ITEMS],
            'items.*' => ['required', 'array:id,revision'],
            'items.*.id' => ['required', 'ulid', 'distinct:ignore_case'],
            'items.*.revision' => ['required', 'integer', 'min:1'],
            'requestId' => ['sometimes', 'string', 'min:16', 'max:64', 'regex:/\A[a-zA-Z0-9_-]+\z/'],
            'parent' => ['present_if:operation,move', 'prohibited_unless:operation,move', 'nullable', 'ulid'],
        ]);
        $items = array_map(fn (array $item): array => [
            'id' => $item['id'], 'revision' => (int) $item['revision'],
        ], $data['items']);
        $principal = Principal::fromUser($request->user());
        if ($data['operation'] !== 'move' && app(TreeOperations::class)->required($workspace, $items)) {
            return response()->json(app(TreeOperations::class)->admit($principal, $workspace, $data['operation'], $items, $data['requestId'] ?? (string) Str::uuid()), 202);
        }
        $write = function () use ($bulk, $principal, $workspace, $data, $items): array {
            $rows = $bulk->execute($principal, $workspace, $data['operation'], $items, $data['parent'] ?? null);
            $w = (object) ['public_id' => $workspace];

            return ['items' => array_map(fn (object $row): array => $this->entries->card($row, $w->public_id), $rows)];
        };
        $result = isset($data['requestId']) && $data['operation'] === 'move'
            ? app(NavigationOperations::class)->run($principal, $workspace, $data['requestId'], $data, array_column($items, 'id'), $write)
            : $write();

        return response()->json($result);
    }

    public function update(Request $request, string $workspace, string $entry, EntryOperations $operations): JsonResponse
    {
        $data = $request->validate([
            'requestId' => ['sometimes', 'string', 'min:16', 'max:64', 'regex:/\A[a-zA-Z0-9_-]+\z/'],
            'revision' => ['required', 'integer', 'min:1'],
            'name' => ['sometimes', 'required', 'string', 'max:191'],
            'parent' => ['sometimes', 'nullable', 'ulid'],
            'drawing' => ['sometimes', new ImageDrawing],
            'metadata' => ['sometimes', 'array:alt,caption,description'],
            'metadata.alt' => ['nullable', 'string', 'max:500'],
            'metadata.caption' => ['nullable', 'string', 'max:2000'],
            'metadata.description' => ['nullable', 'string', 'max:10000'],
        ]);
        $principal = Principal::fromUser($request->user());
        $command = $data;
        unset($data['requestId']);
        $write = function () use ($operations, $principal, $workspace, $entry, $data): array {
            $row = $operations->execute($principal, $workspace, $entry, 'update', $data);

            return ['items' => [$this->entries->card($row, $workspace)]];
        };
        if (isset($command['requestId']) && array_diff(array_keys($data), ['revision', 'name', 'parent']) === []) {
            $result = app(NavigationOperations::class)->run($principal, $workspace, $command['requestId'], ['entry' => $entry, ...$command], [$entry], $write);

            return response()->json([...$result['items'][0], 'operationId' => $result['operationId'], 'undoAvailable' => $result['undoAvailable']]);
        }

        return response()->json($write()['items'][0]);
    }

    public function trash(Request $request, string $workspace, string $entry, EntryOperations $operations): JsonResponse
    {
        $data = $request->validate(['revision' => ['required', 'integer', 'min:1'], 'requestId' => ['sometimes', 'string', 'min:16', 'max:64']]);
        $items = [['id' => $entry, 'revision' => (int) $data['revision']]];
        if (app(TreeOperations::class)->required($workspace, $items)) {
            $kind = $request->route()->getActionMethod() === 'restore' ? 'restore' : 'trash';

            return response()->json(app(TreeOperations::class)->admit(Principal::fromUser($request->user()), $workspace, $kind, $items, $data['requestId'] ?? (string) Str::uuid()), 202);
        }
        $row = $operations->execute(Principal::fromUser($request->user()), $workspace, $entry, 'trash', $data);

        return response()->json($this->entries->card($row, $workspace));
    }

    public function restore(Request $request, string $workspace, string $entry, EntryOperations $operations): JsonResponse
    {
        $data = $request->validate(['revision' => ['required', 'integer', 'min:1'], 'requestId' => ['sometimes', 'string', 'min:16', 'max:64']]);
        $items = [['id' => $entry, 'revision' => (int) $data['revision']]];
        if (app(TreeOperations::class)->required($workspace, $items)) {
            $kind = $request->route()->getActionMethod() === 'restore' ? 'restore' : 'trash';

            return response()->json(app(TreeOperations::class)->admit(Principal::fromUser($request->user()), $workspace, $kind, $items, $data['requestId'] ?? (string) Str::uuid()), 202);
        }
        $row = $operations->execute(Principal::fromUser($request->user()), $workspace, $entry, 'restore', $data);

        return response()->json($this->entries->card($row, $workspace));
    }

    public function replaceTags(Request $request, string $workspace, string $entry, EntryTags $tags): JsonResponse
    {
        $data = $request->validate(['revision' => ['required', 'integer', 'min:1'], 'tags' => ['present', 'array', 'max:32']]);

        return response()->json($tags->replace(Principal::fromUser($request->user()), $workspace, $entry, (int) $data['revision'], $data['tags']));
    }

    public function syncSpatie(Request $request, string $workspace, string $mount, SourceIndexer $indexer): JsonResponse
    {
        $principal = Principal::fromUser($request->user());
        $data = $request->validate(['cursor' => ['nullable', 'string', 'max:4096'], 'limit' => ['nullable', 'integer', 'min:1', 'max:120']]);

        return response()->json($indexer->syncPage($principal, $workspace, $mount, $data['cursor'] ?? null, (int) ($data['limit'] ?? 60)));
    }

    private function managedOriginal(object $workspace, string $entry): object
    {
        $row = $this->entries->resolve($workspace->id, $entry);
        abort_unless($row->kind === 'file' && $row->current_version_id !== null && $row->trashed_at === null && $row->purging_at === null, 404);
        $this->sources->managed($row);

        return $row;
    }

    private static function uploadKey(Request $request): string
    {
        $key = $request->header('Idempotency-Key');
        abort_unless(is_string($key) && preg_match('/\A[a-zA-Z0-9_-]{16,128}\z/', $key), 422, 'A valid Idempotency-Key is required.');

        return $key;
    }
}
