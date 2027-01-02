<?php

declare(strict_types=1);

namespace Flex\Webhooks\Laravel;

use DateTimeImmutable;
use Flex\Foundation\Context\Contracts\DataScopeFactory;
use Flex\Foundation\Context\Contracts\WorkScopeRunner;
use Flex\Foundation\Data\Data\DataScope;
use Flex\Foundation\Data\Laravel\JsonDocuments;
use Flex\Foundation\Invocation\Attributes\Input;
use Flex\Foundation\Invocation\Contracts\RequestContext;
use Flex\Operations\Authorization\Contracts\OperationResourceAuthorizer;
use Flex\Operations\Errors\Enums\OperationsErrorCode;
use Flex\Operations\Errors\Exceptions\ApiError;
use Flex\Operations\Idempotency\Data\StoredOperationOutcome;
use Flex\Operations\Invocation\Contracts\ClientRequestContext;
use Flex\Operations\Invocation\Data\OperationInvocation;
use Flex\Webhooks\Contracts\WebhookSubscriptionStore;
use Flex\Webhooks\Data\WebhookSubscription;
use Flex\Webhooks\Data\WebhookTopic;
use Flex\Webhooks\Internal\WebhookManagement;
use Flex\Webhooks\Internal\WebhookReplay;
use Flex\Webhooks\Internal\WebhookTopicCatalogue;
use Illuminate\Contracts\Auth\Access\Gate;
use Illuminate\Support\Str;
use InvalidArgumentException;
use Packman\Attributes\Internal;
use Psr\Clock\ClockInterface;

