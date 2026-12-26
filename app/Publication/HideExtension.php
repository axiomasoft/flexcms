<?php

declare(strict_types=1);

namespace App\Publication;

use FlexCMS\Publication\Contracts\GenerationRepository;
use FlexCMS\Publication\Data\FallbackRequest;
use FlexCMS\Publication\Data\PublicationReceipt;
use FlexCMS\Publication\Data\PublishInput;
use FlexCMS\Publication\Exceptions\PublicationException;
use FlexCMS\Publication\Internal\PublicationAuthorizer;
use FlexCMS\Publication\PrepareExtensionFallback;
use FlexCMS\Publication\Publish;
use FlexCMS\Sites\SiteScope;
use FlexCMS\Sites\Viewer;

/**
 * Host coordinator invoked by Extensions::DisablePackage (C5/C9/T17 handoff):
 * checks for an already-committed authorized receipt by operationKey BEFORE checking active head (T11-R1-14),
 * otherwise runs PrepareExtensionFallback -> Publish using ONLY the bounded fallback candidate.
 */
final readonly class HideExtension
{
    public function __construct(
        private PrepareExtensionFallback $prepareFallback,
        private Publish $publish,
        private ?GenerationRepository $generations = null,
        private PublicationAuthorizer $authorizer = new PublicationAuthorizer(),
    ) {}

    public function handle(SiteScope $scope, Viewer $viewer, FallbackRequest $request): PublicationReceipt
    {
        $principal = $this->authorizer->assertAllowed($scope, $viewer, 'extensions_disable');

        // T11-R1-14: Recognize an already-accepted idempotent attempt BEFORE PrepareExtensionFallback checks baseGeneration!
        $generations = $this->generations ?? app(GenerationRepository::class);
        $prior = $generations->findReceiptByOperationKey($scope, $request->operationKey);
        if ($prior !== null) {
            if ($prior['subject_id'] !== $principal->principalId()) {
                throw new PublicationException('receipt_owner_mismatch', 403, 'Receipt belongs to a different principal.');
            }
            $priorManifest = is_array($prior['manifest'] ?? null) ? $prior['manifest'] : [];
            $priorFallback = is_array($priorManifest['fallbackPackages'] ?? null) ? $priorManifest['fallbackPackages'] : [];
            if (
                $prior['base_generation'] !== $request->expectedGeneration
                || ($priorFallback[$request->package] ?? null) !== $request->fallbackVariant
            ) {
                throw new PublicationException(
                    'idempotency_conflict',
                    409,
                    'Operation key already used with different extension fallback request.',
                    ['operationKey' => $request->operationKey],
                );
            }

            return new PublicationReceipt(
                operationKey: $prior['operation_key'],
                generation: (int) $prior['generation'],
                baseGeneration: $prior['base_generation'],
                revisions: [],
                manifestHash: $prior['manifest_hash'],
                impactHash: $prior['impact_hash'],
                eventId: $prior['event_id'],
                replayed: true,
            );
        }

        $candidate = $this->prepareFallback->handle($scope, $viewer, $request);

        return $this->publish->handle(
            $scope,
            $viewer,
            PublishInput::fromCandidate($candidate, $request->operationKey),
        );
    }
}
