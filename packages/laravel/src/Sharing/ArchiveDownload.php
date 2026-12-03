<?php

declare(strict_types=1);

namespace UseFlex\MediaStudio\Sharing;

use Generator;
use HashContext;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Symfony\Component\HttpFoundation\StreamedResponse;
use UseFlex\MediaStudio\Access\SourcePolicy;
use UseFlex\MediaStudio\Identity\Principal;
use UseFlex\MediaStudio\Library\AssetRights;
use ZipStream\CompressionMethod;
use ZipStream\ZipStream;

/** Streams indexed originals; it never scans storage or buffers file contents. */
final class ArchiveDownload
{
    private const INSPECTION_BATCH_SIZE = 120;

    public function __construct(private SourcePolicy $sources, private Shares $shares) {}

    public function response(object $workspace, Principal $principal, array $roots, callable $authorize, string $name): StreamedResponse
    {
        $limit = max(1, min(50000, (int) config('media-studio.downloads.max_archive_entries', 10000)));
        $count = 0;
        $pending = [];
        foreach ($this->walk($workspace, $principal, $roots) as [$row]) {
            abort_if(++$count > $limit, 413, 'This archive exceeds the configured item limit.');
            if ($row->kind === 'file') {
                $pending[] = (int) $row->id;
                if (count($pending) === 120) {
                    AssetRights::assertAvailable($pending);
                    $pending = [];
                }
            }
        }

        if ($pending !== []) {
            AssetRights::assertAvailable($pending);
        }

        return response()->streamDownload(function () use ($workspace, $principal, $roots, $authorize, $limit): void {
            $this->write($workspace, $principal, $roots, $authorize, null, $limit);
        }, $name.'.zip', ['Content-Type' => 'application/zip', 'Cache-Control' => 'private, no-store', 'X-Content-Type-Options' => 'nosniff']);
    }

    /** Write a ZIP to an output stream and return a fingerprint of its live contents. */
    public function write(object $workspace, Principal $principal, array $roots, callable $authorize, mixed $output, int $limit): string
    {
        $zip = new ZipStream(outputStream: $output, sendHttpHeaders: false, defaultCompressionMethod: CompressionMethod::STORE);
        $hash = hash_init('sha256');
        $count = 0;
        $rootIds = array_column($roots, 'id');
        foreach ($this->walk($workspace, $principal, $roots) as [$row, $path]) {
            if ($output === null && connection_aborted()) {
                throw new \RuntimeException('Archive download was interrupted.');
            }
            abort_if(++$count > $limit, 413);
            $currentWorkspace = $authorize() ?? $workspace;
            $current = $this->archiveEntries($currentWorkspace)->where('e.id', $row->id)->first();
            abort_if($current === null || $this->shares->accessible($currentWorkspace, $principal, [$current], $rootIds) === [], 404);
            $this->assertUnchanged($row, $current);
            $this->hashEntry($hash, $current, $path);
            if ($current->kind === 'folder') {
                $zip->addFile($path.'/', '');

                continue;
            }

            $this->authorizeOriginal($currentWorkspace, $principal, $current);
            $stream = Storage::disk($current->disk)->readStream($current->object_key);
            abort_unless(is_resource($stream), 404);
            try {
                $zip->addFileFromStream($path, $stream, exactSize: (int) $current->size_bytes);
            } finally {
                fclose($stream);
            }
        }
        $zip->finish();

        return hash_final($hash);
    }

    public function fingerprint(object $workspace, Principal $principal, array $roots, int $limit): string
    {
        return $this->inspect($workspace, $principal, $roots, $limit)['fingerprint'];
    }

    /** @return array{fingerprint: string, expiring: bool} */
    public function inspect(object $workspace, Principal $principal, array $roots, int $limit): array
    {
        $expiring = false;
        $hash = hash_init('sha256');
        $count = 0;
        $batch = [];
        $rootIds = array_column($roots, 'id');
        foreach ($this->walk($workspace, $principal, $roots) as $entry) {
            abort_if(++$count > $limit, 413);
            $batch[] = $entry;
            if (count($batch) === self::INSPECTION_BATCH_SIZE) {
                $batchExpires = $this->inspectBatch($workspace, $principal, $rootIds, $batch, $hash);
                $expiring = $expiring || $batchExpires;
                $batch = [];
            }
        }
        if ($batch !== []) {
            $batchExpires = $this->inspectBatch($workspace, $principal, $rootIds, $batch, $hash);
            $expiring = $expiring || $batchExpires;
        }

        return ['fingerprint' => hash_final($hash), 'expiring' => $expiring];
    }

