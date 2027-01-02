<?php

declare(strict_types=1);

namespace Flex\Forms\Events;

use DateTimeImmutable;
use DateTimeZone;
use Flex\Forms\Data\FormDefinition;
use Flex\Forms\Exceptions\FormException;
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
use Flex\Foundation\Messaging\Contracts\OutboxEventConsumer;
use Flex\Notifications\Delivery\Data\RecipientReference;
use Flex\Notifications\Inbox\Contracts\NotificationCenter;
use Flex\Notifications\Inbox\Data\EntityReference;
use Flex\Notifications\Inbox\Data\NotificationContext;
use Flex\Notifications\Inbox\Data\NotificationInput;
use Flex\Outbox\Classic\ClassicOutboxEvent;
use Flex\Webhooks\Contracts\WebhookHttpTransport;
use Flex\Webhooks\Contracts\WebhookSigner;
use Flex\Webhooks\Data\ValidatedWebhookRequest;
use Flex\Webhooks\Data\WebhookDestination;
use Flex\Webhooks\Enums\WebhookFailureReason;
use Illuminate\Contracts\Auth\Authenticatable;

/**
 * Outbox consumer delivering form notifications and HMAC-signed webhooks
 * strictly after the submission transaction commits, idempotently per submission.
 * Gracefully skips notification or webhook delivery when the optional package is absent.
 */
