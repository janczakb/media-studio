<?php

declare(strict_types=1);

namespace UseFlex\MediaStudio\Processing;

use Illuminate\Console\Command;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use DateTimeInterface;
use Symfony\Component\HttpKernel\Exception\HttpException;
use UseFlex\MediaStudio\Access\WorkspaceAccess;
use UseFlex\MediaStudio\Identity\Principal;
use UseFlex\MediaStudio\Identity\TenantIdentity;
use UseFlex\MediaStudio\Renditions\Renditions;

final class ReconcileRenditions extends Command
{
    protected $signature = 'media-studio:renditions:reconcile {--limit=100 : Maximum candidate rows per recovery step} {--batches= : Also cap distinct conversion batches} {--workspace= : Restrict work to one workspace public ID} {--images : Execute pending image batches without a queue worker} {--documents : Execute document thumbnail batches without a queue worker} {--videos : Execute video batches without a queue worker} {--run : Execute all renditions configured for command mode} {--max-seconds=60 : Stop admitting work after this execution budget}';

    protected $description = 'Run or redispatch eligible renditions in bounded batches.';

    public function handle(ThumbnailProcessor $processor): int
    {
        $limit = filter_var($this->option('limit'), FILTER_VALIDATE_INT);
        if ($limit === false || $limit < 1 || $limit > 1000) {
            $this->error('Limit must be between 1 and 1000.');

            return self::INVALID;
        }
        $batchOption = $this->option('batches');
        $batchLimit = $batchOption === null ? $limit : filter_var($batchOption, FILTER_VALIDATE_INT);
        if ($batchLimit === false || $batchLimit < 1 || $batchLimit > $limit) {
            $this->error('Batch limit must be between 1 and the candidate row limit.');

            return self::INVALID;
        }
        $workspaceId = $this->option('workspace');
        if ($workspaceId !== null && ! Str::isUlid($workspaceId)) {
            $this->error('Provide a workspace public ULID.');

            return self::INVALID;
        }
        if ($workspaceId !== null) {
            $workspaceId = strtoupper($workspaceId);
            if (! DB::table('fms_workspaces')->where('public_id', $workspaceId)->exists()) {
                $this->error('Workspace unavailable.');

                return self::FAILURE;
            }
        }
        $budget = filter_var($this->option('max-seconds'), FILTER_VALIDATE_INT);
        if ($budget === false || $budget < 1 || $budget > 3600) {
            return self::INVALID;
        }
        $selected = array_filter([
            'image' => $this->option('images'),
            'document' => $this->option('documents'),
            'video' => $this->option('videos'),
            'command' => $this->option('run'),
        ]);
        if (count($selected) > 1) {
            $this->error('Choose one of --images, --documents, --videos or --run.');

            return self::INVALID;
        }
        $selection = array_key_first($selected);
        $execute = $selection !== null;
        $routes = array_values(array_filter(RenditionExecution::available(), static fn (RenditionExecution $route) => match ($selection) {
            'command' => $route->mode === 'command',
            null => $route->canDispatch(),
            default => $route->family === $selection,
        }));
        if ($routes === []) {
            $this->info('No rendition execution routes match this command.');

            return self::SUCCESS;
        }
        $deadline = hrtime(true) + $budget * 1_000_000_000;
        $now = now();
        $cooldown = $now->copy()->subSeconds(max(30, (int) config('media-studio.processing.native.dispatch_retry_seconds', 600)));
        $candidates = RenditionExecution::restrict($this->candidates(), $routes, 'r.')
            ->whereNotNull('r.principal_type')->whereNotNull('r.principal_id')
            ->when($workspaceId !== null, fn (Builder $query) => $query->where('w.public_id', $workspaceId));
        $expired = $this->settleExhausted($candidates, $now, $cooldown, $limit, $deadline, $execute);
        $eligible = RenditionWork::eligible($candidates, $now, 'r.')
            ->when(! $execute, fn ($q) => $q->where('r.dispatch_attempts', '<', RenditionWork::DISPATCH_LIMIT))
            ->when(! $execute, fn ($q) => $q->where(fn ($q) => $q->whereNull('r.last_dispatched_at')->orWhere('r.last_dispatched_at', '<=', $cooldown)));
        $visited = [];
        $dispatched = 0;
        $failed = 0;
        foreach ($this->scan($eligible, $limit, $batchLimit, $execute) as $row) {
            if (count($visited) >= $batchLimit || hrtime(true) >= $deadline) {
                break;
            }
            $principal = new Principal($row->principal_type, $row->principal_id);
            $identity = $row->version_id.':'.$principal->key();
            $tenant = TenantIdentity::fromWorkspace($row);
            try {
                $route = $execute ? RenditionExecution::forRecipe(json_decode(
                    $row->replacement_recipe ?? $row->recipe ?? '{}', true, 16, JSON_THROW_ON_ERROR,
                )) : null;
                if ($route !== null) {
                    $identity .= ':'.$route->key();
                }
                if (isset($visited[$identity])) {
                    continue;
                }
                $visited[$identity] = true;
                if ($route !== null) {
                    $processor->execute($row->workspace, $row->version_id, $principal, $tenant, execution: $route);
                    $dispatched++;

                    continue;
                }
                app(WorkspaceAccess::class)->resolveForWorker($principal, $row->workspace, $tenant, write: true, operation: 'files.process');
                $dispatched += $processor->dispatch($row->workspace, $row->version_id, $principal, $tenant) ? 1 : 0;
            } catch (HttpException $error) {
                if (! in_array($error->getStatusCode(), [403, 404], true)) {
                    if ($error->getStatusCode() !== 423) {
                        report($error);
                        $failed++;
                    }

                    continue;
                }
                $this->blockRevoked($row, $principal);
            } catch (\Throwable $error) {
                report($error);
                $failed++;
            }
        }
        if ($expired > 0) {
            $this->info('Finalized '.$expired.' unfinished renditions that exhausted their retry budget.');
        }
        $this->info(($execute ? 'Executed ' : 'Dispatched ').$dispatched.' conversion batches; '.$failed.' failed.');

        return $failed > 0 ? self::FAILURE : self::SUCCESS;
    }