    /** @param list<array{object, string}> $batch */
    private function inspectBatch(object $workspace, Principal $principal, array $roots, array $batch, HashContext $hash): bool
    {
        $ids = array_unique(array_map(static fn (array $entry) => $entry[0]->id, $batch));
        $rows = $this->archiveEntries($workspace)->whereIn('e.id', $ids)->get()->all();
        $available = array_column($this->shares->accessible($workspace, $principal, $rows, $roots), null, 'id');
        $expiring = false;
        foreach ($batch as [$snapshot, $path]) {
            $row = $available[$snapshot->id] ?? null;
            abort_if($row === null, 404);
            $this->assertUnchanged($snapshot, $row);
            $this->hashEntry($hash, $row, $path);
            if ($row->kind === 'file') {
                $expiry = $this->authorizeOriginal($workspace, $principal, $row);
                $expiring = $expiring || $expiry !== null;
            }
        }

        return $expiring;
    }

    private function archiveEntries(object $workspace): Builder
    {
        return DB::table('fms_entries as e')
            ->leftJoin('fms_asset_versions as v', fn ($join) => $join->on('v.id', '=', 'e.current_version_id')->on('v.entry_id', '=', 'e.id'))
            ->leftJoin('fms_asset_rights as rights', 'rights.entry_id', '=', 'e.id')
            ->where('e.workspace_id', $workspace->id)->whereNull('e.trashed_at')->whereNull('e.purging_at')
            ->select('e.id', 'e.parent_id', 'e.revision', 'e.current_version_id', 'e.kind', 'e.source_kind', 'e.name',
                'v.id as archive_version_id', 'v.disk', 'v.object_key', 'v.size_bytes', 'rights.expires_at as archive_expiry');
    }

    private function authorizeOriginal(object $workspace, Principal $principal, object $row): ?int
    {
        abort_if($row->archive_version_id === null, 404);
        $expiry = AssetRights::authorizeExpiry($row->archive_expiry);
        if ($row->source_kind !== 'managed') {
            $this->sources->original($workspace, $principal, $row);
        }

        return $expiry;
    }

    private function assertUnchanged(object $snapshot, object $current): void
    {
        abort_unless($snapshot->revision === $current->revision && $snapshot->parent_id === $current->parent_id
            && $snapshot->name === $current->name && $snapshot->current_version_id === $current->current_version_id, 409,
            'The collection changed. Prepare a new archive.');
    }

    private function hashEntry(HashContext $hash, object $row, string $path): void
    {
        hash_update($hash, json_encode([$row->id, $row->parent_id, $row->revision, $row->current_version_id, $path], JSON_THROW_ON_ERROR));
    }

    private function walk(object $workspace, Principal $principal, array $roots): Generator
    {
        $names = [];
        foreach ($roots as $root) {
            $name = $this->uniqueName($root, $names);
            yield from $this->walkEntry($workspace, $principal, $root, $name, 0);
        }
    }

    private function walkEntry(object $workspace, Principal $principal, object $row, string $path, int $depth): Generator
    {
        abort_if($depth > 64, 422, 'Folder nesting is too deep.');
        yield [$row, $path];
        if ($row->kind !== 'folder') {
            return;
        }
        $last = 0;
        $names = [];
        do {
            $batch = DB::table('fms_entries')->where('workspace_id', $workspace->id)->where('parent_id', $row->id)
                ->whereNull('trashed_at')->whereNull('purging_at')->where('id', '>', $last)->orderBy('id')->limit(100)
                ->get(['id', 'public_id', 'parent_id', 'revision', 'current_version_id', 'kind', 'source_kind', 'name']);
            foreach ($this->sources->visible($workspace, $principal, $batch->all()) as $child) {
                yield from $this->walkEntry($workspace, $principal, $child, $path.'/'.$this->uniqueName($child, $names), $depth + 1);
            }
            if ($batch->isNotEmpty()) {
                $last = $batch->last()->id;
            }
        } while ($batch->count() === 100);
    }

    private function uniqueName(object $row, array &$names): string
    {
        $name = $this->safeName($row->name);
        $key = mb_strtolower($name);
        if (isset($names[$key])) {
            $base = $name.'-'.$row->public_id;
            $name = $base;
            $key = mb_strtolower($name);
            for ($suffix = 2; isset($names[$key]); $suffix++) {
                $name = $base.'-'.$suffix;
                $key = mb_strtolower($name);
            }
        }
        $names[$key] = true;

        return $name;
    }

    private function safeName(string $name): string
    {
        $name = trim((string) preg_replace('~[\\\\/\x00-\x1f\x7f]+~u', '_', $name), ' .');

        return $name === '' ? 'unnamed' : $name;
    }
}
