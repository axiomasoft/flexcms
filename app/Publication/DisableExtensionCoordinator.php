<?php

declare(strict_types=1);

namespace App\Publication;

use FlexCMS\Extensions\Contracts\DisablePackageAction;
use FlexCMS\Extensions\DisablePackage;
use FlexCMS\Extensions\ReadGrant;
use FlexCMS\Publication\Data\FallbackRequest;
use FlexCMS\Publication\Exceptions\PublicationException;
use FlexCMS\Sites\Denied;
use FlexCMS\Sites\SiteScope;
use FlexCMS\Sites\Viewer;

/**
 * Host coordinator orchestrating Extensions::DisablePackage followed by
 * Publication::HideExtension fallback without coupling `packages/extensions`
 * to `packages/publication` or `App\*`.
 */
final readonly class DisableExtensionCoordinator implements DisablePackageAction
{
    public function __construct(
        private DisablePackage $disablePackage,
        private HideExtension $hideExtension,
    ) {}

    /** @param array<string, mixed> $input */
    public function handle(SiteScope $site, Viewer $viewer, array $input): string
    {
        $operation = $this->disablePackage->handle($site, $viewer, $input);

        if (($input['generation'] ?? null) !== null) {
            try {
                $this->hideExtension->handle($site, $viewer, new FallbackRequest(
                    ReadGrant::reference((string) $input['package'], (string) $input['digest'], (int) $input['expected']),
                    (int) $input['generation'],
                    'ext-'.$operation,
                ));
            } catch (PublicationException $e) {
                if (! in_array($e->errorCode, ['unknown_extension_package', 'extension_not_used_in_publication'], true)) {
                    throw new Denied('fallback', 409);
                }
            }
        }

        return $operation;
    }
}
