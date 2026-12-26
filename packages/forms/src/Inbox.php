<?php

declare(strict_types=1);

namespace FlexCMS\Forms;

use CoreX\Access\Contracts\AccessChecker;
use FlexCMS\Sites\Denied;
use FlexCMS\Sites\EditorialAccess;
use FlexCMS\Sites\SiteScope;
use FlexCMS\Sites\SitesModule;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

final class Inbox
{
    private function allowed(): SiteScope
    {
        $actor = app(EditorialAccess::class)->administrator();
        if (! app(AccessChecker::class)->allowed($actor, SitesModule::NODE, 'inbox')) {
            throw new Denied;
        }

        return $actor->scope;
    }

    /** @return list<\stdClass> */
    public function index(): array
    {
        $site = $this->allowed();

        return array_values(DB::table('frm_submissions')->where($site->key()->columns())->whereNotNull('body')
            ->orderByDesc('created_at')->limit(100)->get(['receipt', 'body', 'reply'])->all());
    }

    public function delete(string $receipt): void
    {
        $this->allowed();
        if (! Str::isUuid($receipt)) {
            throw new Denied('hidden', 404);
        }
        app(EditorialAccess::class)->write(function () use ($receipt): void {
            $site = $this->allowed();
            $changed = DB::table('frm_submissions')->where($site->key()->columns())->where('receipt', $receipt)
                ->update(['body' => null, 'reply' => null]);
            if ($changed === 0) {
                throw new Denied('hidden', 404);
            }
        }, upgrade: true);
    }
}
