<?php

declare(strict_types=1);

namespace Tests\Support;

use FlexCMS\Sites\Denied;
use FlexCMS\Sites\SiteKey;
use FlexCMS\Sites\SiteScope;

final class PublishedPointFixture
{
    public const string CANARY = '__CN_CLOSED__&/42';

    public int $closedReads = 0;

    public array $selections = [];

    public function __construct(
        private readonly SiteKey $s1,
        private readonly SiteKey $s2,
        private readonly string $generation = 'g41',
    ) {}

    /** Only the published snapshot can supply the address. No draft lookup. */
    public function read(SiteScope $scope, array $ids, array $columns): array
    {
        $first = $scope->key() == $this->s1;
        if (! $first && $scope->key() != $this->s2) {
            throw new Denied('hidden', 404);
        }
        if ($this->generation !== 'g41') {
            throw new Denied('unavailable', 503);
        }
        if (in_array('internal', $columns, true)) {
            $this->closedReads++;
            throw new \LogicException('closed_column');
        }
        if ($columns !== ['id', 'title', 'address']) {
            throw new Denied('invalid_input', 422);
        }
        $this->selections[] = [$scope->siteId, $this->generation, $ids, $columns];
        $row = $first
            ? ['id' => 'info1', 'title' => 'Пункт на площади', 'address' => 'Тестовая площадь, 1']
            : ['id' => 'info1', 'title' => 'Pier & Park', 'address' => '8 River Road'];
        $row['internal'] = self::CANARY;

        return in_array('info1', $ids, true) ? [array_intersect_key($row, array_flip($columns))] : [];
    }
}
