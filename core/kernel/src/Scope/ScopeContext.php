<?php

declare(strict_types=1);

namespace FlexCMS\Kernel\Scope;

use InvalidArgumentException;

/**
 * Product-neutral transaction context carrying L1 binding identity, L2 active scope,
 * actor/role identity, validated search_path, and optional cell extension GUCs.
 */
final readonly class ScopeContext
{
    private const string PREFIX_PATTERN = '/\A[a-z][a-z0-9_]{0,31}\z/D';

    private const string EXTENSION_GUC_PATTERN = '/\A[a-z][a-z0-9_]{0,62}\.[a-z][a-z0-9_]{0,62}\z/D';

    private const string ROLE_SLUG_PATTERN = '/\A[a-z][a-z0-9_]{0,63}\z/D';

    private const string ARRAY_ELEMENT_PATTERN = '/\A[A-Za-z0-9_:-]{1,128}\z/D';

    public ScopeDescriptor $scopeDescriptor;

    /** @var list<string> */
    public array $visibleScopeIds;

    /** @var array<string, ?string> */
    public array $extensionGucs;

    /**
     * @param  array<array-key, mixed>  $visibleScopeIds  Values must be string scope identifiers.
     * @param  array<array-key, mixed>  $extensionGucs  GUC names must map to strings or null.
     */
    public function __construct(
        public string $gucPrefix,
        public string $accountId,
        public string $incarnation,
        public ?string $scopeId,
        public ScopeMode $scopeMode,
        array $visibleScopeIds,
        public ?string $actorId,
        public ?string $activeRoleId,
        public SchemaSearchPath $searchPath,
        array $extensionGucs = [],
        public ?string $activeRoleSlug = null,
        public string $scopeGucNoun = 'scope',
        ?ScopeDescriptor $scopeDescriptor = null,
        public ?TenantBindingExpectation $binding = null,
        public bool $verifyBinding = true,
        public ?int $statementTimeoutMs = null,
    ) {
        if (preg_match(self::PREFIX_PATTERN, $this->gucPrefix) !== 1) {
            throw new InvalidArgumentException(sprintf('Invalid GUC prefix "%s".', $this->gucPrefix));
        }

        if (preg_match(self::PREFIX_PATTERN, $this->scopeGucNoun) !== 1) {
            throw new InvalidArgumentException(sprintf('Invalid scope GUC noun "%s".', $this->scopeGucNoun));
        }

        $gucNames = $this->gucNames();
        if (count(array_unique($gucNames, SORT_STRING)) !== count($gucNames)) {
            throw new InvalidArgumentException(sprintf('Scope GUC noun "%s" generates duplicate GUC names.', $this->scopeGucNoun));
        }

        self::assertSafeNonEmpty($this->accountId, 'accountId');
        self::assertSafeNonEmpty($this->incarnation, 'incarnation');

        if ($this->scopeId !== null) {
            self::assertSafeNonEmpty($this->scopeId, 'scopeId');
        } elseif (! $this->scopeMode->isSystem() && ($scopeDescriptor === null || ! $scopeDescriptor->allowsNullableScope())) {
            throw new InvalidArgumentException('scopeId cannot be null unless scopeMode is system or ScopeDescriptor allows nullable scope.');
        }

        if ($this->actorId !== null) {
            self::assertSafeNonEmpty($this->actorId, 'actorId');
        }

        if ($this->activeRoleId !== null) {
            self::assertSafeNonEmpty($this->activeRoleId, 'activeRoleId');
        }

        if ($this->activeRoleSlug !== null) {
            if (preg_match(self::ROLE_SLUG_PATTERN, $this->activeRoleSlug) !== 1) {
                throw new InvalidArgumentException(sprintf('Invalid activeRoleSlug "%s".', $this->activeRoleSlug));
            }
            if ($this->activeRoleId === null) {
                throw new InvalidArgumentException('activeRoleSlug cannot be set when activeRoleId is null.');
            }
        }

        self::assertValidStatementTimeout($this->statementTimeoutMs);

        if ($this->binding !== null) {
            if (! $this->verifyBinding) {
                throw new InvalidArgumentException('verifyBinding cannot be disabled when a tenant binding expectation is configured.');
            }
            if ($this->binding->incarnation !== $this->incarnation) {
                throw new InvalidArgumentException('TenantBindingExpectation incarnation must match ScopeContext incarnation.');
            }
        }

        $this->scopeDescriptor = $scopeDescriptor ?? new ScopeDescriptor(
            $this->scopeGucNoun,
            $this->scopeGucNoun.'_id',
            $this->scopeId,
            $this->scopeId === null || $this->scopeMode->isSystem(),
        );

        if ($this->scopeDescriptor->storedValue() !== $this->scopeId) {
            throw new InvalidArgumentException('ScopeDescriptor storedValue must match ScopeContext scopeId.');
        }

        $normalizedVisible = [];
        foreach ($visibleScopeIds as $visibleId) {
            if (! is_string($visibleId) || preg_match(self::ARRAY_ELEMENT_PATTERN, $visibleId) !== 1) {
                throw new InvalidArgumentException('visibleScopeIds entries must be safe scalar identifiers.');
            }
            $normalizedVisible[] = $visibleId;
        }
        $normalizedVisible = array_values(array_unique($normalizedVisible, SORT_STRING));
        sort($normalizedVisible, SORT_STRING);
        $this->visibleScopeIds = $normalizedVisible;

        $reserved = array_flip([...array_values($gucNames), 'search_path', 'statement_timeout']);
        $normalizedExtensions = [];
        foreach ($extensionGucs as $key => $value) {
            if (! is_string($key) || preg_match(self::EXTENSION_GUC_PATTERN, $key) !== 1) {
                throw new InvalidArgumentException(sprintf('Invalid extension GUC key "%s".', (string) $key));
            }
            if (isset($reserved[$key])) {
                throw new InvalidArgumentException(sprintf('Extension GUC "%s" cannot override a reserved transaction GUC.', $key));
            }
            if ($value !== null && ! is_string($value)) {
                throw new InvalidArgumentException(sprintf('Extension GUC "%s" must be a string or null.', $key));
            }
            if ($value !== null && preg_match('/[\x00-\x1f\x7f]/', $value) === 1) {
                throw new InvalidArgumentException(sprintf('Extension GUC "%s" value cannot contain control characters.', $key));
            }
            $normalizedExtensions[$key] = $value;
        }
        ksort($normalizedExtensions, SORT_STRING);
        $this->extensionGucs = $normalizedExtensions;
    }

    /**
     * @return array{
     *     account_id: string,
     *     scope_id: string,
     *     scope_mode: string,
     *     visible_scope_ids: string,
     *     actor_id: string,
     *     active_role_id: string,
     *     active_role_slug: string,
     * }
     */
    public function gucNames(): array
    {
        return [
            'account_id' => $this->gucPrefix.'.account_id',
            'scope_id' => $this->gucPrefix.'.'.$this->scopeGucNoun.'_id',
            'scope_mode' => $this->gucPrefix.'.'.$this->scopeGucNoun.'_mode',
            'visible_scope_ids' => $this->gucPrefix.'.visible_'.$this->scopeGucNoun.'_ids',
            'actor_id' => $this->gucPrefix.'.actor_id',
            'active_role_id' => $this->gucPrefix.'.active_role_id',
            'active_role_slug' => $this->gucPrefix.'.active_role_slug',
        ];
    }

    public function visibleScopeIdsPgArrayLiteral(): string
    {
        if ($this->visibleScopeIds === []) {
            return '{}';
        }

        return '{'.implode(',', $this->visibleScopeIds).'}';
    }

    public function identityKey(): string
    {
        return serialize($this->transactionIdentity());
    }

    public function matchesTransactionIdentity(self $other): bool
    {
        return $this->transactionIdentity() === $other->transactionIdentity();
    }

    public function withStatementTimeoutMs(?int $statementTimeoutMs): self
    {
        if ($this->statementTimeoutMs === $statementTimeoutMs) {
            return $this;
        }

        self::assertValidStatementTimeout($statementTimeoutMs);

        return \clone($this, ['statementTimeoutMs' => $statementTimeoutMs]);
    }

    /** @return list<string|int|null|list<string>|array<string, ?string>> */
    private function transactionIdentity(): array
    {
        return [
            $this->gucPrefix,
            $this->scopeGucNoun,
            $this->accountId,
            $this->incarnation,
            $this->scopeId,
            $this->scopeMode->value,
            $this->visibleScopeIds,
            $this->actorId,
            $this->activeRoleId,
            $this->activeRoleSlug,
            $this->searchPath->toSetConfigValue(),
            $this->scopeDescriptor->type(),
            $this->scopeDescriptor->columnName(),
            $this->verifyBinding ? ($this->binding?->identityKey() ?? 'incarnation:'.$this->incarnation) : 'no-binding',
            $this->statementTimeoutMs,
            $this->extensionGucs,
        ];
    }

    private static function assertValidStatementTimeout(?int $timeoutMs): void
    {
        if ($timeoutMs !== null && $timeoutMs < 1) {
            throw new InvalidArgumentException('statementTimeoutMs must be strictly positive (>= 1 ms).');
        }
    }

    private static function assertSafeNonEmpty(string $value, string $field): void
    {
        if ($value === '' || preg_match('/[\x00-\x1f\x7f]/', $value) === 1) {
            throw new InvalidArgumentException(sprintf('ScopeContext::$%s must be non-empty and free of control characters.', $field));
        }
    }
}
