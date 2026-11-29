<?php

declare(strict_types=1);

namespace UseFlex\MediaStudio\Integrations\Filament;

use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Symfony\Component\HttpKernel\Exception\HttpExceptionInterface;
use UseFlex\MediaStudio\Access\WorkspaceAccess;
use UseFlex\MediaStudio\Library\Entries;
use UseFlex\MediaStudio\Navigation\AncestorReader;

/** Optional navigation hints only: every restored destination is authorized again. */
final class PickerLocationPreferences
{
    public function read(string $identity, array $options): ?array
    {
        $key = $this->key($identity, $options);
        try {
            $location = Cache::store(config('media-studio.cache.store'))->get($key);
        } catch (\Throwable $error) {
            report($error);

            return null;
        }
        try {
            return is_array($location) ? $this->validate($location, $options) : null;
        } catch (HttpExceptionInterface|ValidationException) {
            return null;
        }
    }

    public function write(string $identity, array $options, array $location, int $ttl): void
    {
        $location = $this->validate($location, $options);
        $key = $this->key($identity, $options);
        try {
            Cache::store(config('media-studio.cache.store'))->put($key, $location, $ttl);
        } catch (\Throwable $error) {
            report($error);
        }
    }

    private function key(string $identity, array $options): string
    {
        $principal = StudioPicker::principal();
        $tenant = app(WorkspaceAccess::class)->tenant($principal);
        $prefix = (string) config('media-studio.cache.prefix', 'fms');
        if (! preg_match('/\A[a-zA-Z0-9:_-]{1,100}\z/', $prefix)) {
            throw new \InvalidArgumentException('Invalid Studio cache prefix.');
        }
        $policy = array_intersect_key($options, array_fill_keys(['workspaceId', 'workspaceIds', 'pickerInitialFolder', 'pickerScopedFolder', 'pickerWorkspaceFolders'], true));

        return $prefix.':picker-location:v1:'.hash('sha256', json_encode([$principal->key(), $tenant?->key(), $identity, $policy], JSON_THROW_ON_ERROR));
    }

    private function validate(array $location, array $options): array
    {
        $allowed = $options['workspaceIds'] ?? [$options['workspaceId']];
        $location = Validator::make($location, [
            'workspaceId' => ['required', 'string', Rule::in($allowed)],
            'folderId' => ['present', 'nullable', 'ulid'],
        ])->validate();
        $workspace = app(WorkspaceAccess::class)->resolve(StudioPicker::principal(), $location['workspaceId']);
        $parent = app(Entries::class)->parentId($workspace->id, $location['folderId']);
        app(AncestorReader::class)->assertDestination($workspace->id, [], $parent);
        $scope = $options['pickerWorkspaceFolders'][$location['workspaceId']]['scope'] ?? $options['pickerScopedFolder'] ?? null;
        StudioFolderScope::assertParents($workspace->id, [$parent], $scope);

        return $location;
    }
}
