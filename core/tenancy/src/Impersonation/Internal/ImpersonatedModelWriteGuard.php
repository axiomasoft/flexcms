<?php

declare(strict_types=1);

namespace FlexCMS\Tenancy\Impersonation\Internal;

use Closure;
use FlexCMS\Foundation\Audit\Laravel\AuditWriteExemption;
use FlexCMS\Foundation\Context\Contracts\ImpersonationService;
use FlexCMS\Foundation\Context\Exceptions\ImpersonationRestrictedException;
use FlexCMS\Tenancy\Impersonation\Internal\Models\ImpersonationGrant;
use Illuminate\Database\Eloquent\Model;
use Packman\Attributes\Internal;

/**
 * L2 — Eloquent layer of the read-only invariant: global
 * wildcard listeners on `eloquent.saving`/`eloquent.deleting`/
 * `eloquent.restoring` reject a write on EVERY model — including ones that
 * do not exist in the tree yet — while an impersonation is active, except
 * the two models a compliance session cannot function without. NOT a
 * hermetic gate (Eloquent model events): mass-update/delete
 * and the `DB` facade never dispatch these events at all; L1 (web) and L3
 * (privileged core services) cover what L2 structurally cannot.
 *
 * @internal
 */
#[Internal]
final class ImpersonatedModelWriteGuard
{
    /**
     * CLOSED literal, not a config key (a config-gated exempt
     * list would let the gate be switched off by settings): `AuditLog` so
     * the compliance record itself can be written while `queue=sync` runs
     * it inline; `ImpersonationGrant` because the grant row is the carrier
     * of the session fact itself (its own `used_at`/`revoked_at` writes).
     *
     * @var list<class-string>
     */
    private const array EXEMPT = [
        ImpersonationGrant::class,
    ];

    private bool $allowing = false;

    public function __construct(
        private readonly ImpersonationService $impersonation,
    ) {}

    /** @param array<int, mixed> $payload */
    public function handle(string $eventName, array $payload): void
    {
        if ($this->allowing || $this->impersonation->state() === null) {
            return;
        }

        $model = $payload[0] ?? null;

        if (! $model instanceof Model || (in_array($model::class, self::EXEMPT, true) || AuditWriteExemption::permits($model))) {
            return;
        }

        throw ImpersonationRestrictedException::forModelWrite($model::class);
    }

    /**
     * Scoped escape hatch for an intentional write under impersonation
     * — the flag is reset in `finally` even if `$callback`
     * throws, so a failed intentional write never leaves the guard
     * permanently open for the rest of the request.
     *
     * @template T
     *
     * @param  Closure(): T  $callback
     * @return T
     */
    public function allowing(Closure $callback): mixed
    {
        $previous = $this->allowing;
        $this->allowing = true;

        try {
            return $callback();
        } finally {
            $this->allowing = $previous;
        }
    }
}
