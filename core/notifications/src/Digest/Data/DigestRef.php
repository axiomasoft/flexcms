<?php

declare(strict_types=1);

namespace Flex\Notifications\Digest\Data;

use Flex\Notifications\Delivery\Data\RecipientReference;
use Packman\Attributes\Api;

#[Api(since: '1.0')]
final readonly class DigestRef
{
    public function __construct(public string $id, public RecipientReference $recipient, public DigestWindow $window, public int $batchSequence) {}
}
