<?php

declare(strict_types=1);

namespace FlexCMS\Foundation\Context\Exceptions;

use FlexCMS\Foundation\Context\Enums\ImpersonationRestrictedAction;
use FlexCMS\Foundation\Errors\Enums\CoreErrorCode;
use Packman\Attributes\Api;
use Packman\Errors\Data\ErrorDescriptor;
use Packman\Errors\Enums\ErrorCategory;
use Packman\Errors\Exceptions\CodedException;

/**
 * Thrown by any of the three read-only-invariant layers when an
 * impersonated session attempts a write the layer does not recognize as
 * explicitly allowed. Named constructors point at the exact escape hatch
 * for the layer that raised it — a bare "write blocked" message would leave
 * the guard that denied the action (route marker vs `allowing()` scope) to
 * guesswork.
 */
#[Api(since: '1.0')]
final class ImpersonationRestrictedException extends CodedException
{
    private function __construct(string $message)
    {
        parent::__construct($message);
    }

    /** L2 — `FlexCMS\Tenancy\Impersonation\Internal\ImpersonatedModelWriteGuard` (flexcms/tenancy; named, not `{@see}`-linked — core must not import it). */
    public static function forModelWrite(string $modelClass): self
    {
        return new self(
            "Model write blocked under impersonation: {$modelClass}. ".
            'Use the current scoped ImpersonatedModelWriteGuard instance allowing() method for an intentional mutation.',
        );
    }

    /** L3 — {@see FlexCMS\Foundation\Context\Internal\ImpersonationGuard::assertAllowed()}. */
    public static function forAction(ImpersonationRestrictedAction $action): self
    {
        return new self(
            "Action restricted under impersonation: {$action->name}.",
        );
    }

    public function errorDescriptor(): ErrorDescriptor
    {
        return new ErrorDescriptor(code: CoreErrorCode::ImpersonationRestrictedException, category: ErrorCategory::Authorization, retryable: false);
    }
}
