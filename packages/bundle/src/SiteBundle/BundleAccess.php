<?php

declare(strict_types=1);

namespace Flex\Bundle\SiteBundle;

use Flex\Access\Contracts\AccessChecker;
use Flex\Access\Contracts\StaffPrincipal;
use Flex\Bundle\Exceptions\BundleException;
use Flex\Foundation\Context\ContextStateHolder;
use Flex\Foundation\Context\Contracts\Principal;
use Flex\Foundation\Context\ExecutionContext;

final readonly class BundleAccess
{
    public function __construct(private ContextStateHolder $contexts, private AccessChecker $access) {}

    public function assertImport(ExecutionContext $ctx, Principal $actor, bool $publish): void
    {
        $this->assertStaff($ctx, $actor);
        if (! $this->access->allowed($actor, 'bundle', 'import')
            || ! $this->access->allowed($actor, 'cms.document', 'write')
            || ($publish && (! $this->access->allowed($actor, 'cms.document', 'publish')
                || ! $this->access->allowed($actor, 'cms.publication', 'publish')))) {
            throw new BundleException('forbidden', 403, 'Import is not permitted for this site.');
        }
    }

    private function assertStaff(ExecutionContext $ctx, Principal $actor): void
    {
        $bound = $this->contexts->current();
        if (! $bound instanceof ExecutionContext || ! $bound->equals($ctx) || $ctx->scope->scopeType !== 'site'
            || ! $actor instanceof StaffPrincipal || ! $actor->mayAct() || ! $actor->belongsToInstallation($ctx->installationId)) {
            throw new BundleException('forbidden', 403, 'An active staff principal in the current site is required.');
        }
    }
}
