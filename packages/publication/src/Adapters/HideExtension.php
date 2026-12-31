<?php

declare(strict_types=1);

namespace Flex\Publication\Adapters;

use Flex\Foundation\Context\Contracts\Principal;
use Flex\Foundation\Context\ExecutionContext;
use Flex\Publication\Contracts\ReleaseRepository;
use Flex\Publication\Data\FallbackRequest;
use Flex\Publication\Data\PublishInput;
use Flex\Publication\Data\ReleaseReceipt;
use Flex\Publication\Exceptions\PublicationException;
use Flex\Publication\Internal\PublicationAuthorizer;
use Flex\Publication\PrepareExtensionFallback;
use Flex\Publication\PublishRelease;

final readonly class HideExtension
{
    public function __construct(
        private PrepareExtensionFallback $prepareFallback,
        private PublishRelease $publish,
        private ReleaseRepository $releases,
        private PublicationAuthorizer $authorizer = new PublicationAuthorizer,
    ) {}

    public function handle(ExecutionContext $scope, ?Principal $viewer, FallbackRequest $request): ReleaseReceipt
    {
        $principal = $this->authorizer->assertAllowed($scope, $viewer, 'disable');

        $prior = $this->releases->findReceiptByOperationKey($scope, $request->operationKey);
        if ($prior !== null) {
            if ($prior['subject_id'] !== $principal->principalId()) {
                throw new PublicationException('receipt_owner_mismatch', 403, 'Receipt belongs to a different principal.');
            }
            $priorManifest = is_array($prior['manifest'] ?? null) ? $prior['manifest'] : [];
            $priorFallback = is_array($priorManifest['fallbackPackages'] ?? null) ? $priorManifest['fallbackPackages'] : [];
            if (
                $prior['base_release_no'] !== $request->expectedReleaseNo
                || ($priorFallback[$request->package] ?? null) !== $request->fallbackVariant
            ) {
                throw new PublicationException(
                    'idempotency_conflict',
                    409,
                    'Operation key already used with different extension fallback request.',
                    ['operationKey' => $request->operationKey],
                );
            }

            return new ReleaseReceipt(
                operationKey: $prior['operation_key'],
                releaseNo: (int) $prior['release_no'],
                baseReleaseNo: $prior['base_release_no'],
                revisions: [],
                manifestHash: $prior['manifest_hash'],
                impactHash: $prior['impact_hash'],
                eventId: $prior['event_id'],
                replayed: true,
            );
        }

        if (! $viewer instanceof Principal) {
            throw new PublicationException('authentication_required', 401, 'Authenticated viewer is required.');
        }
        $candidate = $this->prepareFallback->handle($scope, $viewer, $request);

        return $this->publish->handle(
            $scope,
            $viewer,
            PublishInput::fromCandidate($candidate, $request->operationKey),
        );
    }
}
