<?php

declare(strict_types=1);

namespace Flex\Webhooks\Internal;

use DateTimeImmutable;
use DateTimeInterface;
use Flex\Foundation\Context\Contracts\CurrentWorkScope;
use Flex\Foundation\Data\Data\DataScope;
use Flex\Foundation\Data\Laravel\JsonDocuments;
use Flex\Foundation\Invocation\Contracts\OperationHandler;
use Flex\Foundation\Invocation\Contracts\RequestContext;
use Flex\Kernel\Support\TypedValue;
use Flex\Operations\Definition\Data\Operation;
use Flex\Operations\Definition\Enums\OperationMode;
use Flex\Operations\Errors\Enums\OperationsErrorCode;
use Flex\Operations\Errors\Exceptions\ApiError;
use Flex\Operations\Idempotency\Enums\IdempotencyRequirement;
use Flex\Operations\Pagination\Contracts\CursorCodec;
use Flex\Operations\Pagination\Contracts\OrderingRegistry;
use Flex\Operations\Pagination\Laravel\CursorPageBuilder;
use Flex\Operations\Pagination\Laravel\OrderingFactory;
use Flex\Operations\Validation\Laravel\JsonCanonical;
use Illuminate\Database\Connection;
use Illuminate\Database\Query\Builder;
use InvalidArgumentException;
use Packman\Attributes\Internal;
use Packman\Errors\Enums\ErrorCategory;

