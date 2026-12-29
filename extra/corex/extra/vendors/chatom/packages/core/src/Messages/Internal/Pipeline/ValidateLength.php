<?php

declare(strict_types=1);

namespace Chatom\Messages\Internal\Pipeline;

use Chatom\Configuration\Internal\Settings\MessageLimits;
use Chatom\Messages\Enums\RejectionCode;
use Chatom\Messages\Exceptions\MessageRejectedException;
use Chatom\Messages\Internal\Data\SendMessageInput;
use Chatom\Operations\Internal\Pipeline\RunningOperation;
use Chatom\Operations\Pipeline\OperationContext;
use Chatom\Operations\Pipeline\Stage;
use Chatom\Spaces\Internal\SpaceRegistry;
use Packman\Attributes\Internal;

#[Internal]
final readonly class ValidateLength implements Stage
{
    public function __construct(
        private MessageLimits $limits,
        private SpaceRegistry $spaces,
    ) {}

    public function handle(OperationContext $context): void
    {
        $data = $context->command();
        assert($data instanceof SendMessageInput);

        $spaceId = $data->space ?? $context->space()->value;
        $fingerprint = [$data->body, $spaceId];
        if ($context instanceof RunningOperation && $context->alreadyValidated(self::class, $fingerprint)) {
            return;
        }

        $limits = $this->limits->forSpace($this->spaces->get($spaceId));

        if ($limits->exceedsLength(mb_strlen($data->body))) {
            throw new MessageRejectedException(reason: RejectionCode::MessageTooLong);
        }

        if ($context instanceof RunningOperation) {
            $context->markValidated(self::class, $fingerprint);
        }
    }
}
