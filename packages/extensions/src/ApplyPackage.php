<?php

declare(strict_types=1);

namespace FlexCMS\Extensions;

use CoreX\Context\Laravel\WorkAuthentication;
use FlexCMS\Delivery\Trust\TrustException;
use FlexCMS\Extensions\Packman\EnsureHandler;
use FlexCMS\Sites\Auth\SiteUserProvider;
use FlexCMS\Sites\Context\SiteExecution;
use FlexCMS\Sites\Denied;
use FlexCMS\Sites\ResolveSite;
use FlexCMS\Sites\SiteInput;
use FlexCMS\Sites\SiteKey;
use FlexCMS\Sites\SiteScope;
use FlexCMS\Sites\Viewer;
use Illuminate\Support\Facades\DB;

final readonly class ApplyPackage
{
    public function __construct(
        private ClaimRequest $leases,
        private PackageStore $store,
        private EnsureHandler $handler,
    ) {}

    public function handle(object $claim): void
    {
        try {
            $site = app(ResolveSite::class)->handle(SiteInput::registered(new SiteKey($claim->installation_id, $claim->site_id)));
            if ($site->physical->restoreEpoch !== $claim->restore_epoch) {
                throw new Denied('lease_lost', 409);
            }
            $user = app(SiteUserProvider::class)->member($site, $claim->subject_id, $claim->member_version);
            app(WorkAuthentication::class)->run($user, fn () => app(SiteExecution::class)->run($site, Viewer::authenticated($site), fn () => $this->apply($site, $claim)));
        } catch (Denied|TrustException $e) {
            if ($e->getMessage() === 'lease_lost') {
                throw $e;
            }
            $reason = match (true) {
                $e instanceof TrustException => 'invalid_signature_or_data',
                in_array($e->getMessage(), ['handler', 'digest', 'package', 'offline', 'storage', 'conflict'], true) => $e->getMessage(),
                default => 'forbidden',
            };
            $this->leases->advance($claim, 'rejected', ['error_code' => $reason]);
            throw new Denied($reason);
        }
    }

    private function apply(SiteScope $site, object $claim): void
    {
        $viewer = Viewer::authenticated($site);
        $purchase = Access::write($site, $viewer, 'install', function ($release) use ($site, $claim) {
            $this->lock($claim);

            return Catalog::confirm($site, $claim, $release);
        });
        $this->store->read($purchase, true);
        if ($claim->stage === 'claimed') {
            $this->leases->advance($claim, 'verified');
            $claim->stage = 'verified';
        }
        Access::write($site, $viewer, 'install', function ($release) use ($site, $claim, $purchase) {
            $this->lock($claim);
            Catalog::confirm($site, $claim, $release);
            $key = ['installation_id' => $site->installationId, 'package_id' => $purchase->package_id];
            $package = $key + ['version' => $purchase->version, 'publisher' => $purchase->publisher,
                'digest' => $purchase->digest, 'renderer' => 'notice.v1'];
            DB::table('ext_packages')->insertOrIgnore($package + ['prepared_at' => DB::raw('clock_timestamp()')]);
            if (! DB::table('ext_packages')->where($package)->exists()
                || DB::table('ext_packages')->where($key)->where('publisher', '<>', $purchase->publisher)->exists()) {
                throw new Denied('conflict');
            }
            $this->leases->advance($claim, 'prepared');
        });
        $claim->stage = 'prepared';
        $this->handler->handle($claim);
        event('extensions.handler.ready', [$claim->operation_key]);

        // A process that lost ownership never undoes a shared enable.
        Access::write($site, $viewer, 'install', function ($release) use ($site, $claim, $purchase) {
            $this->lock($claim);
            if (! $this->handler->enabled() || Catalog::confirm($site, $claim, $release) != $purchase) {
                throw new Denied('grant');
            }
            $values = [
                'version' => $claim->expected_version + 1, 'grant_id' => $purchase->grant_id,
                'digest' => $purchase->digest, 'enabled_at' => DB::raw('clock_timestamp()'), 'disabled_at' => null,
            ];
            $count = $claim->expected_version === 0
                ? DB::table('ext_site_grants')->insertOrIgnore($values + $site->key()->columns() + ['package_id' => $purchase->package_id])
                : Catalog::grant($site, $purchase->package_id)->where('version', $claim->expected_version)
                    ->whereNull('revoked_at')->update($values);
            if ($count !== 1) {
                throw new Denied('conflict');
            }
            $this->leases->advance($claim, 'enabled', [
                'result_refs' => json_encode(['version' => $values['version']], JSON_THROW_ON_ERROR),
            ]);
        });
    }

    private function lock(object $claim): void
    {
        if (! $this->leases->owned($claim)->where([
            'subject_id' => $claim->subject_id, 'input_hash' => $claim->input_hash,
            'expected_version' => $claim->expected_version, 'digest' => $claim->digest,
        ])->lockForUpdate()->first()) {
            throw new Denied('lease_lost', 409);
        }
    }
}