#[Internal]
final readonly class WebhookOperation implements OperationResourceAuthorizer
{
    public function __construct(
        private DataScopeFactory $scopes,
        private WorkScopeRunner $runner,
        private WebhookSubscriptionStore $subscriptions,
        private WebhookManagement $management,
        private WebhookReplay $replay,
        private WebhookTopicCatalogue $topics,
        private Gate $gate,
        private ClockInterface $clock,
    ) {}

    /**
     * @param  list<string>  $key_refs
     * @return array<string, mixed>
     */
    public function handle(
        RequestContext $context,
        string $id = '',
        string $topic = '',
        int $topic_version = 0,
        string $endpoint_url = '',
        #[Input(schema: ['type' => 'array', 'items' => ['type' => 'string']])] array $key_refs = [],
        int $expected_revision = 0,
        ?string $status = null,
        ?string $subscription_id = null,
        ?string $cursor = null,
        int $limit = 50,
        string $from = '',
        string $to = '',
        int $max = 0,
        string $audit_reason = '',
    ): array {
        if (! $context instanceof ClientRequestContext) {
            throw new ApiError(errorCode: OperationsErrorCode::AccessDenied, status: 403, message: 'The invocation scope is not authorized.');
        }
        $scope = $this->scope($context);
        $operation = $context->metadata()->operationId;
        $client = $context->clientId();

        try {
            return $this->runner->run(scope: $scope, work: fn (): array => match ($operation) {
                'webhook-subscriptions.list' => ['items' => $this->management->subscriptions($scope)],
                'webhook-subscriptions.create' => $this->create(
                    scope: $scope,
                    context: $context,
                    topicName: $topic,
                    topicVersion: $topic_version,
                    endpointUrl: $endpoint_url,
                    keyRefs: $key_refs,
                ),
                'webhook-subscriptions.update' => $this->update(
                    scope: $scope,
                    context: $context,
                    id: $id,
                    expectedRevision: $expected_revision,
                    endpointUrl: $endpoint_url,
                    keyRefs: $key_refs,
                ),
                'webhook-subscriptions.disable' => $this->project($this->subscriptions->disable(
                    scope: $scope, id: $id, expectedRevision: $expected_revision,
                )),
                'webhook-deliveries.list' => $this->deliveries(
                    scope: $scope,
                    client: $client,
                    status: $status,
                    subscriptionId: $subscription_id,
                    cursor: $cursor,
                    limit: $limit,
                ),
                'webhook-deliveries.show' => $this->management->delivery(scope: $scope, id: $id)
                    ?? throw new ApiError(errorCode: OperationsErrorCode::ResourceNotFound, status: 404, message: 'Webhook delivery does not exist.'),
                'webhook-deliveries.attempts' => ['items' => $this->management->attempts(scope: $scope, id: $id)],
                'webhook-deliveries.replay' => $this->replay->one(scope: $scope, deliveryId: $id, explicit: true, auditReason: $audit_reason),
                'webhook-deliveries.range-replay' => $this->replay->range(scope: $scope, clientId: $client,
                    subscriptionId: $subscription_id ?? '', from: new DateTimeImmutable($from),
                    to: new DateTimeImmutable($to), max: $max,
                    cursor: ($cursor ?? '') === '' ? null : $cursor, auditReason: $audit_reason),
                default => throw new ApiError(errorCode: OperationsErrorCode::OperationNotFound, status: 404, message: 'Operation not found.'),
            });
        } catch (InvalidArgumentException) {
            throw new ApiError(errorCode: OperationsErrorCode::InvalidRequest, status: 422, message: 'Webhook input is invalid.');
        }
    }

    public function authorize(OperationInvocation $invocation, ?StoredOperationOutcome $outcome = null): void
    {
        $id = $invocation->operation->id;
        $context = $invocation->context;
        $scope = $this->scope($context);
        $target = $invocation->parameters['id'] ?? null;
        $input = JsonDocuments::map(value: $invocation->input);

        $this->runner->run(scope: $scope, work: function () use ($context, $scope, $id, $target, $input, $outcome): void {
            if ($id === 'webhook-subscriptions.create') {
                $topic = $this->topics->get(name: $this->text(input: $input, key: 'topic'), version: $this->integer(input: $input, key: 'topic_version'));
                $this->admitTopic(context: $context, scope: $scope, topic: $topic);
            } elseif ($id === 'webhook-subscriptions.update' || $id === 'webhook-subscriptions.disable') {
                $subscription = $this->subscriptions->find(scope: $scope, id: $target ?? '');

                if ($subscription === null || $subscription->major !== 'v2') {
                    throw $this->missing();
                }

                if ($id === 'webhook-subscriptions.update') {
                    $topic = $this->topics->get(name: $subscription->topic, version: $subscription->topicVersion);
                    $this->admitTopic(context: $context, scope: $scope, topic: $topic);
                }
            } elseif ($target !== null && $this->management->delivery(scope: $scope, id: $target) === null) {
                throw $this->missing();
            } elseif ($id === 'webhook-deliveries.range-replay' && $outcome?->kind === 'success') {
                $selected = JsonDocuments::optionalMap(value: $outcome->data)['selected'] ?? [];
                foreach (is_array($selected) ? $selected : [] as $delivery) {
                    if (! is_string($delivery) || $this->management->delivery(scope: $scope, id: $delivery) === null) {
                        throw $this->missing();
                    }
                }
            }
        });
    }

    private function scope(RequestContext $context): DataScope
    {
        $scope = $this->scopes->forCurrentPrincipal($context->tenant());
        $principal = $context->principal();

        if (! $context instanceof ClientRequestContext || $scope->principalId !== $principal->principalId()
            || $scope->principalKind !== $principal->principalType()->value
            || (str_starts_with($context->metadata()->operationId, 'webhook-subscriptions.') && $scope->workspaceId !== null)) {
            throw new ApiError(errorCode: OperationsErrorCode::AccessDenied, status: 403, message: 'The invocation scope is not authorized.');
        }

        return $scope;
    }

    private function admitTopic(RequestContext $context, DataScope $scope, WebhookTopic $topic): void
    {
        if ($topic->major !== 'v2') {
            throw $this->missing();
        }

        $sensitive = $this->gate->forUser($context->principal())->allows('flex.webhooks.subscribe-sensitive', [$scope, $topic]);
        $this->topics->admit(topic: $topic, sensitiveAbility: $sensitive, policyAllows: $sensitive);
    }

    private function missing(): ApiError
    {
        return new ApiError(errorCode: OperationsErrorCode::ResourceNotFound, status: 404, message: 'Webhook resource does not exist.');
    }

    /**
     * @param  list<string>  $keyRefs
     * @return array<string,mixed>
     */
    private function create(
        DataScope $scope,
        RequestContext $context,
        string $topicName,
        int $topicVersion,
        string $endpointUrl,
        array $keyRefs,
    ): array {
        $topic = $this->topics->get(name: $topicName, version: $topicVersion);

        if ($topic->major !== 'v2') {
            throw new ApiError(errorCode: OperationsErrorCode::UnknownMessageContract, status: 422, message: 'Webhook topic is unavailable.');
        }
        $sensitive = $this->gate->forUser($context->principal())->allows('flex.webhooks.subscribe-sensitive', [$scope, $topic]);
        $now = $this->clock->now();

        return $this->project($this->subscriptions->create(
            scope: $scope,
            subscription: new WebhookSubscription(id: (string) Str::uuid(), revision: 0, major: 'v2',
                topic: $topic->name, topicVersion: $topic->version, endpointUrl: $endpointUrl,
                status: 'active', maxPiiClass: $topic->piiClass, keyRefs: $keyRefs, createdAt: $now, updatedAt: $now),
            sensitiveAbility: $sensitive, policyAllows: $sensitive,
        ));
    }

    /**
     * @param  list<string>  $keyRefs
     * @return array<string,mixed>
     */
    private function update(
        DataScope $scope,
        RequestContext $context,
        string $id,
        int $expectedRevision,
        string $endpointUrl,
        array $keyRefs,
    ): array {
        $subscription = $this->subscriptions->find(scope: $scope, id: $id)
            ?? throw new ApiError(errorCode: OperationsErrorCode::ResourceNotFound, status: 404, message: 'Webhook subscription does not exist.');
        $topic = $this->topics->get(name: $subscription->topic, version: $subscription->topicVersion);
        $sensitive = $this->gate->forUser($context->principal())->allows('flex.webhooks.subscribe-sensitive', [$scope, $topic]);

        return $this->project($this->subscriptions->update(scope: $scope, id: $id,
            expectedRevision: $expectedRevision, endpointUrl: $endpointUrl,
            keyRefs: $keyRefs, sensitiveAbility: $sensitive, policyAllows: $sensitive));
    }

    /** @return array<string,mixed> */
    private function deliveries(
        DataScope $scope,
        string $client,
        ?string $status,
        ?string $subscriptionId,
        ?string $cursor,
        int $limit,
    ): array {
        $filters = [];

        if ($status !== null) {
            $filters['status'] = $status;
        }

        if ($subscriptionId !== null) {
            $filters['subscription_id'] = $subscriptionId;
        }

        return $this->management->deliveries(scope: $scope, clientId: $client, filters: $filters,
            cursor: $cursor, limit: $limit);
    }

    /** @return array<string,mixed> */
    private function project(WebhookSubscription $subscription): array
    {
        return ['id' => $subscription->id, 'revision' => $subscription->revision, 'topic' => $subscription->topic,
            'topic_version' => $subscription->topicVersion, 'status' => $subscription->status,
            'key_ref_count' => count($subscription->keyRefs)];
    }

    /** @param array<string,mixed> $input */
    private function text(array $input, string $key): string
    {
        $value = $input[$key] ?? null;

        return is_string($value) ? $value : '';
    }

    /** @param array<string,mixed> $input */
    private function integer(array $input, string $key): int
    {
        $value = $input[$key] ?? null;

        return is_numeric($value) ? (int) $value : 0;
    }
}
