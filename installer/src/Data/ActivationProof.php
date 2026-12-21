<?php

declare(strict_types=1);

namespace FlexCMS\Delivery\Bootstrap\Data;

final readonly class ActivationProof
{
    public function __construct(
        public string $activationKey,
        public string $installationId,
        public string $installPubKeyB64,
        public string $installSecretKeyB64,
        public string $intentHash,
        public ?string $stage1CommitToken = null,
    ) {}

    public function signChallenge(string $message): string
    {
        $secret = base64_decode($this->installSecretKeyB64, true);
        if ($secret === false || strlen($secret) !== SODIUM_CRYPTO_SIGN_SECRETKEYBYTES) {
            return '';
        }

        return base64_encode(sodium_crypto_sign_detached($message, $secret));
    }
}
