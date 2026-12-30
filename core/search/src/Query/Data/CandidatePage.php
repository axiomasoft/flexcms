<?php

declare(strict_types=1);

namespace FlexCMS\Search\Query\Data;

use FlexCMS\Search\Projection\Data\ProjectionInput;
use InvalidArgumentException;
use Packman\Attributes\Api;

#[Api(since: '2.0.0')]
final readonly class CandidatePage
{
    /** @param list<Candidate> $candidates */
    public function __construct(public array $candidates, public ?string $nextPosition)
    {
        ProjectionInput::objects(items: $candidates, class: Candidate::class);

        if ($nextPosition !== null && ($nextPosition === '' || strlen($nextPosition) > 8192)) {
            throw new InvalidArgumentException('Invalid backend search position.');
        }
    }
}
