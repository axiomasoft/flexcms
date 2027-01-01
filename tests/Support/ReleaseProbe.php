<?php

declare(strict_types=1);

namespace Tests\Support;

use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;

/** Bounded counters for the CLI publisher and outbox worker that precede the FPM probe. */
final class ReleaseProbe
{
    private int|float $started;

    private int $queries = 0;

    private float $sqlMs = 0;

    /** @var array<string, array{wall_ms: float, queries: int, sql_ms: float, used_bytes: int}> */
    private array $stages = [];

    public function __construct(public readonly int $pages)
    {
        if ($pages < 1 || $pages > 100) {
            throw new InvalidArgumentException('Expected 1..100 pages');
        }
        DB::listen(function (QueryExecuted $event): void {
            $this->queries++;
            $this->sqlMs += $event->time ?? 0;
        });
        $this->start();
    }

    public function start(): void
    {
        $this->queries = 0;
        $this->sqlMs = 0;
        $this->started = hrtime(true);
    }

    public function finish(string $stage): void
    {
        $this->stages[$stage] = [
            'wall_ms' => (hrtime(true) - $this->started) / 1e6,
            'queries' => $this->queries,
            'sql_ms' => $this->sqlMs,
            'used_bytes' => memory_get_usage(),
        ];
    }

    public function export(): void
    {
        file_put_contents('/tmp/flex-probe/batch.json', json_encode([
            'pages' => $this->pages,
            'stages' => $this->stages,
            'peak_bytes' => memory_get_peak_usage(true),
        ], JSON_THROW_ON_ERROR));
    }
}
