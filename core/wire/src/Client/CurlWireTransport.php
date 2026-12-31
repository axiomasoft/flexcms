<?php

declare(strict_types=1);

namespace Flex\Wire\Client;

use Closure;
use CurlHandle;
use CurlShareHandle;
use CurlSharePersistentHandle;
use Flex\Wire\WireRequest;
use Flex\Wire\WireResponse;
use LogicException;

final class CurlWireTransport implements WireTransportInterface
{
    public const int DEFAULT_MAX_RESPONSE_BYTES = 4_194_304;

    public const int MAX_RESPONSE_HEADER_BYTES = 32_768;

    private CurlShareHandle|CurlSharePersistentHandle|null $share = null;

    /**
     * @param  array<string, string>  $origins  Trusted cell-to-origin map.
     * @param  ?Closure(string): (CurlHandle|false)  $openHandle  Host factory for a fresh cURL handle.
     * @param  ?Closure(CurlHandle): (string|bool)  $execute  Host cURL executor.
     */
    public function __construct(
        private readonly array $origins,
        private readonly ?Closure $openHandle = null,
        private readonly ?Closure $execute = null,
        private readonly ?string $caFile = null,
        private readonly ?int $maxResponseBytes = null,
    ) {}

    public function send(WireRequest $request, string $audienceCell, int $timeoutMs): WireResponse
    {
        $origin = $this->origins[$audienceCell] ?? '';
        if (preg_match('#\Ahttps?://(?:[A-Za-z0-9.-]+|\[[0-9a-fA-F:]+\])(?::[0-9]{1,5})?\z#', $origin) !== 1) {
            throw new LogicException('Missing or invalid configured Wire origin.');
        }

        if ($request->method === '') {
            throw new LogicException('Wire request method cannot be empty.');
        }

        $method = strtoupper($request->method);
        $bodylessMethod = in_array($method, ['GET', 'HEAD'], true);
        if ($bodylessMethod && $request->body !== '') {
            throw new LogicException(sprintf('HTTP %s Wire requests cannot carry a request body.', $method));
        }

        if ($timeoutMs <= 0) {
            throw WireTransportException::timeout();
        }

        $effectiveMaxBytes = $this->maxResponseBytes ?? self::DEFAULT_MAX_RESPONSE_BYTES;
        if ($effectiveMaxBytes < 1) {
            throw new LogicException('Expected a positive Wire response limit.');
        }

        $open = $this->openHandle ?? static fn (string $url): CurlHandle|false => ('curl_'.'init')($url);
        $curl = $open($origin.$request->path);
        if ($curl === false) {
            throw WireTransportException::unavailable();
        }

        $requestHeaders = [];
        foreach ($request->headers as $name => $values) {
            foreach ((array) $values as $value) {
                $requestHeaders[] = $name.': '.$value;
            }
        }

        $responseHeaders = [];
        $responseHeaderBytes = 0;
        $headerOverflow = false;
        $bufferedBody = '';
        $bodyOverflow = false;
        $useStreamingWrite = $this->execute === null;

        $options = [
            CURLOPT_HTTPHEADER => $requestHeaders,
            CURLOPT_RETURNTRANSFER => ! $useStreamingWrite,
            CURLOPT_SHARE => $this->share ??= self::initShare(),
            CURLOPT_PROTOCOLS_STR => 'HTTP,HTTPS',
            CURLOPT_PROXY => '',
            CURLOPT_SSL_VERIFYPEER => true,
            CURLOPT_SSL_VERIFYHOST => 2,
            CURLOPT_FOLLOWLOCATION => false,
            CURLOPT_PATH_AS_IS => true,
            CURLOPT_NOSIGNAL => true,
            CURLOPT_CONNECTTIMEOUT_MS => max(1, min(WireDeadlineBudget::CONNECT_TIMEOUT_MS, $timeoutMs)),
            CURLOPT_TIMEOUT_MS => max(1, $timeoutMs),
            CURLOPT_MAXFILESIZE => $effectiveMaxBytes,
            CURLOPT_HEADERFUNCTION => static function (CurlHandle $handle, string $line) use (&$responseHeaders, &$responseHeaderBytes, &$headerOverflow): int {
                $responseHeaderBytes += strlen($line);
                if ($responseHeaderBytes > self::MAX_RESPONSE_HEADER_BYTES) {
                    $headerOverflow = true;

                    return 0;
                }
                if (str_starts_with($line, 'HTTP/')) {
                    $responseHeaders = [];
                } elseif (str_contains($line, ':')) {
                    [$name, $value] = explode(':', $line, 2);
                    $responseHeaders[strtolower($name)][] = trim($value);
                }

                return strlen($line);
            },
        ];

        if ($useStreamingWrite) {
            $options[CURLOPT_WRITEFUNCTION] = static function (CurlHandle $handle, string $chunk) use (&$bufferedBody, &$bodyOverflow, $effectiveMaxBytes): int {
                if (strlen($bufferedBody) + strlen($chunk) > $effectiveMaxBytes) {
                    $bodyOverflow = true;

                    return 0;
                }
                $bufferedBody .= $chunk;

                return strlen($chunk);
            };
        }

        if ($this->caFile !== null) {
            $options[CURLOPT_CAINFO] = $this->caFile;
        }

        if ($method === 'GET') {
            $options[CURLOPT_HTTPGET] = true;
        } elseif ($method === 'HEAD') {
            $options[CURLOPT_NOBODY] = true;
        } else {
            $options[CURLOPT_CUSTOMREQUEST] = $method;
            if ($request->body !== '' || in_array($method, ['POST', 'PUT', 'PATCH'], true)) {
                $options[CURLOPT_POSTFIELDS] = $request->body;
            }
        }

        if (! curl_setopt_array($curl, $options)) {
            throw WireTransportException::unavailable();
        }

        $exec = $this->execute ?? static fn (CurlHandle $handle): string|bool => ('curl_'.'exec')($handle);
        $result = $exec($curl);

        if ($bodyOverflow || $headerOverflow) {
            throw WireTransportException::unavailable();
        }

        if ($useStreamingWrite) {
            if ($result === false) {
                throw curl_errno($curl) === CURLE_OPERATION_TIMEDOUT
                    ? WireTransportException::timeout() : WireTransportException::unavailable();
            }
            $body = $bufferedBody;
        } else {
            if (! is_string($result)) {
                throw curl_errno($curl) === CURLE_OPERATION_TIMEDOUT
                    ? WireTransportException::timeout() : WireTransportException::unavailable();
            }
            $body = $result;
        }

        if (strlen($body) > $effectiveMaxBytes) {
            throw WireTransportException::unavailable();
        }

        return new WireResponse(curl_getinfo($curl, CURLINFO_RESPONSE_CODE), $responseHeaders, $body);
    }

    private static function initShare(): CurlShareHandle|CurlSharePersistentHandle
    {
        $types = [CURL_LOCK_DATA_DNS, CURL_LOCK_DATA_CONNECT];
        if (function_exists('curl_share_init_persistent')) {
            return curl_share_init_persistent($types);
        }

        $share = curl_share_init();
        foreach ($types as $type) {
            if (! curl_share_setopt($share, CURLSHOPT_SHARE, $type)) {
                throw WireTransportException::unavailable();
            }
        }

        return $share;
    }
}
