<?php

declare(strict_types=1);

namespace FlexCMS\Intl\Currency\Internal;

use DateTimeImmutable;
use FlexCMS\Intl\Currency\Contracts\RateProvider;
use FlexCMS\Intl\Currency\Data\RateLookup;
use FlexCMS\Intl\Currency\Data\RateQuery;
use Illuminate\Database\Connection;
use Illuminate\Database\Query\Builder;
use Override;
use Packman\Attributes\Internal;

#[Internal]
final readonly class SqlRateProvider implements RateProvider
{
    public function __construct(
        private Connection $connection,
    ) {}

    #[Override]
    public function lookup(RateQuery $query): RateLookup
    {
        if ($query->sourceSelection === []) {
            return new RateLookup(status: 'unsupported', snapshot: null);
        }

        $source = $query->sourceSelection[0];

        $row = $this->connection->table('intl_rate_snapshots')
            ->where('base', strtoupper($query->base))
            ->where('quote', strtoupper($query->quote))
            ->where('source', $source)
            ->where('valid_on', '<=', $query->onDate)
            ->when(
                $query->publicationCutoff !== null,
                fn (Builder $builder) => $builder->where('observed_at', '<=', $query->publicationCutoff?->format('Y-m-d H:i:s')),
            )
            ->latest('valid_on')
            ->latest('observed_at')
            ->orderByDesc('publication_revision')
            ->first();

        if ($row === null) {
            $future = $this->connection->table('intl_rate_snapshots')
                ->where('base', strtoupper($query->base))
                ->where('quote', strtoupper($query->quote))
                ->where('source', $source)
                ->where('valid_on', '>', $query->onDate)
                ->exists();

            return new RateLookup(status: $future ? 'missing' : 'missing', snapshot: null);
        }

        $snapshot = RateSnapshotMapper::fromRow(row: $row);
        $ageDays = new DateTimeImmutable($query->onDate)->diff(new DateTimeImmutable($snapshot->validOn))->days ?? 0;

        if ($ageDays > $query->maxAgeDays) {
            if (! $query->allowStale) {
                return new RateLookup(status: 'stale', snapshot: $snapshot);
            }
        }

        return new RateLookup(status: 'found', snapshot: $snapshot);
    }
}
