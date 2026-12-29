<?php

declare(strict_types=1);

namespace Chatom\Events;

use Chatom\Documents\Internal\ImmutableJson;
use InvalidArgumentException;
use Packman\Attributes\Spi;
use Packman\Attributes\SpiKind;

/** An immutable fact proposal. Audience and recipients are derived from its registered family. */
#[Spi(kind: SpiKind::Call, since: '1.0')]
final readonly class IntegrationEvent
{
    /** @var array<string, mixed> */
    public array $data;

    /** @param array<string, mixed> $data JSON values only, copied without references. */
    public function __construct(
        public string $familyKey,
        public string $occurrenceKey,
        public string $subject,
        array $data,
        public ?int $resourceRevision = null,
    ) {
        foreach ([$familyKey, $occurrenceKey, $subject] as $key) {
            if ($key === '' || strlen($key) > 255 || preg_match('/^[^\x00-\x20\x7f]+$/uD', $key) !== 1) {
                throw new InvalidArgumentException('INTEGRATION_EVENT_IDENTITY_INVALID');
            }
        }

        if ($resourceRevision !== null && $resourceRevision < 1) {
            throw new InvalidArgumentException('INTEGRATION_EVENT_REVISION_INVALID');
        }
        $this->data = ImmutableJson::object($data);
    }
}
