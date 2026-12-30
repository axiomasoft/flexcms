<?php

declare(strict_types=1);

namespace FlexCMS\Operations\Invocation;

use Closure;
use FlexCMS\Access\Access\Internal\PanelAccessChecker;
use FlexCMS\Access\Contracts\AccessChecker;
use FlexCMS\Access\Data\AccessDecision;
use FlexCMS\Operations\Invocation\Data\OperationContext;
use FlexCMS\Operations\Invocation\Enums\ExecutionMode;
use InvalidArgumentException;

/**
 * In-process PHP/Blade executor supporting LocalFastRead and Full modes.
 * CRITICAL INVARIANT (K05): LocalFastRead skips HTTP parsing and idempotency
 * receipts, NEVER default-deny authorization or field visibility filtering.
 */
final readonly class LocalOperationExecutor
{
    public function __construct(
        private ?AccessChecker $accessChecker = null,
    ) {}

    /**
     * Executes a read operation in LocalFastRead (or Full) mode with mandatory default-deny authorization.
     *
     * @param  array<string, mixed>  $input
     * @param  Closure(OperationContext, array<string, mixed>): array<string, mixed>  $handler
     * @param  list<string>|null  $allowedFields
     * @param  (Closure(OperationContext, string, string): AccessDecision)|null  $policy
     * @return array{decision: AccessDecision, status: int, data: array<string, mixed>|null, error: string|null}
     */
    public function executeRead(
        OperationContext $context,
        string $entityKey,
        string $action,
        array $input,
        Closure $handler,
        ?array $allowedFields = null,
        ?Closure $policy = null,
    ): array {
        $decision = $this->authorize($context, $entityKey, $action, $policy);
        if (! $decision->isAllowed()) {
            return [
                'decision' => $decision,
                'status' => $decision->httpStatus(),
                'data' => null,
                'error' => $decision->errorCode(),
            ];
        }

        $result = $handler($context, $input);

        if ($allowedFields !== null) {
            $result = array_intersect_key($result, array_flip($allowedFields));
        }

        return [
            'decision' => AccessDecision::Allow,
            'status' => 200,
            'data' => $result,
            'error' => null,
        ];
    }

    /**
     * Rejects mutating operations when called under ExecutionMode::LocalFastRead.
     */
    public function assertMutationAllowed(OperationContext $context): void
    {
        if ($context->executionMode === ExecutionMode::LocalFastRead) {
            throw new InvalidArgumentException('Mutations are forbidden in ExecutionMode::LocalFastRead.');
        }
    }

    /**
     * Default-deny authorization gate: if neither policy nor AccessChecker grants Allow, returns Deny.
     *
     * @param  (Closure(OperationContext, string, string): AccessDecision)|null  $policy
     */
    private function authorize(
        OperationContext $context,
        string $entityKey,
        string $action,
        ?Closure $policy,
    ): AccessDecision {
        if ($policy instanceof Closure) {
            return $policy($context, $entityKey, $action);
        }

        if ($this->accessChecker instanceof PanelAccessChecker) {
            return $this->accessChecker->decide($context->principal, $entityKey, $action);
        }

        if ($this->accessChecker instanceof AccessChecker) {
            return $this->accessChecker->allowed($context->principal, $entityKey, $action)
                ? AccessDecision::Allow
                : AccessDecision::Deny;
        }

        // Strict default-deny when no policy or AccessChecker is bound.
        return AccessDecision::Deny;
    }
}
