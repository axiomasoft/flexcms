<?php

declare(strict_types=1);

namespace Chatom\Documents\Pipeline;

use Chatom\Documents\Internal\ImmutableJson;
use Packman\Attributes\Spi;
use Packman\Attributes\SpiKind;

#[Spi(kind: SpiKind::Call, since: '1.0')]
final readonly class NodeMutation
{
    /** @param array<string, mixed> $data
     * @param  array<string, mixed>|null  $viewerState
     */
    public function __construct(
        public string $channelId,
        public string $messageId,
        public string $instanceId,
        public string $type,
        public int $version,
        array $data,
        public string $actorId,
        public ?string $idempotencyKey,
        ?array $viewerState,
    ) {
        $this->data = ImmutableJson::object($data);
        $this->viewerState = $viewerState === null ? null : ImmutableJson::object($viewerState);
    }

    /** @var array<string, mixed> */
    public array $data;

    /** @var array<string, mixed>|null */
    public ?array $viewerState;
}