    /** @return iterable<object> */
    private function scan(Builder $eligible, int $limit, int $batchLimit, bool $execute): iterable
    {
        $columns = ['r.id', 'r.version_id', 'r.principal_type', 'r.principal_id', 'w.public_id as workspace',
            'w.tenant_type', 'w.tenant_id', 'w.tenant_key'];
        if ($execute) {
            $columns[] = 'r.recipe';
            $columns[] = 'r.replacement_recipe';
        }
        $remaining = $limit;
        $pageSize = min(128, $limit, max(16, $batchLimit));
        foreach (['failed', 'processing', 'queued'] as $state) {
            $rows = (clone $eligible)->where('r.state', $state)->select($columns)
                ->limit($remaining)->lazyById($pageSize, 'r.id', 'id');
            foreach ($rows as $row) {
                yield $row;
                if (--$remaining === 0) {
                    return;
                }
            }
        }
    }

    private function candidates(): Builder
    {
        return DB::table('fms_renditions as r')->join('fms_entries as e', 'e.id', '=', 'r.entry_id')
            ->join('fms_workspaces as w', 'w.id', '=', 'e.workspace_id')
            ->whereColumn('r.version_id', 'e.current_version_id')->whereNull('e.trashed_at')->whereNull('e.purging_at')
            ->whereIn('e.source_kind', ['managed', 'disk'])->where('r.owned', true)
            ->whereNull('w.tree_operation_id')->whereNull('w.encryption_operation')->whereNull('w.retirement_id');
    }

