<?php

namespace App\Jobs;

use App\Services\OpenLibraryService;
use Carbon\Carbon;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;

class SyncBooksJob implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable, SerializesModels;

    public int $tries = 3;
    public int $timeout = 60;

    public function __construct(
        public string $query,
        public int $limit = 10,
        public int $page = 1,
        public ?string $sourceTimestamp = null,
    ) {}

    /**
     * Jeda waktu (detik) antar percobaan ulang jika job gagal.
     */
    public function backoff(): array
    {
        return [10, 30, 60];
    }

    public function handle(OpenLibraryService $service): void
    {
        $timestamp = $this->sourceTimestamp !== null
            ? Carbon::parse($this->sourceTimestamp)
            : null;

        $service->syncBooks(
            query: $this->query,
            limit: $this->limit,
            page: $this->page,
            sourceTimestamp: $timestamp,
        );
    }
}