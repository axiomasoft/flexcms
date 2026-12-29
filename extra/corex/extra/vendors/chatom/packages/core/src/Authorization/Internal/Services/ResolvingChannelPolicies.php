<?php

declare(strict_types=1);

namespace Chatom\Authorization\Internal\Services;

use Chatom\Authorization\Contracts\ChannelPolicies;
use Chatom\Authorization\Internal\Policies\SpacePolicyResolver;
use Chatom\Authorization\Policies\ChannelPolicy;
use Chatom\Channels\Models\Channel;
use Packman\Attributes\Internal;

#[Internal]
final readonly class ResolvingChannelPolicies implements ChannelPolicies
{
    public function __construct(private SpacePolicyResolver $policies) {}

    public function forChannel(Channel $channel): ChannelPolicy
    {
        return $this->policies->forChannel($channel);
    }
}
