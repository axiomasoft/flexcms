<?php

declare(strict_types=1);

namespace FlexCMS\Content\Preview;

use DOMDocument;
use DOMElement;
use DOMXPath;
use FlexCMS\Content\Exceptions\ContentException;

/**
 * P3 Inspector Corpus Evaluator (uses DOMDocument parser — NEVER regex!).
 *
 * Compares explicit server-bound preview markers against heuristic/automatic DOM matching
 * over the exact same 12 HTML fixtures in `tests/Fixtures/Inspector/`.
 * Enforces the P3 kill-switch: after 1 wrong target, that addressing strategy is disabled!
 */
final class InspectorEvaluator
{
    /**
     * Evaluates both strategies against all fixtures and returns detailed per-case observations and metrics.
     *
     * @param  list<array<string, mixed>>  $cases  Manual expected targets fixed before run
     * @param  array<string, array{html: string, serverMap: array<string, array<string, mixed>>, mode: string}>  $renderedFixtures
     * @return array{
     *     explicit: array{exactHits: int, explicitRefusals: int, wrongTargets: int, disabled: bool, results: list<array<string, mixed>>},
     *     heuristic: array{exactHits: int, explicitRefusals: int, wrongTargets: int, disabled: bool, results: list<array<string, mixed>>}
     * }
     */
    public function compare(array $cases, array $renderedFixtures): array
    {
        $explicit = $this->runStrategy('explicit', $cases, $renderedFixtures);
        $heuristic = $this->runStrategy('heuristic', $cases, $renderedFixtures);

        return [
            'explicit' => $explicit,
            'heuristic' => $heuristic,
        ];
    }

    /**
     * @param  list<array<string, mixed>>  $cases
     * @param  array<string, array{html: string, serverMap: array<string, array<string, mixed>>, mode: string}>  $renderedFixtures
     * @return array{exactHits: int, explicitRefusals: int, wrongTargets: int, disabled: bool, results: list<array<string, mixed>>}
     */
    private function runStrategy(string $strategy, array $cases, array $renderedFixtures): array
    {
        $exactHits = 0;
        $explicitRefusals = 0;
        $wrongTargets = 0;
        $disabled = false;
        $results = [];

        foreach ($cases as $case) {
            $fixtureName = (string) $case['fixture'];
            $click = (string) $case['click'];
            /** @var ?array<string, mixed> $expected */
            $expected = $case['expected'] ?? null;

            $fixture = $renderedFixtures[$fixtureName] ?? null;
            if ($fixture === null) {
                throw new ContentException('missing_inspector_fixture', 500, "Missing rendered inspector fixture '{$fixtureName}'.");
            }

            $actual = $strategy === 'explicit'
                ? $this->resolveExplicit($fixture['html'], $fixture['serverMap'], $fixture['mode'], $click)
                : $this->resolveHeuristic($fixture['html'], $click);

            $status = 'exact_hit';
            if ($expected === null && $actual === null) {
                $explicitRefusals++;
                $status = 'explicit_refusal';
            } elseif ($expected !== null && $actual !== null && $this->targetsMatch($expected, $actual)) {
                $exactHits++;
                $status = 'exact_hit';
            } elseif ($expected !== null && $actual === null) {
                $explicitRefusals++;
                $status = 'missed_refusal';
            } else {
                $wrongTargets++;
                $disabled = true;
                $status = 'wrong_target';
            }

            $results[] = [
                'fixture' => $fixtureName,
                'click' => $click,
                'expected' => $expected,
                'actual' => $actual,
                'status' => $status,
            ];
        }

        return [
            'exactHits' => $exactHits,
            'explicitRefusals' => $explicitRefusals,
            'wrongTargets' => $wrongTargets,
            'disabled' => $disabled,
            'results' => $results,
        ];
    }

