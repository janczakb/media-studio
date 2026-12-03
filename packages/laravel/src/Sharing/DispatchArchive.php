<?php

declare(strict_types=1);

namespace UseFlex\MediaStudio\Sharing;

use Illuminate\Contracts\Bus\Dispatcher;
use Throwable;

final readonly class DispatchArchive
{
    public function __construct(private Dispatcher $dispatcher) {}

    public function submit(string $id): bool
    {
        $job = (new PrepareArchive($id))->onConnection(config('media-studio.downloads.connection'))
            ->onQueue(config('media-studio.downloads.queue'));
        try {
            $this->dispatcher->dispatch($job);

            return true;
        } catch (Throwable $error) {
            // Queue admission and delivery acknowledgements are independent of the saved job.
            // If a synchronous worker started, its terminal state is already recorded.
            report($error);

            return false;
        }
    }
}
