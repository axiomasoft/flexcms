<?php

declare(strict_types=1);

namespace FlexCMS\Sdk\Entity;

use InvalidArgumentException;

/**
 * FLS-projected entity preview card returned by `entities.get_summary_batch` (SDK contract).
 *
 * `redactedBadge === true` renders a `RedactedEntityBadge` for users holding only `plan:base`
 * without the vertical seat: protected commercial fields (subtitle, status badge) are never carried.
 */
final readonly class EntitySummaryItem
{
    private const string RFC3339_PATTERN = '/^(\d{4})-(\d{2})-(\d{2})T([01]\d|2[0-3]):[0-5]\d:[0-5]\d(\.\d+)?(Z|[+-](?:[01]\d|2[0-3]):[0-5]\d)$/D';

    /**
     * @throws InvalidArgumentException when the summary is malformed or a redacted badge leaks protected fields
     */
    public function __construct(
        public EntityRef $ref,
        public string $title,
        public ?string $subtitle,
        public ?string $statusBadge,
        public string $updatedAtIso,
        public int $aclVersion,
        public bool $redactedBadge = false,
    ) {
        if (trim($title) === '') {
            throw new InvalidArgumentException('EntitySummaryItem title must not be empty.');
        }

        if (preg_match(self::RFC3339_PATTERN, $updatedAtIso, $matches) !== 1
            || ! checkdate((int) $matches[2], (int) $matches[3], (int) $matches[1])) {
            throw new InvalidArgumentException(sprintf(
                'EntitySummaryItem updatedAtIso "%s" must be an RFC 3339 timestamp with offset.',
                $updatedAtIso,
            ));
        }

        if ($aclVersion < 0) {
            throw new InvalidArgumentException('EntitySummaryItem aclVersion must be >= 0.');
        }

        if ($redactedBadge && ($subtitle !== null || $statusBadge !== null)) {
            throw new InvalidArgumentException('EntitySummaryItem redacted badge must not carry subtitle or statusBadge.');
        }
    }
}
