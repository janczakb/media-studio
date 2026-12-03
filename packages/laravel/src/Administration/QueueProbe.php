<?php

declare(strict_types=1);

namespace UseFlex\MediaStudio\Administration;

use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Support\Facades\Cache;

final class QueueProbe implements ShouldQueue
{
    use Queueable;

    public int $tries = 1;

    public function __construct(private string $probeKey, private int $dispatchedAt) {}

    public function handle(): void
    {
        $store = Cache::store(config('media-studio.cache.store'));
        $now = now();
        if ($now->timestamp - $this->dispatchedAt <= 900) {
            $store->put($this->probeKey.':worker', [
                'checkedAt' => $now->toIso8601String(), 'delaySeconds' => max(0, $now->timestamp - $this->dispatchedAt),
            ], 1800);
        }
    }
}
