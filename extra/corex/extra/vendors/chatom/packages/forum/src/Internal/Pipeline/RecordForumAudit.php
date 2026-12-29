<?php

declare(strict_types=1);

namespace Chatom\Forum\Internal\Pipeline;

use Chatom\Audit\AuditIntents;
use Chatom\Audit\Data\AuditId;
use Chatom\Audit\Data\AuditIntent;
use Chatom\Forum\Internal\Pipeline\Facts\ForumAuditEntry;
use Chatom\Operations\Pipeline\OperationContext;
use Chatom\Operations\Pipeline\Stage;
use Chatom\Spaces\Contracts\TenantContext;
use DateTimeImmutable;
use Packman\Attributes\Internal;

/** Record: sanitized intent commits with accept-answer, hide-post and restore-post. Flags use the event subscriber. */
#[Internal]
final readonly class RecordForumAudit implements Stage
{
    public function __construct(private AuditIntents $recorder, private TenantContext $tenants) {}

    public function handle(OperationContext $context): void
    {
        if (! $context->has(ForumAuditEntry::class)) {
            return;
        }

        $entry = $context->get(ForumAuditEntry::class);
        $this->recorder->record(new AuditIntent(
            id: AuditId::derive($this->tenants->current(), $context->space(), $context->operationId(), $entry->action->value.':0'),
            space: $context->space(),
            action: $entry->action,
            actor: $context->actor(),
            target: $entry->target,
            outcome: 'created',
            occurredAt: new DateTimeImmutable,
            correlationId: $context->operationId(),
        ));
    }
}