/** @internal Public-safe tenant webhook management and history projection. */
#[Internal]
final readonly class WebhookManagement
{
    private const string DeliveryOrdering = 'webhook-deliveries.created.v1';

    private const array DeliveryFields = [
        'attempt', 'body_hash', 'created_at', 'event_id', 'finished_at', 'id', 'last_error',
        'major', 'replay_count', 'status', 'subscription_id', 'topic', 'topic_version',
    ];

    public function __construct(
        private Connection $connection,
        private CurrentWorkScope $contexts,
        private CursorCodec $cursors,
    ) {}

    /** @return list<array<string, mixed>> */
    public function subscriptions(DataScope $scope): array
    {
        $this->assertScope($scope);

        $rows = $this->connection->table('sys_api_webhook_subscriptions')
            ->where(WebhookDeliveryScope::logical($scope))
            ->where('major', 'v2')->oldest()
            ->orderBy('id')
            ->get()
            ->map(fn (object $row): array => $this->subscriptionRow($row))
            ->values()
            ->all();

        return array_values($rows);
    }

    /**
     * @param  array{status?: string, subscription_id?: string}  $filters
     * @return array{items: list<array<string, mixed>>, next: string|null}
     */
    public function deliveries(
        DataScope $scope,
        string $clientId,
        array $filters = [],
        ?string $cursor = null,
        int $limit = 50,
    ): array {
        $this->assertScope($scope);
        $this->assertClient($clientId);
        $this->assertDeliveryFilters($filters);

        if ($limit < 1 || $limit > 100) {
            throw new ApiError(errorCode: OperationsErrorCode::ValidationFailed, status: 422, message: 'Webhook history limit must be between 1 and 100.', category: ErrorCategory::Validation);
        }

        $cursorFilters = ['client_id' => $clientId, ...$filters];
        $registry = self::deliveryOrdering();
        $query = $this->scopedDeliveries($scope);

        if (isset($filters['status'])) {
            $query->where('status', $filters['status']);
        }

        if (isset($filters['subscription_id'])) {
            $query->where('subscription_id', $filters['subscription_id']);
        }

        if ($cursor !== null) {
            $position = $this->cursors->decode(
                cursor: $cursor,
                registry: $registry,
                accountId: $scope->accountId,
                workspaceId: $scope->workspaceId,
                apiMajor: 'v2',
                operationId: 'webhook-deliveries.list',
                filters: $cursorFilters,
                fields: self::DeliveryFields,
                orderingId: self::DeliveryOrdering,
            );
            [$createdAt, $id] = $position->values;
            $query->where(static function (Builder $query) use ($createdAt, $id): void {
                $query->where('created_at', '>', new DateTimeImmutable((string) $createdAt))
                    ->orWhere(static function (Builder $query) use ($createdAt, $id): void {
                        $query->where('created_at', new DateTimeImmutable((string) $createdAt))
                            ->where('id', '>', (string) $id);
                    });
            });
        }

        $rows = $query->oldest()->orderBy('id')->limit($limit + 1)->get();
        $hasMore = $rows->count() > $limit;
        $pageRows = $rows->take($limit)->values();
        $items = $pageRows->map(fn (object $row): array => $this->deliveryRow($row))->all();
        $last = $hasMore ? $pageRows->last() : null;
        $page = CursorPageBuilder::assemble(
            items: array_values($items),
            nextValues: $last === null ? null : [$this->instant(TypedValue::field(row: $last, name: 'created_at'))->format('Y-m-d\TH:i:s.uP'), TypedValue::text(TypedValue::field(row: $last, name: 'id'), strictString: true)],
            codec: $this->cursors,
            registry: $registry,
            accountId: $scope->accountId,
            workspaceId: $scope->workspaceId,
            apiMajor: 'v2',
            operationId: 'webhook-deliveries.list',
            filters: $cursorFilters,
            fields: self::DeliveryFields,
            orderingId: self::DeliveryOrdering,
        );

        return ['items' => JsonDocuments::maps($page->items), 'next' => $page->next];
    }

    /** @return array<string, mixed>|null */
    public function delivery(DataScope $scope, string $id): ?array
    {
        $this->assertScope($scope);
        $row = $this->scopedDeliveries($scope)->where('id', $id)->first();

        return $row === null ? null : $this->deliveryRow($row);
    }

    /** @return list<array<string, mixed>> */
    public function attempts(DataScope $scope, string $id): array
    {
        if ($this->delivery(scope: $scope, id: $id) === null) {
            throw new ApiError(errorCode: OperationsErrorCode::ResourceNotFound, status: 404, message: 'Webhook delivery does not exist.', category: ErrorCategory::NotFound);
        }

        $rows = $this->connection->table('sys_api_webhook_attempts')
            ->where('delivery_id', $id)
            ->orderBy('attempt')
            ->get()
            ->map(fn (object $row): array => [
                'attempt' => TypedValue::integer(TypedValue::field(row: $row, name: 'attempt')),
                'duration_ms' => TypedValue::field(row: $row, name: 'duration_ms') === null ? null : TypedValue::integer(TypedValue::field(row: $row, name: 'duration_ms')),
                'error_code' => TypedValue::field(row: $row, name: 'error_code') === null ? null : TypedValue::text(TypedValue::field(row: $row, name: 'error_code'), strictString: true),
                'finished_at' => TypedValue::field(row: $row, name: 'finished_at') === null ? null : $this->instant(TypedValue::field(row: $row, name: 'finished_at'))->format('Y-m-d\TH:i:s.uP'),
                'http_status' => TypedValue::field(row: $row, name: 'http_status') === null ? null : TypedValue::integer(TypedValue::field(row: $row, name: 'http_status')),
                'outcome' => TypedValue::text(TypedValue::field(row: $row, name: 'outcome'), strictString: true),
                'started_at' => $this->instant(TypedValue::field(row: $row, name: 'started_at'))->format('Y-m-d\TH:i:s.uP'),
            ])
            ->values()
            ->all();

        return array_values($rows);
    }

    public static function deliveryOrdering(): OrderingRegistry
    {
        return OrderingFactory::fromOperations([new Operation(
            module: 'flexcms/operations',
            id: 'webhook-deliveries.list',
            version: 'v2',
            method: 'GET',
            path: '/webhook-deliveries',
            ability: 'webhooks.manage',
            handler: WebhookCursorOperationHandler::class,
            requestSchema: JsonDocuments::capture([]),
            responseSchema: JsonDocuments::capture([]),
            inputRules: [],
            successStatus: 200,
            mode: OperationMode::Query,
            requiredScopes: ['webhooks.manage'],
            idempotency: IdempotencyRequirement::Forbidden,
            pagination: JsonDocuments::nullable([
                'ordering' => self::DeliveryOrdering,
                'direction' => 'asc',
                'fields' => ['created_at', 'id'],
                'types' => ['string', 'string'],
                'unique' => 'id',
            ]),
        )]);
    }

    private function scopedDeliveries(DataScope $scope): Builder
    {
        return WebhookDeliveryScope::constrain(
            query: $this->connection->table('sys_api_webhook_deliveries')->where('major', 'v2'), scope: $scope,
        );
    }

    private function assertScope(DataScope $scope): void
    {
        $this->contexts->assert(scope: $scope, connection: $this->connection);
    }

    private function assertClient(string $clientId): void
    {
        if ($clientId === '' || strlen($clientId) > 128 || preg_match('/[\x00-\x1f\x7f]/', $clientId) === 1) {
            throw new InvalidArgumentException('Webhook client identity is invalid.');
        }
    }

    /** @param array<string, mixed> $filters */
    private function assertDeliveryFilters(array $filters): void
    {
        if (array_diff(array_keys($filters), ['status', 'subscription_id']) !== []) {
            throw new ApiError(errorCode: OperationsErrorCode::ValidationFailed, status: 422, message: 'Webhook history filter is not declared.', category: ErrorCategory::Validation);
        }

        if (isset($filters['status']) && (! is_string($filters['status'])
            || ! in_array($filters['status'], ['pending', 'claimed', 'sending', 'retry', 'succeeded', 'dead', 'unknown', 'quarantined'], true))) {
            throw new ApiError(errorCode: OperationsErrorCode::ValidationFailed, status: 422, message: 'Webhook status filter is invalid.', category: ErrorCategory::Validation);
        }

        if (isset($filters['subscription_id']) && (! is_string($filters['subscription_id']) || $filters['subscription_id'] === '')) {
            throw new ApiError(errorCode: OperationsErrorCode::ValidationFailed, status: 422, message: 'Webhook subscription filter is invalid.', category: ErrorCategory::Validation);
        }
    }

    /** @return array<string, mixed> */
    private function subscriptionRow(object $row): array
    {
        $refs = JsonCanonical::decode(TypedValue::text(TypedValue::field(row: $row, name: 'key_refs'), strictString: true));

        return [
            'created_at' => $this->instant(TypedValue::field(row: $row, name: 'created_at'))->format('Y-m-d\TH:i:s.uP'),
            'endpoint' => $this->safeEndpoint(TypedValue::text(TypedValue::field(row: $row, name: 'endpoint_url'), strictString: true)),
            'id' => TypedValue::text(TypedValue::field(row: $row, name: 'id'), strictString: true),
            'key_ref_count' => is_array($refs) ? count($refs) : 0,
            'major' => TypedValue::text(TypedValue::field(row: $row, name: 'major'), strictString: true),
            'max_pii_class' => TypedValue::text(TypedValue::field(row: $row, name: 'max_pii_class'), strictString: true),
            'revision' => TypedValue::integer(TypedValue::field(row: $row, name: 'revision')),
            'status' => TypedValue::text(TypedValue::field(row: $row, name: 'status'), strictString: true),
            'topic' => TypedValue::text(TypedValue::field(row: $row, name: 'topic'), strictString: true),
            'topic_version' => TypedValue::integer(TypedValue::field(row: $row, name: 'topic_version')),
            'updated_at' => $this->instant(TypedValue::field(row: $row, name: 'updated_at'))->format('Y-m-d\TH:i:s.uP'),
        ];
    }

    /** @return array<string, mixed> */
    private function deliveryRow(object $row): array
    {
        return [
            'attempt' => TypedValue::integer(TypedValue::field(row: $row, name: 'attempt')),
            'body_hash' => TypedValue::text(TypedValue::field(row: $row, name: 'body_hash'), strictString: true),
            'created_at' => $this->instant(TypedValue::field(row: $row, name: 'created_at'))->format('Y-m-d\TH:i:s.uP'),
            'event_id' => TypedValue::text(TypedValue::field(row: $row, name: 'event_id'), strictString: true),
            'finished_at' => TypedValue::field(row: $row, name: 'finished_at') === null ? null : $this->instant(TypedValue::field(row: $row, name: 'finished_at'))->format('Y-m-d\TH:i:s.uP'),
            'id' => TypedValue::text(TypedValue::field(row: $row, name: 'id'), strictString: true),
            'last_error' => TypedValue::field(row: $row, name: 'last_error') === null ? null : TypedValue::text(TypedValue::field(row: $row, name: 'last_error'), strictString: true),
            'major' => TypedValue::text(TypedValue::field(row: $row, name: 'major'), strictString: true),
            'replay_count' => TypedValue::integer(TypedValue::field(row: $row, name: 'replay_count')),
            'status' => TypedValue::text(TypedValue::field(row: $row, name: 'status'), strictString: true),
            'subscription_id' => TypedValue::text(TypedValue::field(row: $row, name: 'subscription_id'), strictString: true),
            'topic' => TypedValue::text(TypedValue::field(row: $row, name: 'topic'), strictString: true),
            'topic_version' => TypedValue::integer(TypedValue::field(row: $row, name: 'topic_version')),
        ];
    }

    private function safeEndpoint(string $url): string
    {
        $parts = parse_url($url);

        if (! is_array($parts) || ! isset($parts['scheme'], $parts['host'])) {
            return 'redacted';
        }

        return $parts['scheme'].'://'.$parts['host']
            .(isset($parts['port']) ? ':'.$parts['port'] : '')
            .($parts['path'] ?? '');
    }

    private function instant(mixed $value): DateTimeImmutable
    {
        if ($value instanceof DateTimeImmutable) {
            return $value;
        }

        if ($value instanceof DateTimeInterface) {
            return DateTimeImmutable::createFromInterface($value);
        }

        return new DateTimeImmutable(TypedValue::text($value, strictString: true));
    }
}

/** @internal Metadata-only handler class for the shared cursor registry. */
#[Internal]
final class WebhookCursorOperationHandler implements OperationHandler
{
    public function handle(RequestContext $context, array $input, array $parameters): array
    {
        return [];
    }
}
