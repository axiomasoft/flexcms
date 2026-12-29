<?php

declare(strict_types=1);

namespace Chatom\Documents\Data;

use Chatom\Documents\Internal\ImmutableJson;
use Chatom\Operations\Enums\ReceiptCode;
use Packman\Attributes\Api;

#[Api(since: '1.0')]
final readonly class NodeActionResult
{
    /**
     * @param  array<string, mixed>  $data
     * @param  array<string, mixed>|null  $viewerState
     */
    public function __construct(
        public string $instanceId,
        public int $version,
        array $data,
        ?array $viewerState,
        public ReceiptCode $receipt,
    ) {
        $this->data = ImmutableJson::object($data);
        $this->viewerState = $viewerState === null ? null : ImmutableJson::object($viewerState);
    }

    /** @var array<string, mixed> */
    public array $data;

    /** @var array<string, mixed>|null */
    public ?array $viewerState;
}
