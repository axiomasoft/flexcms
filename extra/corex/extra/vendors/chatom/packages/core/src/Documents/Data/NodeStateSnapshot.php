<?php

declare(strict_types=1);

namespace Chatom\Documents\Data;

use Chatom\Documents\Internal\ImmutableJson;
use InvalidArgumentException;
use Packman\Attributes\Api;

#[Api(since: '1.0')]
final readonly class NodeStateSnapshot
{
    /** @var array<string, mixed> */
    public array $data;

    /** @param array<string, mixed> $data */
    public function __construct(public NodeStateReference $reference, public int $version, array $data)
    {
        if ($version < 1) {
            throw new InvalidArgumentException('Node version must be positive.');
        }
        $this->data = ImmutableJson::object($data);
    }
}
