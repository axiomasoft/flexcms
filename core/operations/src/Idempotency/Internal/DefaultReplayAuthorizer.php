<?php

declare(strict_types=1);

namespace FlexCMS\Operations\Idempotency\Internal;

use FlexCMS\Foundation\Data\Laravel\JsonDocuments;
use FlexCMS\Operations\Authorization\Contracts\ClientScopeAuthorizer;
use FlexCMS\Operations\Authorization\Contracts\OperationAuthorizer;
use FlexCMS\Operations\Authorization\Contracts\OperationFieldAuthorizer;
use FlexCMS\Operations\Authorization\Contracts\ReplayAuthorizer;
use FlexCMS\Operations\Authorization\Laravel\DeclaredFieldAuthorizer;
use FlexCMS\Operations\Errors\Enums\OperationsErrorCode;
use FlexCMS\Operations\Errors\Exceptions\ApiError;
use FlexCMS\Operations\Idempotency\Data\StoredOperationOutcome;
use FlexCMS\Operations\Invocation\Data\OperationInvocation;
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
    ) {}

    #[Override]
    public function authorize(
        OperationInvocation $invocation,
        StoredOperationOutcome $outcome,
        bool $replayed,
    ): StoredOperationOutcome {
        if ($replayed && ! $this->modules->isActive(name: $invocation->operation->module, ctx: $invocation->context->tenant())) {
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
