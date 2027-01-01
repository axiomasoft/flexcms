<?php

declare(strict_types=1);

namespace Tests\Unit;

use FlexQa\Architecture\ArchitectureMetrics;
use FlexQa\Architecture\History;
use FlexQa\Architecture\SourceMetrics;
use PhpParser\ParserFactory;
use PHPUnit\Framework\TestCase;

require_once __DIR__.'/../../tools/qa/architecture/MethodDepth.php';
require_once __DIR__.'/../../tools/qa/architecture/SourceMetrics.php';
require_once __DIR__.'/../../tools/qa/architecture/History.php';
require_once __DIR__.'/../../tools/qa/architecture/ArchitectureMetrics.php';

final class ArchitectureMetricsTest extends TestCase
{
    public function test_method_statistics_separate_declarations_and_executable_bodies(): void
    {
        $source = new SourceMetrics((new ParserFactory)->createForHostVersion(), 'src/Contracts/Api.php', <<<'CODE'
            <?php
            declare(strict_types=1);
            use Service\{Reader, Writer as Sink};
            interface Api { public function get(mixed $id): bool; }
            class Read {
                public int $limit = 2;
                public function __construct(private Sink $sink) {}
                public function get($id): bool {
                    if ($id && $this->limit) {
                        foreach ($id as $item) { return true; }
                    }
                    return false;
                }
            }
            CODE);
        self::assertSame(['Service\\Reader', 'Service\\Writer'], $source->imports);
        self::assertSame(1, $source->counts['strict']);
        self::assertSame(1, $source->counts['contracts']);
        self::assertSame(2, $source->counts['methods']);
        self::assertSame(3, $source->counts['params']);
        self::assertSame(2, $source->counts['typedParams']);
        self::assertSame(2, $source->counts['returns']);
        self::assertSame(1, $source->counts['mixed']);
        self::assertSame(4, $source->methods[1]['cc']);
        self::assertSame(2, $source->methods[1]['depth']);
    }

    public function test_duplicate_bodies_ignore_comments_but_preserve_literals(): void
    {
        $body = str_repeat('echo "a";', 17);
        $source = new SourceMetrics((new ParserFactory)->createForHostVersion(), 'file.php',
            '<?php function a() {'.$body.'} function b() { /* extra */ '.$body.' } function c() {'.str_replace('a', 'b', $body).'}');
        self::assertNotNull($source->methods[0]['hash']);
        self::assertSame($source->methods[0]['hash'], $source->methods[1]['hash']);
        self::assertNotSame($source->methods[0]['hash'], $source->methods[2]['hash']);
    }

    public function test_cycles_exclude_one_way_edges(): void
    {
        self::assertSame([['a', 'b', 'c']], ArchitectureMetrics::cycles([
            'a' => ['b' => 1], 'b' => ['c' => 3], 'c' => ['a' => 1, 'd' => 1], 'd' => [],
        ]));
    }

    public function test_cochange_counts_each_package_pair_once_per_commit(): void
    {
        $log = '@@'.str_repeat('a', 40)."\n3\t2\tx\n2\t0\ty\n1\t0\tz\n@@".str_repeat('b', 40)."\n0\t1\tx\n";
        $history = new History($log, ['x' => 'p', 'y' => 'p', 'z' => 'q']);
        self::assertSame(6, $history->churn['x']);
        self::assertSame(2, $history->touches['x']);
        self::assertSame(['p + q' => 1], $history->cochange);
    }

    public function test_delta_handles_added_and_removed_packages(): void
    {
        $previous = ['schema' => 1, 'summary' => ['files' => 2], 'packages' => ['p' => ['files' => 2]]];
        $current = ['schema' => 1, 'summary' => ['files' => 1], 'packages' => ['q' => ['files' => 1]]];
        self::assertSame([], ArchitectureMetrics::delta($previous, $previous));
        self::assertSame(['summary' => ['files' => -1], 'q' => ['files' => 1], 'p' => ['files' => -2]], ArchitectureMetrics::delta($previous, $current));
    }

    public function test_delta_skips_churn_for_different_history_windows(): void
    {
        $base = ['schema' => 1, 'summary' => ['churn' => 5, 'files' => 1], 'packages' => [], 'history' => ['commits' => 100]];
        $current = ['schema' => 1, 'summary' => ['churn' => 0, 'files' => 2], 'packages' => []];
        self::assertSame(['summary' => ['files' => 1]], ArchitectureMetrics::delta($base, $current));
    }
}
