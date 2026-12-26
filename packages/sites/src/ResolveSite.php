<?php

declare(strict_types=1);

namespace FlexCMS\Sites;

use CoreX\Context\Contracts\PhysicalBindingVerifier;
use CoreX\Context\Contracts\ScopeAuthority;
use CoreX\Context\Contracts\TenantContextResolver;
use FlexCMS\Sites\Capabilities\SiteCapabilities;
use FlexCMS\Sites\Context\IndependentControlStore;
use FlexCMS\Sites\Contracts\ProfileRuntimeContext;
use FlexCMS\Sites\Contracts\SiteChannelValidator;
use Illuminate\Database\DatabaseManager;
use Illuminate\Support\Str;

final readonly class ResolveSite
{
    public function __construct(
        private TenantContextResolver $tenant,
        private ScopeAuthority $authority,
        private PhysicalBindingVerifier $verifier,
        private IndependentControlStore $topology,
        private DatabaseManager $db,
    ) {}

    public static function isStore(): bool
    {
        if (app()->bound(ProfileRuntimeContext::class)) {
            $runtime = app(ProfileRuntimeContext::class);
            $runtime->assertConsistent();
        }

        return app()->bound(SiteCapabilities::class) && app(SiteCapabilities::class)->has('commerce');
    }

    public function handle(SiteInput $input): SiteScope
    {
        $tenant = $this->tenant->current();
        $binding = $this->authority->resolve($tenant->account);
        if ($binding->mode !== 'open') {
            throw new Denied('closed');
        }
        $this->verifier->verify($binding, $tenant, $this->db->connection());
        $topology = $this->topology->topology();
        $query = $this->db->table('sit_sites as s')->join('sit_domains as d', function ($join) {
            $join->on('d.installation_id', 's.installation_id')->on('d.site_id', 's.site_id')->on('d.host', 's.canonical_domain');
        })->where('s.installation_id', $topology['installation'])->where('s.account_id', $tenant->id())
            ->whereNull('s.workspace_id')->where('s.active', true);

        if ($input->key !== null) {
            if ($input->key->installationId !== $topology['installation'] || ! Str::isUuid($input->key->siteId)) {
                throw new Denied('hidden', 404);
            }
            $query->where('s.site_id', $input->key->siteId);
        } else {
            $query->where('d.host', $input->domain);
        }
        $rows = $query->limit(2)->get(['s.*']);
        if ($rows->count() !== 1) {
            throw new Denied('domain', 404);
        }
        $site = $rows->first();
        $channel = null;
        $attributes = [];
        if (self::isStore() && app()->bound(SiteChannelValidator::class)) {
            $channel = app(SiteChannelValidator::class)->validate($site, $topology);
            if ($channel !== null) {
                $attributes['commerce.channel'] = $channel;
            }
        } elseif (self::isStore()) {
            throw new Denied('channel');
        } elseif ($topology['channels'] !== []) {
            throw new Denied('channel');
        }

        return new SiteScope($site->installation_id, $site->account_id, null, $site->site_id,
            $site->locale, $binding, $site->version, $channel, $attributes);
    }

    public function assertCurrent(SiteScope $scope): void
    {
        if ($this->handle(SiteInput::registered($scope->key())) != $scope) {
            throw new Denied('stale');
        }
    }
}
