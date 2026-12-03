<?php

declare(strict_types=1);

namespace UseFlex\MediaStudio\Library;

use Illuminate\Contracts\Encryption\DecryptException;
use Illuminate\Database\Query\Builder;
use Illuminate\Http\Request;
use Illuminate\Pagination\Cursor;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use UseFlex\MediaStudio\Access\SourcePolicy;
use UseFlex\MediaStudio\Identity\Principal;

final class TagDirectory
{
    public function page(Request $request, object $workspace, Principal $principal): array
    {
        $data = $request->validate(['search' => ['nullable', 'string', 'max:100'], 'cursor' => ['nullable', 'string', 'max:4096'], 'limit' => ['nullable', 'integer', 'min:1', 'max:60']]);
        $search = mb_strtolower(trim($data['search'] ?? ''), 'UTF-8');
        $scope = hash('sha256', json_encode([$workspace->public_id, $principal->key(), $search], JSON_THROW_ON_ERROR));
        $cursor = null;
        $managed = $this->managedQuery($workspace);
        if (isset($data['cursor'])) {
            try {
                $payload = json_decode(Crypt::decryptString($data['cursor']), true, 8, JSON_THROW_ON_ERROR);
            } catch (DecryptException|\JsonException) {
                abort(422, 'Invalid tag cursor.');
            }
            abort_unless(is_array($payload) && ($payload['scope'] ?? null) === $scope && ($payload['expires'] ?? 0) > time(), 422, 'Tag cursor does not match this view.');
            if (($payload['managed'] ?? false) === true) {
                abort_if($managed === null, 422, 'Tag sources changed. Restart pagination.');
            } else {
                $managed = null;
            }
            $cursor = Cursor::fromEncoded($payload['cursor'] ?? null);
            abort_if($cursor === null, 422, 'Invalid tag cursor.');
        }
        $query = $managed ?? DB::table('fms_tags as t')->join('fms_entry_tags as et', 'et.tag_id', '=', 't.id')
            ->join('fms_entries as e', 'e.id', '=', 'et.entry_id')
            ->where('t.workspace_id', $workspace->id)->where('e.workspace_id', $workspace->id)->whereNull('e.trashed_at');
        $query->when($search !== '', fn ($q) => $q->whereRaw("t.normalized_name LIKE ? ESCAPE '!'", [str_replace(['!', '%', '_'], ['!!', '!%', '!_'], $search).'%']))
            ->orderBy('tag_name_key')->orderBy('tag_key');
        $columns = ['t.id as tag_key', 't.public_id', 't.name', 't.locale', 't.normalized_name as tag_name_key'];
        if ($managed === null) {
            $query->orderBy('entry_key');
            $columns = [...$columns, 'e.id as entry_key', 'e.source_kind'];
        }
        $page = $query->cursorPaginate($data['limit'] ?? 60, $columns, 'cursor', $cursor);
        $visible = $page->items();
        if ($managed === null) {
            // External source access must be checked on the current assignment page.
            $rows = array_map(static fn ($row) => (object) [...(array) $row, 'id' => $row->entry_key], $visible);
            $visible = app(SourcePolicy::class)->visible($workspace, $principal, $rows);
        }
        $items = [];
        foreach ($visible as $row) {
            $items[$row->public_id] = ['id' => $row->public_id, 'label' => $row->name, 'locale' => $row->locale];
        }
        $encode = fn (?Cursor $position): ?string => $position === null ? null : Crypt::encryptString(json_encode(['scope' => $scope, 'managed' => $managed !== null, 'cursor' => $position->encode(), 'expires' => time() + 3600], JSON_THROW_ON_ERROR));

        return ['items' => array_values($items), 'nextCursor' => $encode($page->nextCursor()), 'previousCursor' => $encode($page->previousCursor()), 'hasMore' => $page->hasMorePages()];
    }
    /**
     * With only managed entries visible, a tag needs one matching assignment.
     * Keep assignment pagination when a host-defined source can authorize rows.
     */
    public function managedQuery(object $workspace): ?Builder
    {
        if (config('media-studio.application_files.enabled') !== true
            && ((array) config('media-studio.sources.mounts') !== [] || (array) config('media-studio.integrations.spatie.mounts') !== [])) {
            return null;
        }

        $entry = DB::table('fms_entries as e')->selectRaw('1')->whereColumn('e.id', 'et.entry_id')
            ->where('e.workspace_id', $workspace->id)->whereNull('e.trashed_at')->where('e.source_kind', 'managed');
        if (($workspace->tree_operation_id ?? null) !== null) {
            $entry->whereNotExists(
                DB::table('fms_tree_operation_nodes as n')->join('fms_tree_operations as o', 'o.id', '=', 'n.operation_id')
                    ->selectRaw('1')->whereColumn('n.entry_id', 'e.id')->where('o.id', $workspace->tree_operation_id)
                    ->where('o.workspace_id', $workspace->id)->where('o.operation', 'trash')->where('o.state', 'preparing')
            );
        }

        $assignment = DB::table('fms_entry_tags as et')->selectRaw('1')
            ->whereColumn('et.tag_id', 't.id')->whereExists($entry);

        return DB::table('fms_tags as t')->where('t.workspace_id', $workspace->id)->whereExists($assignment);
    }
}
