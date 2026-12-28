<?php

declare(strict_types=1);

namespace App\Ai\Jobs;

use App\Ai\Telemetry\LangfuseTelemetrySink;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Support\Facades\Log;
use Throwable;

final class ExportFeedbackScore implements ShouldQueue
{
    use Dispatchable, Queueable;

    public int $tries = 3;
    public int $timeout = 10;

    public function __construct(
        public readonly string $traceId,
        public readonly string $name,
        public readonly float $value,
        public readonly string $companyHash,
        public readonly ?string $category = null,
    ) {
        $this->onConnection(config('ai_infrastructure.queue_connection', 'redis'))->onQueue('ai-telemetry')->afterCommit();
    }

    public function backoff(): array
    {
        return [10, 60, 300];
    }

    public function handle(LangfuseTelemetrySink $sink): void
    {
        $sink->sendScore($this->traceId, $this->name, $this->value, $this->companyHash, $this->category);
    }

    public function failed(?Throwable $exception): void
    {
        Log::warning('AI feedback score export exhausted bounded retries.', [
            'trace_id' => $this->traceId,
            'exception_type' => $exception ? $exception::class : null,
        ]);
    }
}
