<?php

declare(strict_types=1);

namespace FlexCMS\Outbox\Schema;

use FlexCMS\Outbox\Intent\CustodyStateMap;
use InvalidArgumentException;

/**
 * Product-neutral schema configuration for the transactional outbox DDL builders (S17-3, S17-6).
 */
final readonly class OutboxSchemaConfig
{
    public const string IDENTIFIER_PATTERN = '/\A[a-z_][a-z0-9_]{0,62}\z/';

    public const string SCOPE_TYPE_PATTERN = '/\A[a-z][a-z0-9_]{0,62}\z/';

    /** @var list<string> */
    private const array RESERVED_EVENT_COLUMNS = [
        'event_id',
        'event_type',
        'schema_version',
        'occurred_at',
        'producer_cell',
        'routing_scope',
        'account_id',
        'origin_scope_type',
        'origin_scope_id',
        'actor_type',
        'actor_id',
        'active_role_id',
        'stream_key',
        'stream_seq',
        'revision',
        'payload_jcs',
        'payload_digest',
        'traceparent',
        'causation_id',
        'correlation_id',
        'headers_json',
        'tx_id',
        'created_at',
        'published_at',
        'delivery_id',
        'delivery_created_at',
        'event_created_at',
        'attempts',
        'out_of_order_deferrals',
        'lease_token',
        'lease_expires_at',
        'last_acked_seq',
        'min_other_active_seq',
    ];

    /** @var non-empty-list<string> */
    public array $allowedOriginScopeTypes;

    /**
     * @param  non-empty-list<string>  $allowedOriginScopeTypes
     */
    public function __construct(
        public string $schema = 'integration',
        public string $scopeColumn = 'scope_id',
        array $allowedOriginScopeTypes = ['control_plane', 'account', 'scope', 'entity'],
        public CustodyStateMap $custodyStates = new CustodyStateMap,
        public int $maxAttempts = 12,
    ) {
        self::assertIdentifier($this->schema, 'schema');
        self::assertIdentifier($this->scopeColumn, 'scopeColumn');

        if (in_array($this->scopeColumn, self::RESERVED_EVENT_COLUMNS, true)) {
            throw new InvalidArgumentException(sprintf('scopeColumn "%s" collides with a reserved outbox column.', $this->scopeColumn));
        }

        if ($this->maxAttempts < 1) {
            throw new InvalidArgumentException('OutboxSchemaConfig::$maxAttempts must be >= 1.');
        }

        $unique = array_values(array_unique($allowedOriginScopeTypes));
        foreach ($unique as $scopeType) {
            if (preg_match(self::SCOPE_TYPE_PATTERN, $scopeType) !== 1) {
                throw new InvalidArgumentException(sprintf('Invalid origin_scope_type "%s".', $scopeType));
            }
        }

        $this->allowedOriginScopeTypes = $unique;
    }

    public function quotedSchema(): string
    {
        return self::quoteIdentifier($this->schema);
    }

    public function quotedScopeColumn(): string
    {
        return self::quoteIdentifier($this->scopeColumn);
    }

    public static function assertIdentifier(string $value, string $label): void
    {
        if (preg_match(self::IDENTIFIER_PATTERN, $value) !== 1) {
            throw new InvalidArgumentException(sprintf('Invalid PostgreSQL identifier for %s: "%s".', $label, $value));
        }
    }

    public static function quoteIdentifier(string $identifier): string
    {
        self::assertIdentifier($identifier, 'identifier');

        return '"'.$identifier.'"';
    }
}
