<?php

declare(strict_types=1);

namespace Chatom\Forum\Internal\Events;

use InvalidArgumentException;
use Packman\Attributes\Internal;

/** Persist's flat domain facts; wire identity, audience and delivery state belong to later boundaries. */
#[Internal]
final readonly class ForumFact
{
    /** @var array<string, scalar|null> */
    public array $data;

    /** @param array<array-key, mixed> $data Untrusted keys are checked before becoming a fact. */
    public function __construct(public string $name, public string $subject, array $data, public ?int $resourceRevision = null)
    {
        $copy = [];
        foreach ($data as $key => $value) {
            if (! is_string($key) || (! is_scalar($value) && $value !== null) || (is_float($value) && ! is_finite($value))) {
                throw new InvalidArgumentException('Forum domain facts contain flat JSON scalar values only.');
            }
            $copy[$key] = $value;
        }
        $this->data = $copy;
    }
}
