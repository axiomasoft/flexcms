<?php

declare(strict_types=1);

namespace FlexCMS\Bootstrapper;

use FlexCMS\Trust\Clients\Contracts\ClientHttpTransport;

final class HttpTransport implements ClientHttpTransport
{
    /** @var callable(string, string, array<string, string>, ?string, int, int): array{status: int, body: string, headers: array<string, string>} */
    private $handler;

    /**
     * @param  (callable(string, string, array<string, string>, ?string, int, int): array{status: int, body: string, headers: array<string, string>})|null  $handler
     */
    public function __construct(?callable $handler = null)
    {
        $this->handler = $handler ?? $this->curlRequest(...);
    }

    /**
     * @param  array<string, string>  $headers
     * @return array{status: int, body: string, headers: array<string, string>}
     */
    public function request(
        string $method,
        string $url,
        array $headers = [],
        ?string $body = null,
        int $timeoutSeconds = 15,
        int $maxBytes = 2_097_152,
    ): array {
        return ($this->handler)($method, $url, $headers, $body, $timeoutSeconds, $maxBytes);
    }

    /**
     * @param  array<string, string>  $headers
     * @return array{status: int, body: string, headers: array<string, string>}
     */
    private function curlRequest(
        string $method,
        string $url,
        array $headers,
        ?string $body,
        int $timeoutSeconds,
        int $maxBytes,
    ): array {
        $ch = curl_init($url);
        if ($ch === false) {
            throw new BootstrapException('network', 'curl_init_failed', 'Unable to initialize cURL session.', 'check_curl_extension');
        }

        $formattedHeaders = [];
        foreach ($headers as $k => $v) {
            $formattedHeaders[] = "{$k}: {$v}";
        }

        $responseHeaders = [];
        $buffer = '';
        $exceeded = false;

        $upperMethod = strtoupper(trim($method));
        if ($upperMethod === '') {
            throw new BootstrapException('network', 'invalid_http_method', 'HTTP method must not be empty.', 'fix_http_request');
        }

        curl_setopt_array($ch, [
            CURLOPT_CUSTOMREQUEST => $upperMethod,
            CURLOPT_HTTPHEADER => $formattedHeaders,
            CURLOPT_RETURNTRANSFER => false,
            CURLOPT_TIMEOUT => $timeoutSeconds,
            CURLOPT_CONNECTTIMEOUT => min(10, $timeoutSeconds),
            CURLOPT_FOLLOWLOCATION => false,
            CURLOPT_SSL_VERIFYPEER => true,
            CURLOPT_SSL_VERIFYHOST => 2,
            CURLOPT_HEADERFUNCTION => static function ($curl, string $line) use (&$responseHeaders): int {
                $len = strlen($line);
                $parts = explode(':', $line, 2);
                if (count($parts) === 2) {
                    $responseHeaders[strtolower(trim($parts[0]))] = trim($parts[1]);
                }

                return $len;
            },
            CURLOPT_WRITEFUNCTION => static function ($curl, string $chunk) use (&$buffer, &$exceeded, $maxBytes): int {
                if (strlen($buffer) + strlen($chunk) > $maxBytes) {
                    $exceeded = true;

                    return 0;
                }
                $buffer .= $chunk;

                return strlen($chunk);
            },
        ]);

        if ($body !== null) {
            curl_setopt($ch, CURLOPT_POSTFIELDS, $body);
        }

        $ok = curl_exec($ch);
        $errno = curl_errno($ch);
        $status = curl_getinfo($ch, CURLINFO_RESPONSE_CODE);
        unset($ch);

        if ($exceeded) {
            throw new BootstrapException(
                'network',
                'response_budget_exceeded',
                "HTTP response exceeded maximum byte budget ({$maxBytes} bytes).",
                'verify_catalog_and_retry',
            );
        }

        if ($ok === false || $errno !== 0 || $status === 0) {
            throw new BootstrapException(
                'network',
                'network_response_lost',
                "HTTP request failed or response lost (curl errno {$errno}).",
                'reconcile_previous_request_before_retry',
                ['errno' => $errno],
            );
        }

        return [
            'status' => $status,
            'body' => $buffer,
            'headers' => $responseHeaders,
        ];
    }
}
