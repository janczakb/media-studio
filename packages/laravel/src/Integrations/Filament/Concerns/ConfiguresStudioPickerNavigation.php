<?php

declare(strict_types=1);

namespace UseFlex\MediaStudio\Integrations\Filament\Concerns;

use Closure;
use UseFlex\MediaStudio\Integrations\Filament\StudioPicker;
use UseFlex\MediaStudio\Integrations\Filament\StudioWorkspaceScope;

trait ConfiguresStudioPickerNavigation
{
    private string|Closure $studioPickerLayout = 'compact';

    private array|Closure $studioPickerFolders = [];

    private ?array $studioRememberLocation = null;

    public function rememberLocation(bool $workspace = true, bool $folder = true, ?string $key = null, ?int $ttl = null): static
    {
        $this->studioRememberLocation = compact('workspace', 'folder', 'key', 'ttl');

        return $this;
    }

    /** Navigation inside Choose media; independent of the field's list/grid layout. */
    public function pickerLayout(string|Closure $layout): static
    {
        if (is_string($layout)) {
            StudioPicker::validatePickerLayout($layout);
        }
        $this->studioPickerLayout = $layout;

        return $this;
    }

    /** Workspace IDs mapped to optional initial/scope folder ULIDs. */
    public function studioWorkspaceFolders(array|Closure $folders): static
    {
        if (is_array($folders)) {
            StudioPicker::normalizeWorkspaceFolders($folders);
        }
        $this->studioPickerFolders = $folders;

        return $this;
    }

    private function pickerWorkspaceFolders(): array
    {
        return StudioPicker::normalizeWorkspaceFolders($this->evaluate($this->studioPickerFolders));
    }

    private function configuredStudioPickerFolders(string|array $workspace, ?string $initial, ?string $scope): array
    {
        $allowed = StudioWorkspaceScope::normalize($workspace);
        $folders = $this->pickerWorkspaceFolders();
        if (array_diff(array_keys($folders), $allowed) !== []) {
            throw new \InvalidArgumentException('Folder scopes must belong to a configured Studio workspace.');
        }
        if (count($allowed) > 1 && ($initial !== null || $scope !== null)) {
            throw new \InvalidArgumentException('Use studioWorkspaceFolders() for multiple workspaces.');
        }
        if (count($allowed) === 1) {
            $folders[$allowed[0]] = [...['initial' => $initial, 'scope' => $scope], ...($folders[$allowed[0]] ?? [])];
        }

        return $folders;
    }

    private function applyStudioPickerNavigation(StudioPicker $picker): StudioPicker
    {
        if ($this->studioRememberLocation !== null) {
            $options = $this->studioRememberLocation;
            $options['key'] ??= static::class.':'.$this->getStatePath();
            $picker->rememberLocation(...$options);
        }

        return $picker->pickerLayout($this->evaluate($this->studioPickerLayout))
            ->workspaceFolders($this->pickerWorkspaceFolders());
    }
}
