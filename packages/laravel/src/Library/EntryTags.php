<?php

declare(strict_types=1);

namespace UseFlex\MediaStudio\Library;

use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Validator;
use Illuminate\Support\Str;
use UseFlex\MediaStudio\Access\SourcePolicy;
use UseFlex\MediaStudio\Access\WorkspaceAccess;
use UseFlex\MediaStudio\Identity\Principal;

final class EntryTags
{
    public function __construct(private WorkspaceAccess $access, private Entries $entries) {}

    /** @param list<array{id?:string,name?:string,locale?:string}> $tags */
    public function replace(Principal $principal, string $workspaceId, string $entryId, int $revision, array $tags): array
    {
        return DB::transaction(function () use ($principal, $workspaceId, $entryId, $revision, $tags): array {
            $workspace = $this->access->resolve($principal, $workspaceId, write: true, lock: true);
            $entry = $this->entries->resolve($workspace->id, $entryId);
            app(SourcePolicy::class)->managed($entry);
            abort_if($entry->trashed_at !== null || $entry->revision !== $revision, 409, 'Refresh this item before editing tags.');
            $this->writeProjection($workspace, (int) $entry->id, $tags);
            $updatedAt = now()->toDateTimeString();
            DB::table('fms_entries')->where('id', $entry->id)->update(['revision' => $revision + 1, 'updated_at' => $updatedAt]);

            return ['revision' => $revision + 1, 'updatedAt' => $updatedAt, 'tags' => $this->forEntry((int) $entry->id)];
        }, 3);
    }

    /** Trusted source/import projection. It never edits the original media model. */
    public function project(object $workspace, int $entryId, array $tags): void
    {
        DB::transaction(function () use ($workspace, $entryId, $tags): void {
            abort_unless(DB::table('fms_entries')->where('workspace_id', $workspace->id)->where('id', $entryId)->exists(), 404);
            $this->writeProjection($workspace, $entryId, $tags);
        }, 3);
    }

    private function writeProjection(object $workspace, int $entryId, array $tags): void
    {
        $data = Validator::make(['tags' => $tags], [
            'tags' => ['present', 'array', 'max:32'],
            'tags.*' => ['required', 'array:id,name,locale'],
            'tags.*.id' => ['sometimes', 'required', 'ulid'],
            'tags.*.name' => ['required_without:tags.*.id', 'string', 'max:120'],
            'tags.*.locale' => ['sometimes', 'required', 'string', 'in:'.implode(',', self::locales())],
        ])->validate();
        $publicIds = [];
        $names = [];
        $defaultLocale = self::locales()[0];
        foreach ($data['tags'] as $tag) {
            if (isset($tag['id'])) {
                $publicIds[$tag['id']] = $tag['id'];

                continue;
            }

            $name = trim($tag['name']);
            abort_if($name === '' || preg_match('/[\x00-\x1F\x7F]/', $name), 422, 'Enter a valid tag name.');
            $locale = $tag['locale'] ?? $defaultLocale;
            $normalized = mb_strtolower($name, 'UTF-8');
            $names[$locale][$normalized] ??= $name;
        }

        $catalog = DB::table('fms_tags')->where('workspace_id', $workspace->id);
        $ids = $publicIds === [] ? [] : (clone $catalog)->whereIn('public_id', $publicIds)->pluck('id')->all();
        abort_unless(count($ids) === count($publicIds), 422, 'A selected tag is unavailable.');
        if ($names !== []) {
            array_push($ids, ...$this->resolveNames((int) $workspace->id, $catalog, $names));
        }

        $ids = array_values(array_unique($ids));
        $links = DB::table('fms_entry_tags')->where('entry_id', $entryId);
        $links->whereNotIn('tag_id', $ids)->delete();
        if ($ids !== []) {
            DB::table('fms_entry_tags')->insertOrIgnore(array_map(static fn (int $id): array => ['entry_id' => $entryId, 'tag_id' => $id], $ids));
        }
    }

    /** @param array<string, array<string, string>> $names @return list<int> */
    private function resolveNames(int $workspaceId, Builder $catalog, array $names): array
    {
        $find = static function (array $wanted, bool $current = false) use ($catalog) {
            $query = (clone $catalog)->where(function (Builder $query) use ($wanted): void {
                foreach ($wanted as $locale => $entries) {
                    $query->orWhere(fn (Builder $group) => $group->where('locale', $locale)->whereIn('normalized_name', array_map('strval', array_keys($entries))));
                }
            });
            if ($current) {
                // In MySQL an earlier snapshot may predate a concurrent winning insert.
                $query->lockForUpdate();
            }

            return $query->get(['id', 'locale', 'normalized_name'])->groupBy('locale');
        };

        ksort($names, SORT_STRING);
        $existing = $find($names);
        $ids = [];
        $missing = [];
        $inserts = [];
        foreach ($names as $locale => $entries) {
            ksort($entries, SORT_STRING);
            $known = $existing->get($locale)?->pluck('id', 'normalized_name')->all() ?? [];
            foreach ($entries as $normalized => $name) {
                if (isset($known[$normalized])) {
                    $ids[] = (int) $known[$normalized];

                    continue;
                }

                $missing[$locale][$normalized] = $name;
                $inserts[] = ['workspace_id' => $workspaceId, 'public_id' => (string) Str::ulid(),
                    'locale' => $locale, 'name' => $name, 'normalized_name' => (string) $normalized];
            }
        }
        if ($inserts === []) {
            return $ids;
        }

        DB::table('fms_tags')->insertOrIgnore($inserts);
        foreach ($find($missing, current: true) as $locale => $rows) {
            foreach ($rows as $row) {
                if (isset($missing[$locale][$row->normalized_name])) {
                    $ids[] = (int) $row->id;
                    unset($missing[$locale][$row->normalized_name]);
                }
            }
        }
        // Some installations use a collation that equates different spellings.
        foreach ($missing as $locale => $entries) {
            foreach (array_keys($entries) as $normalized) {
                $id = (clone $catalog)->where('locale', $locale)->where('normalized_name', (string) $normalized)->lockForUpdate()->value('id');
                abort_if($id === null, 422, 'A selected tag is unavailable.');
                $ids[] = (int) $id;
            }
        }

        return $ids;
    }

    public function forEntry(int $entryId): array
    {
        return DB::table('fms_entry_tags as et')->join('fms_tags as t', 't.id', '=', 'et.tag_id')->where('et.entry_id', $entryId)
            ->orderBy('t.normalized_name')->orderBy('t.id')->limit(32)->get(['t.public_id as id', 't.name as label', 't.locale'])->map(fn ($row): array => (array) $row)->all();
    }

    public static function locales(): array
    {
        $locales = array_values(array_unique(array_filter((array) config('media-studio.browse.tag_locales', ['en', 'pl']), static fn ($locale): bool => is_string($locale) && preg_match('/\A[a-zA-Z]{2,3}(?:[-_][a-zA-Z0-9]{2,8})?\z/', $locale))));
        if ($locales === [] || count($locales) > 32) {
            throw new \LogicException('Configure between one and 32 tag locales.');
        }

        return $locales;
    }
}
