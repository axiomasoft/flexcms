<?php

declare(strict_types=1);

namespace Chatom\Realtime\Internal;

use Chatom\Actors\Data\ActorRef;
use Chatom\Realtime\Contracts\ChannelNamer;
use Chatom\Spaces\Contracts\TenantContext;
use Chatom\Spaces\Data\SpaceId;
use Chatom\Spaces\Data\TenantKey;
use Packman\Attributes\Internal;

/**
 * The frozen channel names: the default space keeps `chatom.channel.{id}`, any other space publishes on
 * `chatom.space.{space}.channel.{id}`, and an actor on `chatom.user.{type}:{id}`. Inside a tenant every name starts with
 * `chatom.tenant.{tenant}.`; outside one the names stay as they are. Laravel matches a `{param}` of a channel
 * pattern as `[^.]+`, so a dynamic segment outside `^[A-Za-z0-9_:@-]+$` is written as `~` + unpadded base64url of its
 * bytes; uuid7, ulid, bigint ids and `type:id` stay as they are. The JS client mirrors this namer.
 */
#[Internal]
final readonly class DefaultChannelNamer implements ChannelNamer
{
    private const string DEFAULT_SPACE = 'default';

    public function __construct(private ?TenantContext $tenants = null) {}

    public function channel(SpaceId $space, string $channelId): string
    {
        if ($space->value === self::DEFAULT_SPACE) {
            return $this->tenant().'chatom.channel.'.self::segment($channelId);
        }

        return $this->tenant().'chatom.space.'.self::segment($space->value).'.channel.'.self::segment($channelId);
    }

    public function presence(SpaceId $space, string $channelId): string
    {
        return $this->channel($space, $channelId);
    }

    public function user(ActorRef $actor): string
    {
        return $this->tenant().'chatom.user.'.self::segment((string) $actor);
    }

    /** One channel-name segment: as is when it is channel-pattern safe, otherwise `~` + unpadded base64url. */
    public static function segment(string $value): string
    {
        if (preg_match('/^[A-Za-z0-9_:@-]+$/D', $value) === 1) {
            return $value;
        }

        return '~'.rtrim(strtr(base64_encode($value), '+/', '-_'), '=');
    }

    /** `chatom.tenant.{tenant}.` inside a tenant, nothing outside one; asked anew for every name. */
    private function tenant(): string
    {
        $tenant = $this->tenants?->current();

        return $tenant instanceof TenantKey ? 'chatom.tenant.'.$tenant->segment().'.' : '';
    }
}
