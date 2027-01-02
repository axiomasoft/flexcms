<?php

declare(strict_types=1);

namespace Flex\Operations\Invocation\Internal;

use Closure;
use Flex\Foundation\Data\Laravel\JsonDocuments;
use Flex\Foundation\Errors\Enums\CoreErrorCode;
use Flex\Foundation\Invocation\Contracts\OperationHandler;
use Flex\Foundation\Invocation\Contracts\RequestContext;
use Flex\Operations\Authorization\Contracts\ClientScopeAuthorizer;
use Flex\Operations\Authorization\Contracts\OperationAuthorizer;
use Flex\Operations\Authorization\Contracts\OperationFieldAuthorizer;
use Flex\Operations\Authorization\Laravel\DeclaredFieldAuthorizer;
use Flex\Operations\Cost\Contracts\BudgetExecution as BudgetAdmission;
use Flex\Operations\Cost\Data\BudgetAttempt;
use Flex\Operations\Cost\Data\BudgetInvocationResult;
use Flex\Operations\Errors\Enums\OperationsErrorCode;
use Flex\Operations\Errors\Exceptions\ApiError;
use Flex\Operations\Invocation\Contracts\OperationAcceptance;
use Flex\Operations\Invocation\Contracts\OperationInvoker;
use Flex\Operations\Invocation\Contracts\TransactionalOperationInvoker;
use Flex\Operations\Invocation\Data\OperationInvocation;
use Flex\Operations\Invocation\Data\OperationResult;
use Flex\Operations\Invocation\Laravel\TypedOperationHandler;
use Flex\Operations\Metadata\Contracts\MetadataOperation;
use Illuminate\Contracts\Container\Container;
use LogicException;
use Packman\Attributes\Internal;
use Packman\Modules\Contracts\Registry\ModuleRegistry;

/** Transport-neutral activation, authorization and exactly-once handler call. */
#[Internal]
final readonly class DefaultOperationInvoker implements OperationInvoker, TransactionalOperationInvoker
{
    public function __construct(
        private ModuleRegistry $modules,
        private ClientScopeAuthorizer $clientScopes,
        private OperationAuthorizer $authorizer,
        private OperationFieldAuthorizer $fields,
        private Container $container,
        private ?BudgetAdmission $budget = null,
        /** @var (Closure(string): bool)|null */
        private ?Closure $isCompositionModule = null,
    ) {}

    public function invoke(OperationInvocation $invocation): OperationResult
    {
        return $this->run(invocation: $invocation, attempt: null)->result;
    }

    public function invokeTransactional(OperationInvocation $invocation, BudgetAttempt $attempt): BudgetInvocationResult
    {
        return $this->run(invocation: $invocation, attempt: $attempt);
    }

    private function run(OperationInvocation $invocation, ?BudgetAttempt $attempt): BudgetInvocationResult
    {
        $operation = $invocation->operation;

        if ($operation->version !== 'v2' || ! $operation->executionSupported) {
            throw new ApiError(errorCode: OperationsErrorCode::OperationUnsupported, status: 404, message: 'Operation is not executable.');
        }

        $isActive = ($this->isCompositionModule !== null && ($this->isCompositionModule)($operation->module))
            || $this->modules->isActive(name: $operation->module, ctx: $invocation->context->tenant());
        if (! $isActive) {
            throw new ApiError(errorCode: OperationsErrorCode::ModuleUnavailable, status: 404, message: 'Operation not found.');
        }

        if (! $this->clientScopes->allows(operation: $operation, context: $invocation->context)) {
            throw new ApiError(errorCode: OperationsErrorCode::ScopeRequired, status: 403, message: 'The client lacks a required operation scope.');
        }

        if (! $this->authorizer->allows(operation: $operation, context: $invocation->context)) {
            throw new ApiError(errorCode: OperationsErrorCode::AccessDenied, status: 403, message: 'Operation is not permitted.');
        }

        $forbiddenWrite = DeclaredFieldAuthorizer::firstForbiddenWrite(
            operation: $operation,
            context: $invocation->context,
            authorizer: $this->fields,
            input: JsonDocuments::map($invocation->input),
        );

        if ($forbiddenWrite !== null) {
            throw new ApiError(
                errorCode: OperationsErrorCode::AccessDenied,
                status: 403,
                message: 'An input field is not writable.',
                path: $forbiddenWrite,
            );
        }

        $calls = 0;
        $previous = $this->install($invocation->context);

        try {
            $effect = function (Closure $admitHandler) use ($invocation, &$calls): OperationResult {
                $handler = TypedOperationHandler::resolve($this->container, $invocation->operation->handler);

                if (! $handler instanceof OperationHandler) {
                    throw new ApiError(errorCode: CoreErrorCode::InternalError, status: 500, message: 'Operation could not be completed.');
                }

                $admitHandler();
                $calls++;

                if ($calls !== 1) {
                    throw new LogicException('Operation invocation callback invoked more than once.');
                }

                if ($handler instanceof MetadataOperation) {
                    $view = $handler->describe(context: $invocation->context, parameters: $invocation->parameters);

                    return new OperationResult(data: $view->body, privateWitness: $view->witness);
                }

                $data = $handler->handle(
                    context: $invocation->context,
                    input: JsonDocuments::map($invocation->input),
                    parameters: $invocation->parameters,
                );
                $acceptance = $handler instanceof TypedOperationHandler ? $handler->inner() : $handler;
                $accepted = $acceptance instanceof OperationAcceptance ? $acceptance->acceptance(context: $invocation->context, result: $data) : null;

                if ($invocation->operation->successStatus === 202 && $accepted === null) {
                    throw new ApiError(errorCode: CoreErrorCode::InternalError, status: 500, message: 'Operation acceptance is unavailable.');
                }

                return new OperationResult(data: JsonDocuments::capture($data), accepted: $accepted);
            };

            $execution = match (true) {
                $this->budget === null => new BudgetInvocationResult($this->admitOnce(static fn (): OperationResult => $effect(static function (): void {}))),
                $attempt === null => new BudgetInvocationResult($this->budget->invoke(invocation: $invocation, effect: $effect)),
                default => $this->budget->invokeTransactional(invocation: $invocation, effect: $effect, attempt: $attempt),
            };
        } finally {
            $this->restore($previous);
        }

        $result = $execution->result;
        $output = new OperationResult(data: JsonDocuments::capture(DeclaredFieldAuthorizer::prune(
            operation: $operation,
            context: $invocation->context,
            authorizer: $this->fields,
            data: JsonDocuments::array($result->data),
        )), replayed: $result->replayed, metadata: JsonDocuments::capture(JsonDocuments::map($result->metadata)), accepted: $result->accepted, privateWitness: $result->privateWitness);

        return new BudgetInvocationResult(result: $output, receipt: $execution->receipt);
    }

    /**
     * @param  Closure():OperationResult  $callback
     */
    private function admitOnce(Closure $callback): OperationResult
    {
        return $callback();
    }

    private function install(RequestContext $context): mixed
    {
        if (! $this->container->bound('request')) {
            return null;
        }

        $request = $this->container->make('request');
        $previous = $request->attributes->get(RequestContext::class);
        $request->attributes->set(RequestContext::class, $context);

        return $previous;
    }

    private function restore(mixed $previous): void
    {
        if (! $this->container->bound('request')) {
            return;
        }

        $request = $this->container->make('request');

        if ($previous === null) {
            $request->attributes->remove(RequestContext::class);

            return;
        }

        $request->attributes->set(RequestContext::class, $previous);
    }
}