final readonly class DeliverFormSubmissionConsumer implements OutboxEventConsumer
{
    public const string CONSUMER_NAME = 'flexcms/forms:deliver_submission';

    public function __construct(
        private FormsRepository $forms,
        private ?NotificationCenter $notifications = null,
        private ?WebhookSigner $webhookSigner = null,
        private ?WebhookHttpTransport $webhookTransport = null,
        private ?TenantContextResolver $tenantResolver = null,
        private ?DataScopeFactory $scopeFactory = null,
        private ?WorkScopeRunner $workScopeRunner = null,
        private ?WorkAuthentication $workAuth = null,
        private ?StaffPrincipalLookup $staffLookup = null,
    ) {}

    public function consume(ExecutionContext $context, ClassicOutboxEvent $event): void
    {
        $payload = $event->payload;
        $installationId = is_string($payload['installationId'] ?? null) ? $payload['installationId'] : '';
        $siteId = is_string($payload['siteId'] ?? null) ? $payload['siteId'] : '';
        $formHandle = is_string($payload['formHandle'] ?? null) ? $payload['formHandle'] : '';
        $submissionId = is_string($payload['submissionId'] ?? null) ? $payload['submissionId'] : '';

        if ($formHandle === '' || $submissionId === '') {
            return;
        }
        if ($installationId !== $context->installationId || $siteId !== $context->scope->scopeId) {
            return;
        }

        $form = $this->forms->findFormByHandle($context, $formHandle);
        if (! $form instanceof FormDefinition) {
            return;
        }

        $actorKind = is_string($payload['actorKind'] ?? null) && $payload['actorKind'] !== ''
            ? $payload['actorKind']
            : 'guest';
        $actorId = is_string($payload['actorId'] ?? null) && $payload['actorId'] !== ''
            ? $payload['actorId']
            : 'guest';
        $submittedAtRaw = is_string($payload['submittedAt'] ?? null) && $payload['submittedAt'] !== ''
            ? $payload['submittedAt']
            : $event->createdAtRaw;
        $submittedAt = new DateTimeImmutable($submittedAtRaw);

        $this->deliverNotifications($context, $form, $submissionId, $actorKind, $actorId);
        $this->deliverWebhook($context, $form, $submissionId, $submittedAt);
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

    private function deliverWebhook(
        ExecutionContext $context,
        FormDefinition $form,
        string $submissionId,
        DateTimeImmutable $submittedAt,
    ): void {
        if ($form->webhookEvent === null || $form->webhookEvent === '') {
            return;
        }
        if (! $this->webhookSigner instanceof WebhookSigner || ! $this->webhookTransport instanceof WebhookHttpTransport) {
            return;
        }

        $webhookCfg = $form->notifyConfig['webhook'] ?? null;
        if (! is_array($webhookCfg)) {
            return;
        }
        $url = is_string($webhookCfg['url'] ?? null) ? $webhookCfg['url'] : '';
        $secretRefsRaw = $webhookCfg['secretRefs'] ?? null;
        $secretRefs = is_array($secretRefsRaw)
            ? array_values(array_filter($secretRefsRaw, is_string(...)))
            : [];

        if ($url === '' || $secretRefs === []) {
            return;
        }

        $rawBody = json_encode([
            'event' => $form->webhookEvent,
            'installationId' => $context->installationId,
            'siteId' => $context->scope->scopeId,
            'formId' => $form->id,
            'formHandle' => $form->handle,
            'submissionId' => $submissionId,
            'submittedAt' => $submittedAt->setTimezone(new DateTimeZone('UTC'))->format(DATE_ATOM),
        ], JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR);

        $deliveryId = 'wh_'.$submissionId;
        $signed = $this->webhookSigner->sign($deliveryId, $submittedAt->getTimestamp(), $rawBody, $secretRefs);
        $destination = WebhookDestination::fromUrl($url);
        $canonicalUrl = "https://{$destination->host}{$destination->path}";
        $effectKey = hash('sha256', $deliveryId.':'.$rawBody);

        $address = $this->resolveSafeWebhookAddress($destination->host, $webhookCfg['address'] ?? null);
        if ($address === null) {
            throw new FormException('webhook_address_unresolvable', 502, "Webhook destination '{$destination->host}' could not be resolved to a safe public IP.");
        }

        $request = new ValidatedWebhookRequest(
            canonicalHost: $destination->host,
            url: $canonicalUrl,
            address: $address,
            body: $rawBody,
            signatureHeaders: $signed->toArray(),
            effectKey: $effectKey,
        );

        // The transport reports a refusal as a result. Without an exception the outbox would record a delivery.
        $result = $this->webhookTransport->send($request);
        $failure = $result->errorCode ?? WebhookFailureReason::fromHttpStatus($result->status ?? 0);
        if ($failure instanceof WebhookFailureReason || $result->status === null || $result->status < 200) {
            throw new FormException('webhook_delivery_failed', 502, 'Webhook was not accepted: '.($failure->value ?? 'no_final_response').'.');
        }
    }

    private function resolveSafeWebhookAddress(string $host, mixed $configuredAddress): ?string
    {
        if (is_string($configuredAddress) && filter_var($configuredAddress, FILTER_VALIDATE_IP, FILTER_FLAG_NO_PRIV_RANGE | FILTER_FLAG_NO_RES_RANGE) !== false) {
            return $configuredAddress;
        }

        $records = @dns_get_record($host, DNS_A | DNS_AAAA);
        if (is_array($records) && $records !== []) {
            $firstPublicIp = null;
            foreach ($records as $record) {
                $candidate = $record['ip'] ?? $record['ipv6'] ?? null;
                if (! is_string($candidate) || $candidate === '') {
                    continue;
                }
                if (filter_var($candidate, FILTER_VALIDATE_IP, FILTER_FLAG_NO_PRIV_RANGE | FILTER_FLAG_NO_RES_RANGE) === false) {
                    return null;
                }
                $firstPublicIp ??= $candidate;
            }
            if ($firstPublicIp !== null) {
                return $firstPublicIp;
            }
        }

        $resolved = gethostbyname($host);
        if ($resolved !== $host && filter_var($resolved, FILTER_VALIDATE_IP, FILTER_FLAG_NO_PRIV_RANGE | FILTER_FLAG_NO_RES_RANGE) !== false) {
            return $resolved;
        }

        return null;
    }
}
