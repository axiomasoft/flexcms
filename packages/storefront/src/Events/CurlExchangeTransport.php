<?php

declare(strict_types=1);

namespace FlexStore\Storefront\Events;

final readonly class CurlExchangeTransport implements ExchangeTransport
{
    public function send(string $method, string $url, array $headers, string $body, int $timeoutSeconds): array
    {
        $ch = curl_init($url);
        if ($ch === false) {
            throw DeliveryException::transient('transport_error');
        }

        $headerLines = [];
        foreach ($headers as $name => $value) {
            $headerLines[] = $name.': '.$value;
        }

        $upperMethod = strtoupper($method);
        if ($upperMethod === '') {
            throw DeliveryException::permanent('invalid_method');
        }

        $responseHeaders = [];
        curl_setopt_array($ch, [
            CURLOPT_CUSTOMREQUEST => $upperMethod,
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_FOLLOWLOCATION => false,
            CURLOPT_MAXREDIRS => 0,
            CURLOPT_CONNECTTIMEOUT => max(1, $timeoutSeconds),
            CURLOPT_TIMEOUT => max(1, $timeoutSeconds),
            CURLOPT_HTTPHEADER => $headerLines,
            CURLOPT_HEADERFUNCTION => static function (\CurlHandle $curl, string $line) use (&$responseHeaders): int {
                $len = strlen($line);
                $pos = strpos($line, ':');
                if ($pos !== false) {
                    $name = strtolower(trim(substr($line, 0, $pos)));
                    $val = trim(substr($line, $pos + 1));
                    if ($name !== '') {
                        $responseHeaders[$name] = $val;
                    }
                }

                return $len;
            },
        ]);

        if (strtoupper($method) === 'POST') {
            curl_setopt($ch, CURLOPT_POSTFIELDS, $body);
        }

        try {
            $raw = curl_exec($ch);
            $errno = curl_errno($ch);
            $status = curl_getinfo($ch, CURLINFO_RESPONSE_CODE);
            if ($raw === false || $errno !== 0 || $status < 100) {
                throw DeliveryException::transient('transport_error');
            }

            return [
                'status' => $status,
                'headers' => $responseHeaders,
                'body' => (string) $raw,
            ];
        } finally {
            curl_close($ch);
        }
    }
}
