<?php

declare(strict_types=1);

namespace FlexCMS\Foundation\Context\Internal;

use FlexCMS\Foundation\Context\Contracts\CurrentWorkScope;
use FlexCMS\Foundation\Context\Contracts\StoredWorkIssuer;
use FlexCMS\Foundation\Context\Data\StoredWorkProof;
use FlexCMS\Foundation\Context\Exceptions\ScopeContextMismatch;
use FlexCMS\Foundation\Data\Contracts\DataScopeCodec;
use FlexCMS\Foundation\Data\Data\DataScope;
use Illuminate\Contracts\Encryption\Encrypter;
use Packman\Attributes\Internal;
use Packman\Foundation\ApplicationLocator;

#[Internal]
final readonly class StoredWorkOrigins implements StoredWorkIssuer
{
    public function __construct(private CurrentWorkScope $current, private DataScopeCodec $codec) {}

    public function issue(DataScope $scope, string $owner, string $reference): StoredWorkProof
    {
        $this->current->assert($scope);

        return new StoredWorkProof(owner: $owner, reference: $reference, seal: $this->seal(scope: $scope, owner: $owner, reference: $reference));
    }

    public function verify(DataScope $scope, StoredWorkProof $proof): void
    {
        if (! hash_equals($this->seal(scope: $scope, owner: $proof->owner, reference: $proof->reference), $proof->seal)) {
            throw new ScopeContextMismatch('Unverified stored work provenance.');
        }
    }

    private function seal(DataScope $scope, string $owner, string $reference): string
    {
        $key = ApplicationLocator::current()->make(Encrypter::class)->getKey();

        return hash_hmac('sha256', json_encode(['corex.stored-work.v1', $owner, $reference, $this->codec->encode($scope)], JSON_THROW_ON_ERROR), $key);
    }
}
