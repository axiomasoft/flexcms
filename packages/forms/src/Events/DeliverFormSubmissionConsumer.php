<?php

declare(strict_types=1);

namespace Flex\Forms\Events;

use Flex\Forms\Data\FormDefinition;
use Flex\Forms\FormsRepository;
use Flex\Foundation\Context\Contracts\DataScopeFactory;
use Flex\Foundation\Context\Contracts\StaffPrincipalLookup;
use Flex\Foundation\Context\Contracts\TenantContextResolver;
use Flex\Foundation\Context\Contracts\WorkScopeRunner;
use Flex\Foundation\Context\Data\AccountRef;
use Flex\Foundation\Context\Data\TenantContext;
use Flex\Foundation\Context\Data\WorkspaceRef;
use Flex\Foundation\Context\ExecutionContext;
use Flex\Foundation\Context\Laravel\WorkAuthentication;
use Flex\Foundation\Data\Data\JsonDocument;
use Flex\Notifications\Delivery\Data\RecipientReference;
use Flex\Notifications\Inbox\Contracts\NotificationCenter;
use Flex\Notifications\Inbox\Data\EntityReference;
use Flex\Notifications\Inbox\Data\NotificationContext;
use Flex\Notifications\Inbox\Data\NotificationInput;
use Illuminate\Contracts\Auth\Authenticatable;

/**
 * Outbox consumer delivering form staff notifications strictly after the submission
 * transaction commits, idempotently per submission. Webhook fan-out is owned by
 * `core/webhooks` (`WebhookOutboxConsumer` + `WebhookFanout`) using
 * `Flex\Forms\Webhooks\FormSubmissionWebhookProjector`.
 */
final readonly class DeliverFormSubmissionConsumer
{
    public const string CONSUMER_NAME = 'flexcms/forms:deliver_submission';

    public function __construct(
        private FormsRepository $forms,
        private ?NotificationCenter $notifications = null,
        private ?TenantContextResolver $tenantResolver = null,
        private ?DataScopeFactory $scopeFactory = null,
        private ?WorkScopeRunner $workScopeRunner = null,
        private ?WorkAuthentication $workAuth = null,
        private ?StaffPrincipalLookup $staffLookup = null,
    ) {}

    public function handle(ExecutionContext $context, SubmissionReceived $event): void
    {
        if ($event->restoreEpoch !== null && ! hash_equals($context->restoreEpoch, $event->restoreEpoch)) {
            return;
        }

        $form = $this->forms->findFormByHandle($context, $event->formHandle);
        if (! $form instanceof FormDefinition || $form->id !== $event->formId) {
            return;
        }

        $this->deliverNotifications($context, $form, $event->submissionId, $event->actorKind, $event->actorId);
    }

    private function deliverNotifications(
        ExecutionContext $context,
        FormDefinition $form,
        string $submissionId,
        string $actorKind,
        string $actorId,
    ): void {
        if (! $this->notifications instanceof NotificationCenter) {
            return;
        }

        $recipients = $form->notifyConfig['recipients'] ?? null;
        if (! is_array($recipients) || $recipients === []) {
            return;
        }

        $tenant = new TenantContext(
            account: new AccountRef($context->tenantId, $context->tenantId, 'active', [], []),
            workspace: $context->scope->scopeId !== ''
                ? new WorkspaceRef($context->scope->scopeId, $context->scope->scopeId, 'site', '/'.$context->scope->scopeId, null)
                : null,
            boxed: true,
        );
        $notifContext = new NotificationContext(
            tenant: $tenant,
            actorKind: $actorKind,
            actorId: $actorId,
        );

        foreach ($recipients as $recipient) {
            if (! is_array($recipient)) {
                continue;
            }
            $kind = is_string($recipient['kind'] ?? null) ? $recipient['kind'] : 'user';
            $id = is_string($recipient['id'] ?? null) ? $recipient['id'] : '';
            if ($id === '') {
                continue;
            }

            $channels = is_array($form->notifyConfig['channels'] ?? null)
                ? array_values(array_filter($form->notifyConfig['channels'], is_string(...)))
                : ['in_app'];

            $input = new NotificationInput(
                requestKey: 'forms.'.$submissionId.'.'.$id,
                eventType: 'forms.submission.received',
                recipient: new RecipientReference($kind, $id),
                templateKey: 'forms.submission_received',
                payload: new JsonDocument(json_encode([
                    'formHandle' => $form->handle,
                    'submissionId' => $submissionId,
                ], JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR)),
                related: new EntityReference('frm.submission', $submissionId),
                channels: $channels !== [] ? $channels : ['in_app'],
                source: 'forms.submit',
            );

            if (
                $this->tenantResolver instanceof TenantContextResolver
                && $this->scopeFactory instanceof DataScopeFactory
                && $this->workScopeRunner instanceof WorkScopeRunner
                && $this->workAuth instanceof WorkAuthentication
                && $this->staffLookup instanceof StaffPrincipalLookup
            ) {
                $principal = $this->staffLookup->findActiveById($context->installationId, $id);
                if (! $principal instanceof Authenticatable) {
                    continue;
                }
                $notifications = $this->notifications;
                $tenantResolver = $this->tenantResolver;
                $scopeFactory = $this->scopeFactory;
                $workScopeRunner = $this->workScopeRunner;
                $this->workAuth->run($principal, static function () use ($notifications, $tenantResolver, $scopeFactory, $workScopeRunner, $principal, $input): void {
                    $resolvedTenant = $tenantResolver->current();
                    $dataScope = $scopeFactory->forCurrentPrincipal($resolvedTenant);
                    $scopedContext = new NotificationContext(
                        tenant: $resolvedTenant,
                        actorKind: $principal->principalType()->value,
                        actorId: $principal->principalId(),
                    );
                    $workScopeRunner->run($dataScope, static function () use ($notifications, $scopedContext, $input): void {
                        $notifications->notify($scopedContext, $input);
                    });
                });

                continue;
            }

            $this->notifications->notify($notifContext, $input);
        }
    }
}
