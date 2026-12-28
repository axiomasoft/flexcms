<?php

declare(strict_types=1);

namespace FlexCMS\MediaPublication;

use FlexCMS\MediaPublication\Internal\Access;
use FlexCMS\MediaPublication\Internal\Grants;
use FlexCMS\Sites\Denied;
use FlexCMS\Sites\SiteScope;
use FlexCMS\Sites\Viewer;
use Illuminate\Support\Facades\DB;

final readonly class ConfirmGrantUses
{
    public function __construct(private Grants $grants) {}

    /** @param list<PreparedGrant> $selection T11 owns the transaction containing its head change. */
    public function handle(SiteScope $site, Viewer $viewer, array $selection): void
    {
        if (DB::transactionLevel() === 0) {
            throw new Denied('publication_transaction', 409);
        }
        Access::write($site, $viewer, 'publish', function () use ($site, $selection): void {
            /** @var array<string, true> $seen */
            $seen = [];
            foreach ($selection as $item) {
                if (isset($seen[$item->ref->id])) {
                    throw new Denied('selection', 422);
                }
                $seen[$item->ref->id] = true;
                [$source, $grant] = $this->grants->pair($site, $item->ref, true);
                $this->grants->allowed($site, $source, $grant);
                $current = PreparedGrant::fromRow($grant);
                if (! $item->equals($current) || ! hash_equals($current->sha256, $item->sha256)) {
                    throw new Denied('grant_changed', 409);
                }
                if ($grant->first_published_at === null) {
                    $this->grants->query($site, $item->ref)->update(['first_published_at' => now()]);
                }
            }
        });
    }
}
