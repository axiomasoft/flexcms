<?php

declare(strict_types=1);

namespace App\Publication;

use FlexCMS\Publication\Data\FallbackRequest;
use FlexCMS\Publication\Data\PublicationReceipt;
use FlexCMS\Publication\Data\PublishInput;
use FlexCMS\Publication\PrepareExtensionFallback;
use FlexCMS\Publication\Publish;
use FlexCMS\Sites\SiteScope;
use FlexCMS\Sites\Viewer;

/**
 * Host coordinator invoked by Extensions::DisablePackage (C5/C9/T17 handoff):
 * runs PrepareExtensionFallback -> Publish using ONLY the bounded fallback candidate.
 */
final readonly class HideExtension
{
    public function __construct(
        private PrepareExtensionFallback $prepareFallback,
        private Publish $publish,
    ) {}

    public function handle(SiteScope $scope, Viewer $viewer, FallbackRequest $request): PublicationReceipt
    {
        $candidate = $this->prepareFallback->handle($scope, $viewer, $request);

        return $this->publish->handle(
            $scope,
            $viewer,
            PublishInput::fromCandidate($candidate, $request->operationKey),
        );
    }
}
