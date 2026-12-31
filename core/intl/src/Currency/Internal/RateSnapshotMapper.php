<?php

declare(strict_types=1);

namespace Flex\Intl\Currency\Internal;

use DateTimeImmutable;
use Flex\Intl\Currency\Data\RateSnapshot;
use Flex\Kernel\Support\TypedValue;
use Packman\Attributes\Internal;
use stdClass;

#[Internal]
final class RateSnapshotMapper
{
    public static function fromRow(stdClass $row): RateSnapshot
    {
        return new RateSnapshot(
            schema: TypedValue::text($row->schema_version),
            base: TypedValue::text($row->base),
            quote: TypedValue::text($row->quote),
            rateDecimal: TypedValue::text($row->rate_decimal),
            validOn: TypedValue::text($row->valid_on),
            observedAt: new DateTimeImmutable(TypedValue::text($row->observed_at)),
            source: TypedValue::text($row->source),
            publicationId: TypedValue::text($row->publication_id),
            publicationRevision: TypedValue::text($row->publication_revision),
            payloadSha256: TypedValue::text($row->payload_hash),
            id: TypedValue::text($row->id),
        );
    }

    public static function payloadHash(RateSnapshot $snapshot): string
    {
        return hash('sha256', implode("\0", [
            $snapshot->schema,
            $snapshot->base,
            $snapshot->quote,
            $snapshot->rateDecimal,
            $snapshot->validOn,
            $snapshot->observedAt->format('Y-m-d\TH:i:s\Z'),
            $snapshot->source,
            $snapshot->publicationId,
            $snapshot->publicationRevision,
        ]));
    }
}
