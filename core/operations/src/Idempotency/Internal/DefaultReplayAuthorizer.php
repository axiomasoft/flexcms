<?php

declare(strict_types=1);

namespace Flex\Operations\Idempotency\Internal;

use Closure;
use Flex\Foundation\Data\Laravel\JsonDocuments;
use Flex\Operations\Authorization\Contracts\ClientScopeAuthorizer;
use Flex\Operations\Authorization\Contracts\OperationAuthorizer;
use Flex\Operations\Authorization\Contracts\OperationFieldAuthorizer;
use Flex\Operations\Authorization\Contracts\ReplayAuthorizer;
use Flex\Operations\Authorization\Laravel\DeclaredFieldAuthorizer;
use Flex\Operations\Errors\Enums\OperationsErrorCode;
use Flex\Operations\Errors\Exceptions\ApiError;
use Flex\Operations\Idempotency\Data\StoredOperationOutcome;
use Flex\Operations\Invocation\Data\OperationInvocation;
use Override;
use Packman\Attributes\Internal;
use Packman\Modules\Contracts\Registry\ModuleRegistry;

/** Re-checks module, client scope, operation and field access before a stored outcome is replayed. */
#[Internal]
final readonly class DefaultReplayAuthorizer implements ReplayAuthorizer
{
    public function __construct(
        private ModuleRegistry $modules,
        private ClientScopeAuthorizer $clientScopes,
        private OperationAuthorizer $authorizer,
        private OperationFieldAuthorizer $fields,
        /** @var (Closure(string): bool)|null */
        private ?Closure $isCompositionModule = null,
    ) {}

    #[Override]
    public function authorize(
        OperationInvocation $invocation,
        StoredOperationOutcome $outcome,
        bool $replayed,
    ): StoredOperationOutcome {
        $isActive = ($this->isCompositionModule !== null && ($this->isCompositionModule)($invocation->operation->module))
            || $this->modules->isActive(name: $invocation->operation->module, ctx: $invocation->context->tenant());
        if ($replayed && ! $isActive) {
            throw new ApiError(errorCode: OperationsErrorCode::ModuleUnavailable, status: 404, message: 'Operation not found.');
        }

        if ($replayed && ! $this->clientScopes->allows(operation: $invocation->operation, context: $invocation->context)) {
            throw new ApiError(errorCode: OperationsErrorCode::ScopeRequired, status: 403, message: 'The client lacks a required operation scope.');
        }

        if ($replayed && ! $this->authorizer->allows(operation: $invocation->operation, context: $invocation->context)) {
            throw new ApiError(errorCode: OperationsErrorCode::AccessDenied, status: 403, message: 'Operation is not permitted.');
        }

        if ($replayed && $outcome->kind === 'success' && JsonDocuments::optionalArray($outcome->data) !== null) {
            return StoredOperationOutcome::success(data: JsonDocuments::capture(DeclaredFieldAuthorizer::prune(
                operation: $invocation->operation,
                context: $invocation->context,
                authorizer: $this->fields,
                data: JsonDocuments::optionalArray($outcome->data),
            )), budgetReceipt: $outcome->budgetReceipt, accepted: $outcome->accepted);
        }

        return $outcome;
    }
}