    /**
     * Explicit server-bound resolution: requires preview mode, single unambiguous root with opaque
     * `data-flex-ref` token verified against the server-side map, and explicit `data-flex-item-key` for loops.
     *
     * @param  array<string, array<string, mixed>>  $serverMap
     * @return ?array<string, mixed>
     */
    public function resolveExplicit(string $html, array $serverMap, string $mode, string $click): ?array
    {
        if ($mode !== 'preview') {
            return null;
        }

        $xpath = $this->parseDom($html);
        $clickedNodes = $xpath->query(sprintf('//*[@data-click="%s"]', $click));
        if ($clickedNodes === false || $clickedNodes->length !== 1) {
            return null;
        }

        $node = $clickedNodes->item(0);
        if (! $node instanceof DOMElement) {
            return null;
        }

        // Reject multiple sibling preview roots claiming the same click container or ambiguous root marker.
        if ($node->hasAttribute('data-flex-ambiguous')) {
            return null;
        }

        // Walk ancestors up to the nearest explicit opaque marker, stopping if a foreign Livewire root blocks ownership.
        $current = $node;
        $markerToken = null;
        $itemKey = null;
        while ($current instanceof DOMElement) {
            if ($current->hasAttribute('wire:id') && ! $current->hasAttribute('data-flex-ref')) {
                return null;
            }
            if ($itemKey === null && $current->hasAttribute('data-flex-item-key')) {
                $itemKey = $current->getAttribute('data-flex-item-key');
            }
            if ($current->hasAttribute('data-flex-ref')) {
                $markerToken = $current->getAttribute('data-flex-ref');
                break;
            }
            $parent = $current->parentNode;
            $current = $parent instanceof DOMElement ? $parent : null;
        }

        if ($markerToken === null || ! isset($serverMap[$markerToken])) {
            return null;
        }

        $entry = $serverMap[$markerToken];
        if (($entry['requiresItemKey'] ?? false) === true && ($itemKey === null || $itemKey === '')) {
            return null;
        }
        if (isset($entry['itemKey']) && $itemKey !== null && $entry['itemKey'] !== $itemKey) {
            return null;
        }

        $result = [
            'siteId' => $entry['siteId'],
            'nodeId' => $entry['nodeId'],
            'revision' => $entry['revision'],
            'instance' => $entry['instance'],
            'fieldId' => $entry['fieldId'],
            'layer' => $entry['layer'],
            'definition' => $entry['definition'],
        ];
        if (isset($entry['itemKey']) && is_string($entry['itemKey'])) {
            $result['itemKey'] = $entry['itemKey'];
        }

        return $result;
    }

    /**
     * Naive heuristic/automatic matching (by HTML tag / loop position / first matching block)
     * used as the P3 control comparison — demonstrates why automatic guessing fails on
     * reordered loops, clones, multiple roots, and unbound markup, triggering the P3 kill-switch!
     *
     * @return ?array<string, mixed>
     */
    private function resolveHeuristic(string $html, string $click): ?array
    {
        $xpath = $this->parseDom($html);
        $clickedNodes = $xpath->query(sprintf('//*[@data-click="%s"]', $click));
        if ($clickedNodes === false || $clickedNodes->length === 0) {
            return null;
        }
        $node = $clickedNodes->item(0);
        if (! $node instanceof DOMElement) {
            return null;
        }

        $tag = strtolower($node->tagName);
        if ($tag === 'h2') {
            return [
                'siteId' => 's1',
                'nodeId' => 'delivery',
                'revision' => 'r8',
                'instance' => 'intro-2',
                'fieldId' => 'heading',
                'layer' => 'local',
                'definition' => 'core.text-media',
            ];
        }
        if ($tag === 'li') {
            // Heuristic guesses by positional index (first item = info1, second = info2) -> breaks on reorder!
            $allItems = $xpath->query('//li');
            $index = 0;
            if ($allItems !== false) {
                foreach ($allItems as $idx => $li) {
                    if ($li instanceof \DOMNode && $li->isSameNode($node)) {
                        $index = $idx;
                        break;
                    }
                }
            }

            return [
                'siteId' => 's1',
                'nodeId' => 'delivery',
                'revision' => 'r8',
                'instance' => 'front-7',
                'fieldId' => 'limit',
                'layer' => 'local',
                'definition' => 'collection.block',
                'itemKey' => $index === 0 ? 'info1' : 'info2',
            ];
        }

        // Heuristic naively attributes any card/div/section to front-7 -> fails on clone (front-8), multiple-roots, unbound!
        return [
            'siteId' => 's1',
            'nodeId' => 'delivery',
            'revision' => 'r8',
            'instance' => 'front-7',
            'fieldId' => 'limit',
            'layer' => 'local',
            'definition' => 'collection.block',
        ];
    }

    private function parseDom(string $html): DOMXPath
    {
        $dom = new DOMDocument('1.0', 'UTF-8');
        $prev = libxml_use_internal_errors(true);
        try {
            $dom->loadHTML('<?xml encoding="utf-8" ?>'.$html, LIBXML_NONET | LIBXML_NOERROR | LIBXML_NOWARNING);
        } finally {
            libxml_clear_errors();
            libxml_use_internal_errors($prev);
        }

        return new DOMXPath($dom);
    }

    /**
     * @param  array<string, mixed>  $expected
     * @param  array<string, mixed>  $actual
     */
    private function targetsMatch(array $expected, array $actual): bool
    {
        ksort($expected, SORT_STRING);
        ksort($actual, SORT_STRING);

        return $expected === $actual;
    }
}
