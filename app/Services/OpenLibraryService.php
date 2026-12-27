<?php

namespace App\Services;

use App\Models\Book;
use App\Models\SyncLog;
use Carbon\CarbonInterface;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use RuntimeException;
use Throwable;

class OpenLibraryService
{
    private string $baseUrl;
    private string $userAgent;
    private int $timeout;

    public function __construct()
    {
        $this->baseUrl = rtrim(
            (string) config('services.open_library.base_url', 'https://openlibrary.org'),
            '/'
        );
        $this->userAgent = (string) config(
            'services.open_library.user_agent',
            'KatalogBukuAPI/1.0 (Laravel University Assignment)'
        );
        $this->timeout = max((int) config('services.open_library.timeout', 10), 1);
    }

    /**
     * Mengambil daftar buku dari endpoint /search.json Open Library
     * dengan timeout, header User-Agent, serta retry & backoff.
     */
    public function fetchBooks(string $query, int $limit = 10, int $page = 1): array
    {
        $maxAttempts = 3;

        for ($attempt = 1; $attempt <= $maxAttempts; $attempt++) {
            try {
                $response = Http::baseUrl($this->baseUrl)
                    ->timeout($this->timeout)
                    ->connectTimeout(min($this->timeout, 5))
                    ->withHeaders([
                        'User-Agent' => $this->userAgent,
                        'Accept' => 'application/json',
                    ])
                    ->get('/search.json', [
                        'q' => $query,
                        'limit' => $limit,
                        'page' => $page,
                        'fields' => 'key,title,author_name,first_publish_year',
                    ]);
            } catch (ConnectionException $e) {
                if ($attempt < $maxAttempts) {
                    sleep(2 ** ($attempt - 1));
                    continue;
                }

                throw new RuntimeException(
                    "Koneksi atau timeout ke Open Library API gagal setelah {$maxAttempts} percobaan: {$e->getMessage()}",
                    0,
                    $e
                );
            }

            if ($response->successful()) {
                $payload = $response->json();

                if (!is_array($payload) || !isset($payload['docs']) || !is_array($payload['docs'])) {
                    throw new RuntimeException('Format respons JSON Open Library tidak sesuai (key docs tidak ditemukan).');
                }

                return $payload['docs'];
            }

            $status = $response->status();

            if ($status === 429) {
                if ($attempt < $maxAttempts) {
                    $retryAfter = (int) $response->header('Retry-After');
                    $delay = $retryAfter > 0 ? min($retryAfter, 10) : (2 ** ($attempt - 1));
                    sleep($delay);
                    continue;
                }

                throw new RuntimeException(
                    "Batas permintaan (HTTP 429) ke Open Library terlampaui setelah {$maxAttempts} percobaan.",
                    429
                );
            }

            if ($response->serverError()) {
                if ($attempt < $maxAttempts) {
                    sleep(2 ** ($attempt - 1));
                    continue;
                }

                throw new RuntimeException(
                    "Server Open Library mengembalikan error HTTP {$status} setelah {$maxAttempts} percobaan.",
                    $status
                );
            }

            throw new RuntimeException("Permintaan ke Open Library ditolak (HTTP {$status}).", $status);
        }

        throw new RuntimeException('Gagal mengambil data dari Open Library API.');
    }

    /**
     * Sinkronisasi data buku ke database lokal dengan anti-duplikasi,
     * resolusi konflik last-write-wins berbasis synced_at, dan pencatatan SyncLog.
     */
    public function syncBooks(
        string $query,
        int $limit = 10,
        int $page = 1,
        ?CarbonInterface $sourceTimestamp = null
    ): SyncLog {
        $syncLog = SyncLog::create([
            'started_at' => now(),
            'total_fetched' => 0,
            'total_inserted' => 0,
            'total_updated' => 0,
        ]);

        $incomingSyncedAt = $sourceTimestamp ?? now();

        try {
            $docs = $this->fetchBooks($query, $limit, $page);

            $totalFetched = count($docs);
            $totalInserted = 0;
            $totalUpdated = 0;

            DB::transaction(function () use ($docs, $incomingSyncedAt, $syncLog, &$totalInserted, &$totalUpdated) {
                foreach ($docs as $doc) {
                    $mapped = $this->mapBookData($doc);

                    if ($mapped === null) {
                        continue;
                    }

                    $existing = Book::where('external_id', $mapped['external_id'])->first();

                    if ($existing === null) {
                        Book::create([
                            ...$mapped,
                            'synced_at' => $incomingSyncedAt,
                            'sync_log_id' => $syncLog->id,
                        ]);
                        $totalInserted++;
                        continue;
                    }

                    // Last-write-wins: jika data lokal punya synced_at lebih baru, pertahankan data lokal.
                    if ($existing->synced_at !== null && $incomingSyncedAt->lessThan($existing->synced_at)) {
                        continue;
                    }

                    $hasChanges = $existing->title !== $mapped['title']
                        || $existing->author_name !== $mapped['author_name']
                        || $existing->first_publish_year !== $mapped['first_publish_year'];

                    $existing->fill([
                        ...$mapped,
                        'synced_at' => $incomingSyncedAt,
                        'sync_log_id' => $syncLog->id,
                    ])->save();

                    if ($hasChanges) {
                        $totalUpdated++;
                    }
                }
            });

            $syncLog->update([
                'finished_at' => now(),
                'total_fetched' => $totalFetched,
                'total_inserted' => $totalInserted,
                'total_updated' => $totalUpdated,
            ]);

            return $syncLog->fresh();
        } catch (Throwable $e) {
            $syncLog->update([
                'finished_at' => now(),
                'error_message' => $e->getMessage(),
            ]);

            throw $e;
        }
    }

    /**
     * Memetakan satu item dari array docs Open Library ke kolom tabel books.
     */
    private function mapBookData(mixed $doc): ?array
    {
        if (!is_array($doc)) {
            return null;
        }

        $externalId = trim((string) ($doc['key'] ?? ''));
        $title = trim((string) ($doc['title'] ?? ''));

        if ($externalId === '' || $title === '') {
            return null;
        }

        $authorName = null;
        if (isset($doc['author_name']) && is_array($doc['author_name'])) {
            $authors = array_values(array_filter(
                array_map(fn ($name) => is_string($name) ? trim($name) : '', $doc['author_name']),
                fn (string $name) => $name !== ''
            ));

            if ($authors !== []) {
                $authorName = mb_substr(implode(', ', $authors), 0, 255);
            }
        }

        $year = isset($doc['first_publish_year']) && is_numeric($doc['first_publish_year'])
            ? (int) $doc['first_publish_year']
            : null;

        return [
            'external_id' => mb_substr($externalId, 0, 255),
            'title' => mb_substr($title, 0, 255),
            'author_name' => $authorName,
            'first_publish_year' => $year,
        ];
    }
}