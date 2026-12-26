<?php

declare(strict_types=1);

namespace FlexCMS\Sites\Installation;

use FlexCMS\Sites\Denied;
use FlexCMS\Sites\SiteInput;
use FlexCMS\Sites\SiteKey;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

final class CreateFirstSite
{
    public function handle(VerifiedInstall $install, SiteSeed $seed): SiteReceipt
    {
        if (! Str::isUuid($seed->siteId)) {
            throw new Denied('seed', 422);
        }
        $key = new SiteKey($install->installationId, $seed->siteId);
        $host = SiteInput::normalize($seed->domain);

        return DB::transaction(function () use ($key, $host, $install): SiteReceipt {
            DB::table('dlv_installations')->where('installation_id', $key->installationId)->lockForUpdate()->first();
            $account = $install->account();
            $sites = DB::table('sit_sites')->where('installation_id', $key->installationId);
            $domain = $key->columns() + ['host' => $host];
            if (! $sites->exists()) {
                DB::table('sit_sites')->insert($key->columns() + ['account_id' => $account, 'locale' => 'ru',
                    'canonical_domain' => $host, 'active' => true]);
                DB::table('sit_domains')->insert($domain);
            } elseif ($sites->count() !== 1 || ! $sites->where($key->columns())->where('account_id', $account)
                ->where('canonical_domain', $host)->where('active', true)->exists()
                || ! DB::table('sit_domains')->where($domain)->exists()) {
                throw new Denied('site_conflict', 409);
            }

            return new SiteReceipt($key, $host);
        });
    }
}
