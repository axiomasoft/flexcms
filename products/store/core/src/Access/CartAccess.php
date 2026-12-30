<?php

declare(strict_types=1);

namespace FlexStore\Core\Access;

use Closure;
use Commerz\Identity\IdempotencyKey;
use Commerz\Operations\Fingerprint;
use Commerz\Sales\Carts\Data\CartId;
use FlexCMS\Access\Enums\PrincipalKind;
use FlexCMS\Access\GuestPrincipal;
use FlexCMS\Foundation\Context\Contracts\Principal;
use FlexCMS\Foundation\Context\ExecutionContext;
use FlexCMS\Foundation\Context\ExecutionContextRunner;
use FlexStore\Core\Commerz\StoreBinding;
use FlexStore\Core\Exceptions\StoreDenied;
use Illuminate\Support\Facades\DB;
use Tenant\Data\Context\Purpose;

final readonly class CartAccess
{
    public function __construct(private StoreBinding $binding) {}

    public function subject(ExecutionContext $context, Principal $principal): string
    {
        if (! self::isGuest($principal)
            || ! app()->bound(ExecutionContext::class)
            || ! app(ExecutionContext::class)->equals($context)
            || ! request()->hasSession()) {
            throw new StoreDenied('hidden', 404);
        }
        $subject = request()->session()->get('store.guest') ?? request()->session()->get('storefront.guest');
        if (! is_string($subject) || $subject === '') {
            throw new StoreDenied('hidden', 404);
        }

        return hash('sha256', $subject);
    }

    public function key(ExecutionContext $context, Principal $principal, string $key): IdempotencyKey
    {
        return IdempotencyKey::of(Fingerprint::of([
            'installationId' => $context->installationId,
            'siteId' => $context->scope->scopeId,
            'subjectId' => $this->subject($context, $principal),
            'clientKey' => $key,
        ]));
    }

    /**
     * @template T
     *
     * @param  Closure(): T  $action
     * @return T
     */
    public function write(ExecutionContext $context, Principal $principal, Closure $action): mixed
    {
        $this->subject($context, $principal);

        $execute = function () use ($action): mixed {
            return DB::transaction(function () use ($action): mixed {
                $this->binding->assertTransaction();

                return $action();
            });
        };

        if (app()->bound(ExecutionContextRunner::class)) {
            return app(ExecutionContextRunner::class)->run($context, new Purpose('store:write'), static fn (): mixed => $execute());
        }

        return $execute();
    }

    /** @return array<string, mixed> */
    private function grant(ExecutionContext $context, Principal $principal, CartId $cart): array
    {
        return [
            'installation_id' => $context->installationId,
            'site_id' => $context->scope->scopeId,
            'cart_id' => $cart->value,
            'subject_hash' => $this->subject($context, $principal),
            'restore_epoch' => $context->restoreEpoch,
        ];
    }

    public function bind(ExecutionContext $context, Principal $principal, CartId $cart): void
    {
        $this->binding->assertTransaction();
        DB::table('str_cart_access')->insert($this->grant($context, $principal, $cart));
    }

    public function assertOwned(ExecutionContext $context, Principal $principal, CartId $cart): void
    {
        $query = DB::table('str_cart_access')->where($this->grant($context, $principal, $cart))->whereNull('revoked_at');
        if (DB::transactionLevel() > 0) {
            $query->lockForUpdate();
        }
        if ($query->first() === null) {
            throw new StoreDenied('hidden', 404);
        }
    }

    public function revoke(ExecutionContext $context, Principal $principal, CartId $cart): void
    {
        $this->write($context, $principal, function () use ($context, $principal, $cart): void {
            $this->assertOwned($context, $principal, $cart);
            DB::table('str_cart_access')->where($this->grant($context, $principal, $cart))
                ->increment('generation', 1, ['revoked_at' => now()]);
        });
    }

    public static function isGuest(Principal $principal): bool
    {
        return $principal instanceof GuestPrincipal
            || ($principal instanceof \FlexCMS\Access\Principal && $principal->kind === PrincipalKind::Guest);
    }
}
