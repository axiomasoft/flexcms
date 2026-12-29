<?php

declare(strict_types=1);

namespace Chatom\Forum\Internal\Pipeline;

use Chatom\Forum\Internal\Settings\ForumSettings;
use Chatom\Forum\Search\Internal\Services\ForumSearchProjector;
use Chatom\Messages\Data\MessageView;
use Chatom\Messages\Enums\DeleteScope;
use Chatom\Messages\Pipeline\MessageMutation;
use Chatom\Messages\Pipeline\PersistedMessage;
use Chatom\Operations\Pipeline\OperationContext;
use Chatom\Operations\Pipeline\Stage;
use Packman\Attributes\Internal;

#[Internal]
final readonly class ProjectSearchDocument implements Stage
{
    public function __construct(
        private ForumSearchProjector $projector,
        private ForumSettings $settings,
    ) {}

    public function handle(OperationContext $context): void
    {
        if ($context->space()->value !== $this->settings->space) {
            return;
        }

        if ($context->has(MessageMutation::class) && $context->get(MessageMutation::class)->deleteScope === DeleteScope::SelfOnly) {
            return;
        }

        $this->projector->project($context->get(PersistedMessage::class)->message, $context->operation() === 'message.delete');
    }

    public function projectMessage(MessageView $message): void
    {
        $this->projector->project($message);
    }
}
