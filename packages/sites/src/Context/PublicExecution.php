<?php

declare(strict_types=1);

namespace FlexCMS\Sites\Context;

use Closure;
use CoreX\Context\Laravel\WorkAuthentication;
use FlexCMS\Sites\{Denied, SiteScope, Viewer, ViewerKind};

final readonly class PublicExecution
{
    public function __construct(private WorkAuthentication $auth, private SiteExecution $execution) {}

    public function run(SiteScope $scope, Viewer $viewer, PublicAction $action, Closure $work): mixed
    {
        if ($viewer->kind() !== ViewerKind::Guest || $action !== PublicAction::Read) {
            throw new Denied('public');
        }
        return $this->auth->run(null, fn () => $this->execution->frame($scope, $viewer, $work));
    }
}
