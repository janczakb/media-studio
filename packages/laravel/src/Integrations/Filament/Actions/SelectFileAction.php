<?php

declare(strict_types=1);

namespace UseFlex\MediaStudio\Integrations\Filament\Actions;

use Closure;
use Filament\Actions\Action;
use Filament\Schemas\Schema;
use Filament\Support\Enums\Width;
use Filament\Support\Icons\Heroicon;
use UseFlex\MediaStudio\Access\WorkspaceAccess;
use UseFlex\MediaStudio\Integrations\Filament\StudioPicker;

final class SelectFileAction extends Action
{
    use InteractsWithStudio;

    private ?Closure $selection = null;

    private ?Closure $pickerConfiguration = null;

    private string $moduleUrl;

    private ?string $stylesheetUrl = null;

    public function configureStudioPickerUsing(?Closure $callback): static
    {
        $this->pickerConfiguration = $callback;

        return $this;
    }

    private function makePicker(): StudioPicker
    {
        $picker = StudioPicker::make('reference')->hiddenLabel()->studio($this->workspaceId(), $this->moduleUrl, $this->stylesheetUrl)->required();
        if ($this->pickerConfiguration !== null) {
            $this->evaluate($this->pickerConfiguration, ['picker' => $picker]);
        }

        return $picker;
    }

    public static function getDefaultName(): string
    {
        return 'studioSelectFile';
    }

    public function assets(string $moduleUrl, ?string $stylesheetUrl = null): static
    {
        $this->moduleUrl = $moduleUrl;
        $this->stylesheetUrl = $stylesheetUrl;

        return $this->schema(fn (): array => [$this->makePicker()]);
    }

    /** @param Closure(array{assetId:string,versionId:string,name:string,mimeType:string,url:string,rendition?:string}):void $callback */
    public function onSelect(Closure $callback): static
    {
        $this->selection = $callback;

        return $this;
    }

    protected function setUp(): void
    {
        parent::setUp();

        $this->label(__('media-studio::actions.select_file'))
            ->icon(Heroicon::OutlinedPhoto)
            ->modalWidth(Width::SevenExtraLarge)
            ->modalSubmitActionLabel(__('media-studio::actions.select_file'))
            ->mountUsing(function (?Schema $schema): void {
                app(WorkspaceAccess::class)->resolve($this->studioPrincipal(), $this->workspaceId());
                $schema?->fill();
            })
            ->action(function (array $data): void {
                $this->studioPrincipal();
                $file = $this->makePicker()->resolveSelectedReference($data);
                if ($this->selection === null) {
                    $this->getLivewire()->dispatch('media-studio-file-selected', reference: $file);
                } else {
                    $this->evaluate($this->selection, ['reference' => $file]);
                }
            });
    }
}
