<?php

declare(strict_types=1);

namespace Chatom\Messages\Internal\Data;

use Packman\Attributes\Internal;

/**
 * One buffered durable notice. Presence and typing are not recovery input.
 * Revision and position are compared only inside their own entity domain.
 *
 * @phpstan-type RecoveryNoticeFields array<string, mixed>
 */
#[Internal]
final readonly class RecoveryNotice
{
    /**
     * @param  array<string, mixed>  $fields
     */
    public function __construct(
        public string $family,
        public string $entityId,
        public ?int $revision = null,
        public ?int $position = null,
        public array $fields = [],
    ) {}
}
