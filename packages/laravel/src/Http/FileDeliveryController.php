<?php

declare(strict_types=1);

namespace UseFlex\MediaStudio\Http;

use Illuminate\Http\Request;
use Illuminate\Support\Facades\Storage;
use Symfony\Component\HttpFoundation\Response;
use UseFlex\MediaStudio\Access\SourcePolicy;
use UseFlex\MediaStudio\Access\WorkspaceAccess;
use UseFlex\MediaStudio\Delivery\Delivery;
use UseFlex\MediaStudio\Delivery\DeliveryResource;
use UseFlex\MediaStudio\Identity\Principal;
use UseFlex\MediaStudio\Library\AssetRights;
use UseFlex\MediaStudio\Library\Entries;
use UseFlex\MediaStudio\Renditions\Renditions;
use UseFlex\MediaStudio\Trash\TrashDirectory;

final class FileDeliveryController
{
    public function __construct(private WorkspaceAccess $access, private Entries $entries, private SourcePolicy $sources) {}

    public function content(Request $request, string $workspace, string $entry, ?string $version = null): Response
    {
        return app(FileContent::class)->send($request, $workspace, $entry, $version, $request->boolean('download'));
    }

    public function thumbnail(Request $request, string $workspace, string $entry): Response
    {
        return $this->display($request, $workspace, $entry, 'thumbnail');
    }

    public function trashThumbnail(Request $request, string $workspace, string $entry): Response
    {
        return $this->display($request, $workspace, $entry, 'thumbnail', trashed: true);
    }

    public function preview(Request $request, string $workspace, string $entry): Response
    {
        return $this->display($request, $workspace, $entry, 'preview');
    }

    public function rendition(Request $request, string $workspace, string $entry, string $version, string $preset): Response
    {
        $principal = Principal::fromUser($request->user());
        $w = $this->access->resolve($principal, $workspace);
        $row = $this->entries->resolve($w->id, $entry);
        abort_unless($row->trashed_at === null && $row->current_version_id === $version, 404);
        $this->sources->readable($w, $principal, $row);
        $rendition = Renditions::published()->where('entry_id', $row->id)->where('version_id', $version)
            ->where('preset', $preset)->first();
        abort_if($rendition === null || ! in_array($rendition->mime_type, Renditions::IMAGE_MIMES, true), 404);
        app(Renditions::class)->assertExternal($w, $row, $rendition, $principal);

        $record = (object) [
            'disk' => $rendition->disk, 'object_key' => $rendition->object_key, 'mime_type' => $rendition->mime_type,
            'size_bytes' => $rendition->size_bytes, 'name' => $row->name,
        ];

        return app(MediaResponse::class)->stream($request, $record, DeliveryResource::fromRecord($record, $workspace, $version, 'rendition', $preset, $request->boolean('download')));
    }

    private function display(Request $request, string $workspace, string $entry, string $role, bool $trashed = false): Response
    {
        $principal = Principal::fromUser($request->user());
        $w = $this->access->resolve($principal, $workspace);
        $row = $trashed
            ? app(TrashDirectory::class)->thumbnailEntry((int) $w->id, $entry)
            : $this->entries->resolve($w->id, $entry, includeAssetExpiry: true);
        abort_unless(($trashed || $row->trashed_at === null) && $row->{$role.'_state'} === 'ready' && $row->{$role.'_version_id'} === $row->current_version_id, 404);
        abort_if($request->filled('v') && $request->query('v') !== $row->current_version_id, 404);
        $this->sources->readable($w, $principal, $row);
        $mime = $role === 'thumbnail' ? $this->sources->thumbnailMime($w, $principal, $row) : $this->sources->previewMime($w, $principal, $row);
        $disk = $row->{$role.'_disk'};
        $key = $row->{$role.'_key'};
        if (in_array($row->source_kind, ['managed', 'disk'], true) && $row->{$role.'_preset'} !== null) {
            $rendition = Renditions::published()->where('entry_id', $row->id)->where('version_id', $row->current_version_id)
                ->where('preset', $row->{$role.'_preset'})->first();
            abort_if($rendition === null, 404);
            app(Renditions::class)->assertExternal($w, $row, $rendition, $principal);
            $disk = $rendition->disk;
            $key = $rendition->object_key;
            $mime = $rendition->mime_type;
            if ($role === 'preview' && $row->media_type === 'video' && $mime === 'video/mp4') {
                abort_unless($rendition->owned && $rendition->mime_type === 'video/mp4', 404);

                $record = (object) [
                    'disk' => $rendition->disk, 'object_key' => $rendition->object_key, 'mime_type' => $rendition->mime_type,
                    'size_bytes' => $rendition->size_bytes, 'name' => $row->name,
                ];

                return app(MediaResponse::class)->stream($request, $record, DeliveryResource::fromRecord($record, $workspace, $row->current_version_id, 'video', $row->{$role.'_preset'}));
            }
        }
        abort_unless(in_array($mime, Renditions::IMAGE_MIMES, true), 404);
        $resource = new DeliveryResource($disk, $key, $mime, $row->name, $workspace, $row->current_version_id, $role, $row->{$role.'_preset'});
        $expiry = $row->source_kind === 'managed'
            ? AssetRights::authorizeExpiry($row->asset_expiry)
            : AssetRights::authorizeVersion($row->current_version_id, $workspace);
        $head = $request->isMethod('HEAD');
        if (! $head && ! $trashed && $expiry === null && ($redirect = app(Delivery::class)->redirect($resource)) !== null) {
            return $redirect;
        }
        $storage = Storage::disk($disk);
        $headers = ['Content-Type' => $mime, 'Cache-Control' => 'private, no-store', 'X-Content-Type-Options' => 'nosniff'];
        if ($head) {
            abort_unless($storage->fileExists($key), 404);

            return response('', 200, $headers);
        }
        $stream = $storage->readStream($key);
        abort_unless(is_resource($stream), 404);

        return response()->stream(function () use ($stream): void {
            try {
                fpassthru($stream);
            } finally {
                fclose($stream);
            }
        }, 200, $headers);
    }
}
