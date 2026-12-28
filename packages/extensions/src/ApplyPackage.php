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

    public function handle(\stdClass $claim): void
    {
        try {
            $installationId = $claim->installation_id;
            $siteId = $claim->site_id;
            $subjectId = $claim->subject_id;
            $memberVersion = $claim->member_version;
            if (! is_string($installationId) || ! is_string($siteId) || ! is_string($subjectId) || ! is_int($memberVersion)) {
                throw new Denied('forbidden');
            }
            $site = app(ResolveSite::class)->handle(SiteInput::registered(new SiteKey($installationId, $siteId)));
            if ($site->physical->restoreEpoch !== $claim->restore_epoch) {
                throw new Denied('lease_lost', 409);
            }
            $user = app(SiteUserProvider::class)->member($site, $subjectId, $memberVersion);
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

    private function apply(SiteScope $site, \stdClass $claim): void
    {
        $viewer = Viewer::authenticated($site);
        $purchase = Access::write($site, $viewer, 'install', function (string $release) use ($site, $claim): \stdClass {
            $this->lock($claim);

            return Catalog::confirm($site, $claim, $release);
        });
        $this->store->read($purchase, true);
        if ($claim->stage === 'claimed') {
            $this->leases->advance($claim, 'verified');
            $claim->stage = 'verified';
        }
        Access::write($site, $viewer, 'install', function (string $release) use ($site, $claim, $purchase): void {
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
        Access::write($site, $viewer, 'install', function (string $release) use ($site, $claim, $purchase): void {
            $this->lock($claim);
            $confirmed = Catalog::confirm($site, $claim, $release);
            if (! $this->handler->enabled()
                || $confirmed->grant_id !== $purchase->grant_id
                || $confirmed->package_id !== $purchase->package_id
                || $confirmed->version !== $purchase->version
                || $confirmed->digest !== $purchase->digest
                || $confirmed->publisher !== $purchase->publisher) {
                throw new Denied('grant');
            }
            $expectedVersion = $claim->expected_version;
            $packageId = $purchase->package_id;
            if (! is_int($expectedVersion) || ! is_string($packageId)) {
                throw new Denied('grant');
            }
            $values = [
                'version' => $expectedVersion + 1, 'grant_id' => $purchase->grant_id,
                'digest' => $purchase->digest, 'enabled_at' => DB::raw('clock_timestamp()'), 'disabled_at' => null,
            ];
            $count = $expectedVersion === 0
                ? DB::table('ext_site_grants')->insertOrIgnore($values + $site->key()->columns() + ['package_id' => $packageId])
                : Catalog::grant($site, $packageId)->where('version', $expectedVersion)
                    ->whereNull('revoked_at')->update($values);
            if ($count !== 1) {
                throw new Denied('conflict');
            }
            $this->leases->advance($claim, 'enabled', [
                'result_refs' => json_encode(['version' => $values['version']], JSON_THROW_ON_ERROR),
            ]);
        });
    }

    private function lock(\stdClass $claim): void
    {
        if ($this->leases->owned($claim)->where([
            'subject_id' => $claim->subject_id, 'input_hash' => $claim->input_hash,
            'expected_version' => $claim->expected_version, 'digest' => $claim->digest,
        ])->lockForUpdate()->first() === null) {
            throw new Denied('lease_lost', 409);
        }
    }
}
