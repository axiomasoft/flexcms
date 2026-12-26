<?php

declare(strict_types=1);

namespace FlexCMS\Delivery\Bootstrap;

final class SecretScrubber
{
    /** @var list<string> */
    private array $secrets = [];

    /**
     * @param  list<string>  $secrets
     */
    public function __construct(array $secrets = [])
    {
        foreach ($secrets as $secret) {
            $this->register($secret);
        }
    }

    public function register(?string $secret): void
    {
        if ($secret === null || $secret === '') {
            return;
        }
        if (! in_array($secret, $this->secrets, true)) {
            $this->secrets[] = $secret;
        }
    }

    public function scrub(string $text): string
    {
        $out = $text;
        foreach ($this->secrets as $secret) {
            $out = str_replace($secret, '[REDACTED]', $out);
            $encoded = urlencode($secret);
            if ($encoded !== $secret) {
                $out = str_replace($encoded, '[REDACTED]', $out);
            }
            $b64 = base64_encode($secret);
            if ($b64 !== '' && strlen($secret) >= 6) {
                $out = str_replace($b64, '[REDACTED]', $out);
            }
        }

        // Scrub generic authorization / password patterns
        $out = (string) preg_replace('/(Authorization:\s*Bearer\s+)[^\s"\']+/i', '$1[REDACTED]', $out);
        $out = (string) preg_replace('/(X-Activation-Key:\s*)[^\s"\']+/i', '$1[REDACTED]', $out);
        $out = (string) preg_replace('/(password=)[^\s;&"\']+/i', '$1[REDACTED]', $out);

        return $out;
    }

    /**
     * @param  array<string, mixed>  $data
     * @return array<string, mixed>
     */
    public function scrubArray(array $data): array
    {
        $out = [];
        foreach ($data as $k => $v) {
            $lk = strtolower((string) $k);
            if (str_contains($lk, 'password') || str_contains($lk, 'secret') || str_contains($lk, 'activationkey')
                || str_contains($lk, 'activation_key') || str_contains($lk, 'privatekey') || $lk === 'appkey'
                || $lk === 'authorization') {
                $out[$k] = '[REDACTED]';

                continue;
            }
            if (is_string($v)) {
                $out[$k] = $this->scrub($v);
            } elseif (is_array($v)) {
                $out[$k] = $this->scrubArray($v);
            } else {
                $out[$k] = $v;
            }
        }

        return $out;
    }
}
