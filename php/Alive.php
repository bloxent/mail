<?php

declare(strict_types=1);

namespace Mailx;

use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Support\Facades\Cache;

/** Says that the queue is worked on: without it neither a new password nor any other letter goes out. */
final class Alive implements ShouldQueue
{
    use Dispatchable;
    use Queueable;

    public int $tries = 1;

    public function __construct(private readonly string $key) {}

    public function handle(): void
    {
        Cache::put($this->key, 1, 60);
    }
}
