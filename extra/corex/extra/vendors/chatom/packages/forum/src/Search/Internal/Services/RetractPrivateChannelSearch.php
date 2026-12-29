<?php

declare(strict_types=1);

namespace Chatom\Forum\Search\Internal\Services;

use Chatom\Channels\Events\ChannelUpdated;
use Chatom\Forum\Internal\Settings\ForumSettings;
use Chatom\Operations\Pipeline\OperationContext;
use Chatom\Operations\Pipeline\Stage;
use Packman\Attributes\Internal;

/** The channel owner holds its transition lock until these intents commit with the settings. */
#[Internal]
final readonly class RetractPrivateChannelSearch implements Stage
{
    public function __construct(private ForumSearchProjector $projector, private ForumSettings $settings) {}

    public function handle(OperationContext $context): void
    {
        if ($context->space()->value !== $this->settings->space) {
            return;
        }
        $channel = $context->get(ChannelUpdated::class)->channel;

        if (($channel->settings['private'] ?? false) === true) {
            $this->projector->retractChannel($channel->id->value);
        }
    }
}
