<?php

declare(strict_types=1);

namespace Chatom\Audit\Internal;

use Chatom\Actors\Contracts\ActorDirectory;
use Chatom\Audit\AuditIntents;
use Chatom\Audit\Data\AuditId;
use Chatom\Audit\Data\AuditIntent;
use Chatom\Audit\Enums\AuditAction;
use Chatom\Channels\Internal\Data\ChannelTransitionInput;
use Chatom\Channels\Internal\Data\ChannelTransitionResult;
use Chatom\Members\Internal\Data\MembershipInput;
use Chatom\Members\Internal\Data\MembershipTransitionResult;
use Chatom\Operations\Internal\Pipeline\Facts\TransitionOutcome;
use Chatom\Operations\Pipeline\OperationContext;
use Chatom\Spaces\Contracts\TenantContext;
use DateTimeImmutable;
use Packman\Attributes\Internal;

/** Runs in core Record on every public and compatibility channel/membership mutation path. */
#[Internal]
final readonly class RecordOperationAudit
{
    public function __construct(private AuditIntents $audits, private TenantContext $tenants, private ActorDirectory $actors) {}

    public function record(OperationContext $context): void
    {
        if (! $this->audits->enabled() || ! in_array($context->operation(), ['member.remove', 'member.change-role', 'channel.delete'], true)
            || ! $context->has(TransitionOutcome::class)) {
            return;
        }
        $command = $context->command();
        $result = $context->get(TransitionOutcome::class)->result;

        if ($command instanceof MembershipInput && $result instanceof MembershipTransitionResult) {
            $action = $context->operation() === 'member.change-role' ? AuditAction::Role : AuditAction::Remove;
            $target = ['channel_id' => $command->channelId, 'member_id' => $this->actors->refOf($command->member)->id,
                ...($action === AuditAction::Role ? ['role' => $command->role?->value, 'previous_role' => $result->previousRole?->value] : ['action' => 'remove'])];
        } elseif ($command instanceof ChannelTransitionInput && $result instanceof ChannelTransitionResult) {
            $action = AuditAction::Remove;
            $target = ['channel_id' => $command->channelId, 'action' => 'delete'];
        } else {
            return;
        }
        $this->audits->record(new AuditIntent(
            AuditId::derive($this->tenants->current(), $context->space(), $context->operationId(), $action->value.':0'),
            $context->space(), $action, $context->actor(), $target, $result->code->value,
            new DateTimeImmutable, $context->operationId(),
        ));
    }
}
