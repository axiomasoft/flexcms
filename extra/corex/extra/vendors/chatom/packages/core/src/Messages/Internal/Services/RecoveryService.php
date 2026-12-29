<?php

declare(strict_types=1);

namespace Chatom\Messages\Internal\Services;

use Chatom\Actors\Contracts\ActorDirectory;
use Chatom\Messages\Internal\Contracts\RecoveryReader;
use Chatom\Messages\Internal\Data\RecoveryRequest;
use Chatom\Operations\Pipeline\OperationSnapshot;
use Chatom\Spaces\Internal\SpaceRegistry;
use Chatom\Telemetry\Signals;
use Illuminate\Contracts\Container\Container;
use Packman\Attributes\Internal;

/**
 * One transport-neutral snapshot. It does not paginate history, move the
 * private read mark, or promise replay from a checkpoint.
 */
#[Internal]
final readonly class RecoveryService
{
    public const int SCHEMA = 1;

    public const int FRESH_SECONDS = 900;

    public const array REPLACEMENT = [
        'channel',
        'members',
        'messages',
        'reactions',
        'pins',
        'nodes',
        'viewer',
    ];

    public function __construct(
        private RecoveryReader $reader,
        private Container $container,
        private Signals $signals,
    ) {}

    /**
     * @return array<string, mixed>
     */
    public function snapshot(OperationSnapshot $context, RecoveryRequest $request, bool $viewable = true): array
    {
        if ($context->channelId !== $request->channelId) {
            return $this->clear($context, $request, 'scope_mismatch');
        }

        if (! $this->connectionMatches($context)) {
            return $this->clear($context, $request, 'connection_mismatch');
        }

        // A channel the reader may not view answers exactly like a missing one, whatever its seat says.
        if (! $viewable) {
            return $this->clear($context, $request, 'not_found');
        }

        $read = $this->reader->read(
            spaceId: $context->spaceId,
            channelId: $request->channelId,
            actorId: resolve(ActorDirectory::class)->refOf($context->actor),
            messageLimit: $request->messageLimit,
            viewer: $context->actor,
        );

        if ($read['found'] !== true) {
            return $this->clear($context, $request, 'not_found');
        }

        if ($read['active_member'] !== true) {
            $this->signals->recoveryFail(outcome: 'unauthorized');

            return $this->clear($context, $request, 'not_member');
        }

        $verdict = $this->checkpointVerdict($request->presentedCheckpoint, $context);

        if ($verdict === 'version_mismatch' || $verdict === 'expired') {
            $this->signals->recoveryFail(outcome: $verdict);
        }

        return [
            'disposition' => 'replace',
            'reason' => null,
            'schema' => self::SCHEMA,
            'checkpoint_verdict' => $verdict,
            'checkpoint' => $this->issueCheckpoint($context),
            'replacement' => self::REPLACEMENT,
            'history_continuation' => $read['history_continuation'],
            'viewer' => [
                'last_read_position' => $read['viewer_read_position'],
            ],
            'channel' => $read['channel'],
            'members' => $read['members'],
            'removed_members' => $read['removed_members'],
            'messages' => $read['messages'],
            'reactions' => $read['reactions'],
            'pins' => $read['pins'],
            'nodes' => $read['nodes'],
            'high_position' => $read['high_position'],
            'core_only' => $context->capabilities === [],
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private function clear(OperationSnapshot $context, RecoveryRequest $request, string $reason): array
    {
        return [
            'disposition' => 'clear',
            'reason' => $reason,
            'schema' => self::SCHEMA,
            'checkpoint_verdict' => $this->checkpointVerdict($request->presentedCheckpoint, $context),
            'checkpoint' => $this->issueCheckpoint($context),
            'replacement' => self::REPLACEMENT,
            'history_continuation' => null,
            'viewer' => ['last_read_position' => null],
            'channel' => null,
            'members' => [],
            'removed_members' => [],
            'messages' => [],
            'reactions' => [],
            'pins' => [],
            'nodes' => [],
            'high_position' => 0,
            'core_only' => $context->capabilities === [],
        ];
    }

    private function connectionMatches(OperationSnapshot $context): bool
    {
        if (! $this->container->bound(SpaceRegistry::class)) {
            return true;
        }

        $registry = $this->container->make(SpaceRegistry::class);

        if (! $registry->has($context->spaceId)) {
            return false;
        }

        return $registry->get($context->spaceId)->connectionName() === $context->connection;
    }

    private function issueCheckpoint(OperationSnapshot $context): string
    {
        return implode('.', [
            'chatom-recovery',
            'v'.self::SCHEMA,
            $context->spaceId,
            $context->channelId,
            (string) now()->getTimestamp(),
        ]);
    }

    private function checkpointVerdict(?string $token, OperationSnapshot $context): string
    {
        if ($token === null || $token === '') {
            return 'issued';
        }

        $parts = explode('.', $token);

        if (count($parts) !== 5 || $parts[0] !== 'chatom-recovery' || $parts[1] !== 'v'.self::SCHEMA) {
            return 'version_mismatch';
        }

        if ($parts[2] !== $context->spaceId || $parts[3] !== $context->channelId || preg_match('/^\d+\z/', $parts[4]) !== 1) {
            return 'version_mismatch';
        }

        $issued = (int) $parts[4];
        $now = now()->getTimestamp();

        if ($issued <= 0 || $issued > $now + 5 || ($now - $issued) > self::FRESH_SECONDS) {
            return 'expired';
        }

        return 'current';
    }
}
