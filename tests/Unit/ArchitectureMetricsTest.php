<?php

declare(strict_types=1);

namespace Tests\Unit;

use FlexQa\Architecture\ArchitectureMetrics;
use FlexQa\Architecture\ArchitectureReview;
use FlexQa\Architecture\History;
use FlexQa\Architecture\SourceMetrics;
use PhpParser\ParserFactory;
use PHPUnit\Framework\TestCase;

require_once __DIR__.'/../../tools/qa/architecture/ArchitectureReview.php';
require_once __DIR__.'/../../tools/qa/architecture/MethodDepth.php';
require_once __DIR__.'/../../tools/qa/architecture/SourceMetrics.php';
require_once __DIR__.'/../../tools/qa/architecture/History.php';
require_once __DIR__.'/../../tools/qa/architecture/ArchitectureMetrics.php';

final class ArchitectureMetricsTest extends TestCase
{
    public function test_review_keeps_both_methods_and_matches_them_across_line_shifts(): void
    {
        $code = <<<'CODE'
            <?php
            interface Api { public function get(?int $id): bool; }
            class Record {
                public int $limit = 2;
                public function __construct(public ?bool $visible, public int|string|null $id) {}
                public function get(?int $id): bool { return $id === $this->id; }
            }
            class Reader {
                public function __construct(private Record $record) {}
                private function call(): void { $this->send(1, 2, 3, 4, 5, 6, 7, id: $this->id); }
            }
            CODE;
        $before = self::review($code);
        self::assertSame([], ArchitectureReview::changes($before, self::review(str_replace('class Record', "\nclass Record", $code))));
        $methods = $before['review']['methods'];
        self::assertCount(5, $methods);
        self::assertSame(0, $methods['s.php Api::get']['cc']);
        self::assertSame(1, $methods['s.php Record::get']['cc']);
        self::assertSame('record', $methods['s.php Record::__construct']['kind']);
        self::assertSame('constructor', $methods['s.php Reader::__construct']['kind']);
        self::assertSame(2, $methods['s.php Record::__construct']['nullable']);
        self::assertSame(1, $methods['s.php Record::__construct']['bool']);
        self::assertSame(3, $before['review']['publicFields']['s.php Record']);
        self::assertSame(['args' => 8, 'named' => 1, 'forwarded' => 1], array_first($before['review']['wideCalls']));
    }

    public function test_smaller_entry_point_does_not_hide_more_methods_and_a_wider_signature(): void
    {
        $before = self::review('<?php function run($a) { if ($a) { echo 1; } }');
        $after = self::review('<?php function run($a) { step($a); } function step($a,$b,$c,$d,$e,$f,$g,$h) { if ($a) { echo 1; } }');
        $methods = ArchitectureReview::changes($before, $after)['methods'];
        self::assertSame(2, $methods['s.php run']['before']['cc']);
        self::assertSame(1, $methods['s.php run']['after']['cc']);
        self::assertNull($methods['s.php step']['before']);
        self::assertSame(8, $methods['s.php step']['after']['params']);
        self::assertSame(2, $methods['s.php step']['after']['cc']);
        self::assertSame(0, $methods['s.php run']['before']['calls']);
        self::assertSame(1, $methods['s.php run']['after']['calls']);
    }

    public function test_nested_methods_own_their_calls_while_closures_stay_with_the_caller(): void
    {
        $rows = self::review('<?php function run() { tap(fn () => act()); return new class { function save() { write(); } }; }')['review'];
        self::assertSame(4, $rows['calls']['s.php']);
        self::assertSame(3, $rows['methods']['s.php run']['calls']);
        self::assertSame(4, array_sum(array_column($rows['methods'], 'calls')));
    }

    public function test_intermediate_calls_are_counted_across_the_whole_file(): void
    {
        $base = self::review('<?php function run() { if (enabled()) { send(); } }');
        $current = self::review('<?php function run() { first(); } function first() { second(); } function second() { if (enabled()) { send(); } }');
        $diff = ArchitectureReview::changes($base, $current);
        self::assertSame(2, $diff['methods']['s.php run']['before']['cc']);
        self::assertSame(1, $diff['methods']['s.php run']['after']['cc']);
        self::assertSame(2, $diff['calls']['s.php']['before']);
        self::assertSame(4, $diff['calls']['s.php']['after']);
        self::assertSame(4, array_sum(array_column($current['review']['methods'], 'cc')));
    }

    public function test_replacing_one_dependency_or_exclusion_is_visible_with_unchanged_totals(): void
    {
        $base = new ArchitectureReview;
        $base->dependencies('imports', ['app' => ['a' => 1]]);
        $base->exclusions('excludePaths', ['a.php']);
        $current = new ArchitectureReview;
        $current->dependencies('imports', ['app' => ['b' => 1]]);
        $current->exclusions('excludePaths', ['b.php']);
        $changes = ArchitectureReview::changes(['review' => $base->rows], ['review' => $current->rows]);

        self::assertSame(['before' => 1, 'after' => null], $changes['imports']['app -> a']);
        self::assertSame(['before' => null, 'after' => 1], $changes['imports']['app -> b']);
        self::assertSame(['analyseAndScan a.php', 'analyseAndScan b.php'], array_keys($changes['excludePaths']));
    }

    public function test_review_distinguishes_analysis_only_from_excluding_symbol_discovery(): void
    {
        $base = new ArchitectureReview;
        $base->exclusions('excludePaths', ['a.php', 'b.php']);
        $grouped = new ArchitectureReview;
        $grouped->exclusions('excludePaths', ['analyseAndScan' => ['a.php', 'b.php']]);
        self::assertSame($base->rows, $grouped->rows);
        $changed = new ArchitectureReview;
        $changed->exclusions('excludePaths', ['analyse' => ['a.php'], 'analyseAndScan' => ['b.php']]);
        $diff = ArchitectureReview::changes(['review' => $base->rows], ['review' => $changed->rows]);
        self::assertSame(['analyseAndScan a.php', 'analyse a.php'], array_keys($diff['excludePaths']));
    }

    public function test_summary_only_baseline_is_not_an_empty_review(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        ArchitectureReview::changes(['schema' => 1], self::review('<?php'));
    }

    /** @return array{review: array<string, array<string, mixed>>} */
    private static function review(string $code): array
    {
        $review = new ArchitectureReview;
        new SourceMetrics((new ParserFactory)->createForHostVersion(), 's.php', $code, $review);

        return ['review' => $review->rows];
    }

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
