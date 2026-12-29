<?php

declare(strict_types=1);

namespace Chatom\Messages\Data;

use Chatom\Documents\Internal\ImmutableJson;
use Packman\Attributes\Api;

#[Api(since: '1.0')]
final readonly class ViewerMessageState
{
    /** @var array<string, mixed> */
    public array $data;

    /** @param array<string, mixed> $data */
    public function __construct(array $data)
    {
        $this->data = ImmutableJson::object($data);
    }
}
