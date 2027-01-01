<?php

declare(strict_types=1);

namespace Flex\Publication\Adapters;

use Flex\Extensions\Contracts\DisablePackageAction;
use Flex\Extensions\DisablePackage;
use Flex\Extensions\ReadGrant;
use Flex\Foundation\Context\Contracts\Principal;
use Flex\Foundation\Context\ExecutionContext;
use Flex\Publication\Data\FallbackRequest;
use Flex\Publication\Exceptions\PublicationException;

final readonly class DisableExtensionCoordinator implements DisablePackageAction
{
    public function __construct(
        private DisablePackage $disablePackage,
        private HideExtension $hideExtension,
    ) {}

    /** @param array<string, mixed> $input */
    public function handle(ExecutionContext $site, ?Principal $viewer, array $input): string
    {
        $operation = $this->disablePackage->handle($site, $viewer, $input);

        if (($input['generation'] ?? null) !== null) {
            if (! $viewer instanceof Principal) {
                throw new PublicationException('forbidden', 403, 'Authenticated principal is required for extension fallback.');
            }
            try {
                $this->hideExtension->handle($site, $viewer, new FallbackRequest(
                    ReadGrant::reference((string) $input['package'], (string) $input['digest'], (int) $input['expected']),
                    (int) $input['generation'],
                    'ext-'.$operation,
                ));
            } catch (PublicationException $e) {
                if (! in_array($e->errorCode, ['unknown_extension_package', 'extension_not_used_in_publication'], true)) {
                    throw new PublicationException('fallback', 409, 'Extension fallback failed.', previous: $e);
                }
            }
        }

        return $operation;
    }
}
