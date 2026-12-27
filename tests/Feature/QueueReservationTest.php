<?php

use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Support\Facades\File;

test('a job is never handed to a second worker while the first may still be running it', function () {
    $timeouts = collect(File::files(app_path('Jobs')))
        ->map(fn (SplFileInfo $file): string => 'App\\Jobs\\'.$file->getBasename('.php'))
        ->filter(fn (string $class): bool => is_subclass_of($class, ShouldQueue::class))
        ->mapWithKeys(fn (string $class): array => [$class => (new ReflectionClass($class))->getDefaultProperties()['timeout'] ?? 0])
        ->merge(collect(config('nativephp.queue_workers'))->pluck('timeout', 'queues.0'));

    expect($timeouts)->not->toBeEmpty()
        ->and(config('queue.connections.database.retry_after'))->toBeGreaterThanOrEqual($timeouts->max() + 30);
});
