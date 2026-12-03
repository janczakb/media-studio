<?php

declare(strict_types=1);

namespace UseFlex\MediaStudio\Administration;

use Illuminate\Support\Facades\DB;
use Throwable;

final class AiMetrics
{
    public function begin(object $workspace, string $operation, string $provider, ?string $model = null): ?array
    {
        $limits = config('media-studio.administration.ai_limits', []);
        $limit = $limits[$workspace->public_id][$operation] ?? $limits['default'][$operation] ?? null;
        if ($limit === null && config('media-studio.administration.enabled') !== true) {
            return null;
        }
        if ($limit !== null && (! is_int($limit) || $limit < 0)) {
            throw new \LogicException('AI request limits must be non-negative integers.');
        }
        $key = ['workspace_id' => $workspace->id, 'day' => now()->utc()->toDateString(),
            'operation' => $operation, 'provider' => $provider, 'model' => $model ?? ''];
        $record = static function () use ($key): void {
            DB::table('fms_admin_ai_daily')->insertOrIgnore($key);
            DB::table('fms_admin_ai_daily')->where($key)->increment('started');
        };
        if ($limit === null) {
            try {
                $record();
            } catch (Throwable $failure) {
                report($failure);

                return null;
            }
        } else {
            DB::transaction(static function () use ($workspace, $limit, $key, $record): void {
                abort_unless(DB::table('fms_workspaces')->where('id', $workspace->id)->lockForUpdate()->first(['id']), 404);
                $started = (int) DB::table('fms_admin_ai_daily')
                    ->where(array_intersect_key($key, array_flip(['workspace_id', 'day', 'operation'])))->sum('started');
                abort_if($started >= $limit, 429, 'The daily workspace AI limit has been reached.');
                $record();
            }, 3);
        }

        return [$key, hrtime(true)];
    }

    public function finish(?array $measurement, bool $completed, array $usage = []): void
    {
        if ($measurement === null) {
            return;
        }
        [$key, $start] = $measurement;
        $amounts = [$completed ? 'completed' : 'failed' => 1, 'elapsed_ms' => (int) ((hrtime(true) - $start) / 1_000_000)];
        $input = $usage['input_tokens'] ?? $usage['prompt_tokens'] ?? null;
        $output = $usage['output_tokens'] ?? $usage['completion_tokens'] ?? null;
        if (is_int($input) && $input >= 0 && is_int($output) && $output >= 0) {
            $amounts += ['input_tokens' => $input, 'output_tokens' => $output, 'measured' => 1];
        }
        try {
            DB::table('fms_admin_ai_daily')->where($key)->incrementEach($amounts);
        } catch (Throwable $failure) {
            report($failure);
        }
    }

    public function measure(object $workspace, string $operation, string $provider, ?string $model, callable $call): mixed
    {
        $measurement = $this->begin($workspace, $operation, $provider, $model);
        $completed = false;
        try {
            $result = $call();
            $completed = true;

            return $result;
        } finally {
            $this->finish($measurement, $completed);
        }
    }
}
