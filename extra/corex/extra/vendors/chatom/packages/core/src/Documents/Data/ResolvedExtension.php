<?php

declare(strict_types=1);

namespace Chatom\Documents\Data;

use Chatom\Documents\Internal\ImmutableJson;
use Packman\Attributes\Api;

/**
 * One resolved extension instance for the read surface: the document
 * node's identity plus its resolved `data` state. For a render-only node the
 * `data` is the node's own attrs.data passthrough; for a stateful
 * (storage:child_table) node it is the kind's child-row `data` MERGED on top of
 * the node snapshot, keyed by the node's instanceId — the companion the frontend
 * matches to a `content` node by instanceId.
 *
 * Hand-rolled `final readonly` DTO like readonly value objects — core stays
 * illuminate/* only, no spatie/laravel-data.
 */
#[Api(since: '1.0')]
final readonly class ResolvedExtension
{
    /**
     * @param  array<string, mixed>  $data  the resolved instance state (node snapshot
     *                                      with any child-row state merged over it)
     * @param  string  $status  `ok`, or `unknown` when the node is opaque: stored as is, to be shown by its fallbackText
     * @param  string|null  $reason  why it is unknown: `unregistered`, `future_version`, `invalid_version` or `upgrade_failed`
     */
    public function __construct(
        public string $type,
        public int $version,
        public string $instanceId,
        public ?string $fallbackText,
        array $data,
        public string $status = 'ok',
        public ?string $reason = null,
    ) {
        $this->data = ImmutableJson::object($data);
    }

    /** @var array<string, mixed> */
    public array $data;

    /**
     * @return array<string, mixed>
     */
    public function toArray(): array
    {
        return [
            'type' => $this->type,
            'version' => $this->version,
            'instanceId' => $this->instanceId,
            'fallbackText' => $this->fallbackText,
            'data' => $this->data,
            'status' => $this->status,
            'reason' => $this->reason,
        ];
    }
}
