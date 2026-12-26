<?php

declare(strict_types=1);

namespace FlexStore\Storefront\Access;

use Closure;
use Commerz\Identity\IdempotencyKey;
use Commerz\Operations\Fingerprint;
use Commerz\Sales\Carts\Data\CartId;
use CoreX\Context\Contracts\CurrentWorkScope;
use CoreX\Context\Contracts\DataScopeFactory;
use CoreX\Context\Contracts\TenantContextResolver;
use CoreX\Context\Contracts\WorkScopeRunner;
use FlexCMS\Sites\Context\GuestWorkScope;
use FlexCMS\Sites\Denied;
use FlexCMS\Sites\SiteScope;
use FlexCMS\Sites\Viewer;
use FlexStore\Storefront\Commerz\StoreBinding;
use Illuminate\Support\Facades\DB;

final readonly class CartAccess
{
    public function __construct(private StoreBinding $binding) {}

    public function subject(SiteScope $site, Viewer $viewer): string
    {
        if (! $viewer->equals(Viewer::guest()) || ! app()->bound(SiteScope::class)
            || ! app(SiteScope::class)->equals($site)
            || ! app(Viewer::class)->equals($viewer)
            || ! request()->hasSession()) {
            throw new Denied('hidden', 404);
        }
        $subject = request()->session()->get('storefront.guest');
        if (! is_string($subject)) {
            throw new Denied('hidden', 404);
        }

        return hash('sha256', $subject);
    }

    public function key(SiteScope $site, Viewer $viewer, string $key): IdempotencyKey
    {
        return IdempotencyKey::of(Fingerprint::of([
            'installationId' => $site->installationId, 'siteId' => $site->siteId,
            'subjectId' => $this->subject($site, $viewer), 'clientKey' => $key,
        ]));
    }

    /**
     * @param  Closure(): mixed  $action
     */
    public function write(SiteScope $site, Viewer $viewer, Closure $action): mixed
    {
        $subject = $this->subject($site, $viewer);

        return app(GuestWorkScope::class)->run(new GuestPrincipal($site, $subject), function () use ($action) {
            $scope = app(DataScopeFactory::class)->forCurrentPrincipal(app(TenantContextResolver::class)->current());

            return DB::transaction(fn ($db) => app(WorkScopeRunner::class)->run($scope, function () use ($db, $scope, $action) {
                app(CurrentWorkScope::class)->assert($scope, $db);
                $this->binding->assertTransaction();

                return $action();
            }));
        });
    }

    /**
     * @return array<string, mixed>
     */
    private function grant(SiteScope $site, Viewer $viewer, CartId $cart): array
    {
        return $site->key()->columns() + ['cart_id' => $cart->value, 'subject_hash' => $this->subject($site, $viewer),
            'restore_epoch' => $site->physical->restoreEpoch];
    }

    public function bind(SiteScope $site, Viewer $viewer, CartId $cart): void
    {
        $this->binding->assertTransaction();
        DB::table('str_cart_access')->insert($this->grant($site, $viewer, $cart));
    }

    public function assertOwned(SiteScope $site, Viewer $viewer, CartId $cart): void
    {
        $query = DB::table('str_cart_access')->where($this->grant($site, $viewer, $cart))->whereNull('revoked_at');
        if (DB::transactionLevel() > 0) {
            $query->lockForUpdate();
        }
        if ($query->first() === null) {
            throw new Denied('hidden', 404);
        }
    }

    public function revoke(SiteScope $site, Viewer $viewer, CartId $cart): void
    {
        $this->write($site, $viewer, function () use ($site, $viewer, $cart): void {
            $this->assertOwned($site, $viewer, $cart);
            DB::table('str_cart_access')->where($this->grant($site, $viewer, $cart))
                ->increment('generation', 1, ['revoked_at' => now()]);
        });
    }
}
