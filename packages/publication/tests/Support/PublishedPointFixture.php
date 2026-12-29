<?php

declare(strict_types=1);

namespace Tests\Support;

use FlexCMS\Publication\Internal\ScopeContext;

final class PublishedPointFixture
{
    public const string CANARY = '__CN_CLOSED__&/42';

    public int $closedReads = 0;

    /** @var list<array{0: string, 1: string, 2: list<string>, 3: list<string>}> */
    public array $selections = [];

    public function __construct(
        private readonly object $s1,
        private readonly object $s2,
        private readonly string $release = 'r41',
    ) {}

    /**
     * Only the published snapshot can supply the address. No draft lookup.
     *
     * @param  list<string>  $ids
     * @param  list<string>  $columns
     * @return list<array<string, mixed>>
     */
    public function read(object $scope, array $ids, array $columns): array
    {
        $ctx = ScopeContext::from($scope);
        $s1Ctx = ScopeContext::from($this->s1);
        $s2Ctx = ScopeContext::from($this->s2);

        $first = $ctx->installationId === $s1Ctx->installationId && $ctx->siteId === $s1Ctx->siteId;
        $second = $ctx->installationId === $s2Ctx->installationId && $ctx->siteId === $s2Ctx->siteId;
        if (! $first && ! $second) {
            throw new \RuntimeException('hidden', 404);
        }
        if ($this->release !== 'r41') {
            throw new \RuntimeException('unavailable', 503);
        }
        if (in_array('internal', $columns, true)) {
            $this->closedReads++;
            throw new \LogicException('closed_column');
        }
        if ($columns !== ['id', 'title', 'address']) {
            throw new \RuntimeException('invalid_input', 422);
        }
        $this->selections[] = [$ctx->siteId, $this->release, $ids, $columns];
        $row = $first
            ? ['id' => 'info1', 'title' => 'Пункт на площади', 'address' => 'Тестовая площадь, 1']
            : ['id' => 'info1', 'title' => 'Pier & Park', 'address' => '8 River Road'];
        $row['internal'] = self::CANARY;

        return in_array('info1', $ids, true) ? [array_intersect_key($row, array_flip($columns))] : [];
    }
}
