<?php

declare(strict_types=1);

namespace Chatom\Authorization\Internal\Services;

use Chatom\Authorization\Contracts\Authorizer;
use Chatom\Authorization\Contracts\MessageAccess;
use Chatom\Authorization\Data\AuthorizedChannel;
use Chatom\Authorization\Internal\SenderAuthorization;
use Chatom\Channels\Enums\ChannelAction;
use Chatom\Messages\Data\LockedMessage;
use Chatom\Messages\Data\MessageSnapshot;
use Chatom\Messages\Enums\MessageVisibilityRequirement;
use Chatom\Messages\Exceptions\MessageNotFoundException;
use Chatom\Messages\Internal\Reads\TransactionEpochs;
use Chatom\Operations\Internal\OperationHandles;
use Chatom\Operations\Pipeline\OperationContext;
use Chatom\Operations\Pipeline\Phase;
use Packman\Attributes\Internal;

#[Internal]
final readonly class LockedMessageAccess implements MessageAccess
{
    public function __construct(private OperationHandles $handles, private TransactionEpochs $epochs, private Authorizer $authorization, private SenderAuthorization $seats) {}

    public function requireVisible(OperationContext $context, AuthorizedChannel $channel, LockedMessage $message, MessageVisibilityRequirement $requirement): MessageSnapshot
    {
        $this->epochs->assertOperation($context, [Phase::Reauthorize]);
        $entry = $this->handles->authorized($context, $channel, $message);
        $shown = ! $message->snapshot->status->isHiddenFromStream();

        if (! $shown && $requirement === MessageVisibilityRequirement::Viewer) {
            $shown = $this->seats->withLockedSeat($context->space()->value, $channel->snapshot->id->value, $context->actor(), $entry['member'],
                fn (): bool => $this->authorization->can($context->actor(), ChannelAction::DeleteAnyMessage, $channel->snapshot->id, $context->space()));
        }

        if (! $shown) {
            throw MessageNotFoundException::forMessage('Message is unavailable.');
        }

        return $message->snapshot;
    }
}
