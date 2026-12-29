<?php

declare(strict_types=1);

namespace Chatom\Webhooks\Internal\Services;

use Chatom\Webhooks\Data\Secret;
use InvalidArgumentException;
use Packman\Attributes\Internal;
use SensitiveParameter;

/** Standard Webhooks v1 over the exact transmitted body bytes. */
#[Internal]
final class WebhookSignature
{
    public function sign(#[SensitiveParameter] Secret $secret, string $id, int $timestamp, string $body): string
    {
        $key = base64_decode(substr($secret->reveal(), 6), true);

        if ($key === false) {
            throw new InvalidArgumentException('secret_format');
        }

        return 'v1,'.base64_encode(hash_hmac(
            'sha256', $id.'.'.$timestamp.'.'.$body,
            $key, true,
        ));
    }

    public function header(
        #[SensitiveParameter] Secret $current,
        #[SensitiveParameter] ?Secret $previous,
        string $id,
        int $timestamp,
        string $body,
    ): string {
        $header = $this->sign($current, $id, $timestamp, $body);

        if ($previous instanceof Secret) {
            $header .= ' '.$this->sign($previous, $id, $timestamp, $body);
        }

        return $header;
    }
}
