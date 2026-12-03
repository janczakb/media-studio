<?php

declare(strict_types=1);

namespace UseFlex\MediaStudio\Http;

use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Symfony\Component\HttpFoundation\StreamedResponse;
use UseFlex\MediaStudio\Access\SourcePolicy;
use UseFlex\MediaStudio\Delivery\DeliveryResource;
use UseFlex\MediaStudio\Renditions\Renditions;
use UseFlex\MediaStudio\Sharing\ArchiveDownload;
use UseFlex\MediaStudio\Sharing\PinnedShareVersion;
use UseFlex\MediaStudio\Sharing\Shares;

final class SharedFileController
{
    public function __construct(private Shares $shares, private SourcePolicy $sources) {}

    public function archive(Request $request, string $token, ArchiveDownload $archives): StreamedResponse
    {
        [$share, $workspace, $principal] = $this->shares->context($request, $token);
        abort_unless($share->allow_download && $share->allow_archive, 403);
        $data = $request->validate(['parent' => ['nullable', 'ulid']]);
        if (isset($data['parent'])) {
            $folder = $this->shares->entry($share, $workspace, $principal, $data['parent']);
            abort_unless($folder->kind === 'folder', 404);
            $roots = [$folder];
        } else {
            $roots = DB::table('fms_share_entries as s')->join('fms_entries as e', 'e.id', '=', 's.entry_id')
                ->where('s.share_id', $share->id)->where('e.workspace_id', $workspace->id)->whereNull('e.trashed_at')
                ->orderBy('s.position')->limit(120)->select('e.*')->get()->all();
            $roots = $this->shares->accessible($workspace, $principal, $roots);
        }
        abort_if($roots === [], 404);

        return $archives->response($workspace, $principal, $roots, function () use ($request, $token, $share, $data): object {
            [$current, $workspace, $principal] = $this->shares->context($request, $token);
            abort_unless($current->allow_download && $current->allow_archive && (int) $current->revision === (int) $share->revision, 403);
            if (isset($data['parent'])) {
                $this->shares->entry($current, $workspace, $principal, $data['parent']);
            }

            return $workspace;
        }, 'shared-collection');
    }

    public function content(Request $request, string $token, string $entry, string $operation): \Symfony\Component\HttpFoundation\Response
    {
        [$share, $workspace, $principal] = $this->shares->context($request, $token);
        $row = $this->shares->entry($share, $workspace, $principal, $entry);
        abort_unless($row->kind === 'file' && $row->current_version_id !== null, 404);
        abort_if($operation === 'download' && ! $share->allow_download, 403);
        if ($share->pinned_version_id !== null) {
            $version = PinnedShareVersion::find($share, $row);
            abort_unless($version !== null && ($operation === 'download' || ($operation === 'preview' && MediaResponse::allowsInline($version->mime_type))), 404);
            $record = (object) [...(array) $version, 'id' => $row->id, 'current_version_id' => $version->id, 'source_kind' => $row->source_kind, 'name' => $row->name];
            $this->sources->original($workspace, $principal, $record);

            return app(MediaResponse::class)->stream($request->duplicate(['download' => $operation === 'download']), $record, DeliveryResource::fromRecord(
                $record, $workspace->public_id, $version->id, str_starts_with($version->mime_type, 'video/') && $operation !== 'download' ? 'video' : 'original',
                download: $operation === 'download', expiresAt: $share->expires_at === null ? null : strtotime($share->expires_at),
            ), allowRedirect: false);
        }
        if ($operation !== 'download') {
            $role = $operation;
            if ($row->{$role.'_state'} === 'ready' && $row->{$role.'_version_id'} === $row->current_version_id) {
                $mime = $role === 'thumbnail' ? $this->sources->thumbnailMime($workspace, $principal, $row) : $this->sources->previewMime($workspace, $principal, $row);
                $disk = $row->{$role.'_disk'};
                $key = $row->{$role.'_key'};
                $size = null;
                if ($row->source_kind === 'managed' && $row->{$role.'_preset'} !== null) {
                    $rendition = Renditions::published()->where('entry_id', $row->id)->where('version_id', $row->current_version_id)->where('preset', $row->{$role.'_preset'})->first();
                    abort_if($rendition === null, 404);
                    app(Renditions::class)->assertExternal($workspace, $row, $rendition, $principal);
                    $disk = $rendition->disk;
                    $key = $rendition->object_key;
                    $mime = $rendition->mime_type;
                    $size = $rendition->size_bytes;
                }
                abort_unless(in_array($mime, Renditions::IMAGE_MIMES, true) || ($role === 'preview' && $mime === 'video/mp4'), 404);

                $record = (object) [
                    'disk' => $disk, 'object_key' => $key, 'mime_type' => $mime,
                    'size_bytes' => $size, 'name' => $row->name,
                ];

                return app(MediaResponse::class)->stream($request->duplicate(['download' => false]), $record, DeliveryResource::fromRecord($record, $workspace->public_id, $row->current_version_id, $role === 'preview' && str_starts_with($mime, 'video/') ? 'video' : $role, $row->{$role.'_preset'}, expiresAt: $share->expires_at === null ? null : strtotime($share->expires_at)));
            }
            abort_unless($operation === 'preview' && MediaResponse::allowsInline($row->mime_type), 404);
        }
        $version = DB::table('fms_asset_versions')->where('id', $row->current_version_id)->where('entry_id', $row->id)->first();
        abort_if($version === null, 404);
        $record = (object) [...(array) $version, 'id' => $row->id, 'current_version_id' => $version->id, 'source_kind' => $row->source_kind, 'name' => $row->name];
        $this->sources->original($workspace, $principal, $record);

        return app(MediaResponse::class)->stream($request->duplicate(['download' => $operation === 'download']), $record, DeliveryResource::fromRecord($record, $workspace->public_id, $version->id, str_starts_with($record->mime_type, 'video/') && $operation !== 'download' ? 'video' : 'original', download: $operation === 'download', expiresAt: $share->expires_at === null ? null : strtotime($share->expires_at)));
    }
}