    private function settleExhausted(Builder $candidates, DateTimeInterface $now, DateTimeInterface $cooldown, int $limit, int $deadline, bool $execute): int
    {
        $scope = static function (Builder $query, string $prefix = '') use ($now, $cooldown, $execute): void {
            $query->where(function (Builder $states) use ($prefix, $now, $cooldown, $execute): void {
                $states->where(fn (Builder $processing) => $processing->where($prefix.'state', 'processing')
                    ->where($prefix.'attempts', '>=', RenditionWork::attemptLimit())->where($prefix.'lease_expires_at', '<=', $now));
                if (! $execute) {
                    $states->orWhere(fn (Builder $queued) => $queued->where($prefix.'state', 'queued')
                        ->where($prefix.'dispatch_attempts', '>=', RenditionWork::DISPATCH_LIMIT)
                        ->where($prefix.'last_dispatched_at', '<=', $cooldown));
                }
            });
        };
        $expired = clone $candidates;
        $scope($expired, 'r.');
        $batches = $expired->orderBy('r.state')->orderBy('r.lease_expires_at')->orderBy('r.id')->limit($limit)
            ->get(['r.id', 'e.workspace_id'])->groupBy('workspace_id');
        $settled = 0;
        foreach ($batches as $workspaceId => $batch) {
            if (hrtime(true) >= $deadline) {
                break;
            }
            $settled += DB::transaction(function () use ($workspaceId, $batch, $scope): int {
                $workspace = DB::table('fms_workspaces')->where('id', $workspaceId)->whereNull('tree_operation_id')
                    ->whereNull('encryption_operation')->whereNull('retirement_id')->lockForUpdate()->first(['id']);
                if ($workspace === null) {
                    return 0;
                }
                $work = DB::table('fms_renditions')->whereIntegerInRaw('id', $batch->pluck('id'))->where('owned', true)
                    ->whereExists(fn (Builder $entry) => $entry->selectRaw('1')->from('fms_entries')
                        ->whereColumn('id', 'fms_renditions.entry_id')->whereColumn('current_version_id', 'fms_renditions.version_id')
                        ->where('workspace_id', $workspaceId)->whereNull('trashed_at')->whereNull('purging_at'));
                $scope($work);
                $rows = (clone $work)->orderBy('id')->lockForUpdate()->get(['id', 'state', 'entry_id', 'version_id', 'preset', 'object_key']);
                foreach ($rows as $row) {
                    (clone $work)->where('id', $row->id)->update([
                        'state' => 'failed', 'failure_code' => $row->state === 'processing' ? 'processing_attempts_exhausted' : 'dispatch_attempts_exhausted',
                        'lease_token' => null, 'lease_expires_at' => null, 'updated_at' => now(),
                    ]);
                    if ($row->object_key === null) {
                        app(Renditions::class)->project($row->entry_id, $row->version_id, $row->preset, 'failed');
                    }
                }

                return $rows->count();
            }, 3);
        }

        return $settled;
    }

    private function blockRevoked(object $candidate, Principal $principal): void
    {
        DB::transaction(function () use ($candidate, $principal): void {
            $workspace = DB::table('fms_workspaces')->where('public_id', $candidate->workspace)->lockForUpdate()->first(['id']);
            if ($workspace === null) {
                return;
            }
            $eligible = RenditionWork::eligible(RenditionWork::forPrincipal(
                DB::table('fms_renditions')->where('version_id', $candidate->version_id)->where('owned', true),
                $principal,
                includeLegacy: false,
            ), now());
            $rows = (clone $eligible)->orderBy('id')->lockForUpdate()->get(['id', 'entry_id', 'preset', 'object_key']);
            foreach ($rows as $row) {
                (clone $eligible)->where('id', $row->id)->update([
                    'state' => 'blocked', 'failure_code' => 'permission_revoked', 'lease_token' => null,
                    'lease_expires_at' => null, 'updated_at' => now(),
                ]);
                if ($row->object_key === null) {
                    app(Renditions::class)->project($row->entry_id, $candidate->version_id, $row->preset, 'blocked');
                }
            }
        }, 3);
    }
}
