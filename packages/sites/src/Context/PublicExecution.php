<?php

declare(strict_types=1);

namespace FlexCMS\Sites\Context;

use Closure;
use CoreX\Context\Laravel\WorkAuthentication;
use FlexCMS\Sites\Denied;
use FlexCMS\Sites\SiteScope;
use FlexCMS\Sites\Viewer;
use FlexCMS\Sites\ViewerKind;

final readonly class PublicExecution
{
    public function __construct(private WorkAuthentication $auth, private SiteExecution $execution) {}

    /**
     * @template T
     *
     * @param  Closure(): T  $work
     * @return T
     */
    public function run(SiteScope $scope, Viewer $viewer, PublicAction $action, Closure $work): mixed
    {
        if ($viewer->kind() !== ViewerKind::Guest) {
            throw new Denied('public');
        }
        if (app()->bound(PublicAction::class)) {
            throw new Denied('nested');
        }
        app()->instance(PublicAction::class, $action);
        try {
            return $this->auth->run(null, fn (): mixed => $this->execution->frame($scope, $viewer, $work));
        } finally {
            app()->forgetInstance(PublicAction::class);
        }
    }
}
