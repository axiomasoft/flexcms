<?php

declare(strict_types=1);

namespace Chatom\Authorization\Internal\Jobs;

use Chatom\Authorization\Internal\Policies\SpacePolicyResolver;
use Chatom\Channels\Exceptions\ChannelNotFoundException;
use Chatom\Channels\Internal\Contracts\ChannelRepository;
use Chatom\Channels\Models\Channel;
use Chatom\Members\Exceptions\NotAMemberException;
use Chatom\Spaces\Concerns\CapturesTenantContext;
use Chatom\Spaces\Internal\Data\RestoredScope;
use Chatom\Spaces\Internal\Services\ScopeRehydrator;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Packman\Attributes\Internal;

/**
 * Reloads a serialized scope on a worker and re-authorizes the actor against the
 * channel at execution. The payload is scalar IDs plus the
 * definition digest plus the tenant it was dispatched in — never Request, Container, or live models.
 */
#[Internal]
final class ReauthorizeScopedWork implements ShouldQueue
{
    use CapturesTenantContext;
    use Queueable;

    /**
     * @param  array{space: string, actor_id: string, definition_digest: string, channel_id: string|null, object_id: string|null}  $scope
     */
    public function __construct(public array $scope)
    {
        $this->captureTenantContext();
    }

    public function handle(
        ScopeRehydrator $rehydrator,
        ChannelRepository $channels,
        SpacePolicyResolver $policies,
    ): RestoredScope {
        $this->verifyTenantContext();
        $restored = $rehydrator->restoreFromArray($this->scope);

        if ($restored->identity->channelId === null) {
            return $restored;
        }

        $channel = $channels->find(
            id: $restored->identity->channelId,
            space: $restored->identity->spaceId,
        );

        if (! $channel instanceof Channel) {
            throw ChannelNotFoundException::forMessage(
                "Unknown chatom channel [{$restored->identity->channelId}].",
            );
        }

        if (! $policies->forChannel($channel)->view($restored->actor, $channel)) {
            throw NotAMemberException::forMessage('This action is unauthorized.');
        }

        return $restored;
    }
}
