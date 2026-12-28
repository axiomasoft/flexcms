<?php

declare(strict_types=1);

namespace Tests\Issuer;

use DateTimeImmutable;
use FlexCMS\Delivery\Trust\CanonicalJson;
use Tests\Support\Publisher\ActivationEndpoint;
use Tests\Support\Publisher\DeliveryEndpoint;
use Tests\Support\Publisher\PublisherKeyring;
use Tests\Support\Publisher\PublisherStore;

final readonly class Router
{
    private ActivationEndpoint $activationEndpoint;

    private DeliveryEndpoint $deliveryEndpoint;

    public function __construct(
        PublisherStore $store,
        PublisherKeyring $keyring,
        int $deliveryTtlSeconds = 600,
        ?DateTimeImmutable $fixedNow = null,
    ) {
        $this->activationEndpoint = new ActivationEndpoint($store, $keyring, $fixedNow);
        $this->deliveryEndpoint = new DeliveryEndpoint($store, $keyring, $deliveryTtlSeconds, $fixedNow);
    }

    /**
     * Dispatches HTTP request and returns exact HTTP status + body.
     *
     * @param  array<string, string>  $headers
     * @return array{status: int, rawBody: string, contentType: string, dropAfterCommit?: bool}
     */
    public function dispatch(string $method, string $path, array $headers, string $rawBody): array
    {
        $method = strtoupper($method);
        $normalizedHeaders = [];
        foreach ($headers as $k => $v) {
            $normalizedHeaders[strtolower($k)] = $v;
        }
        $cleanPath = parse_url($path, PHP_URL_PATH) ?: $path;

        if ($method === 'GET' && $cleanPath === '/health') {
            return $this->json(200, ['ok' => true, 'service' => 'flexcms-test-issuer']);
        }

        if ($method === 'POST' && $cleanPath === '/v1/activations') {
            $res = $this->activationEndpoint->post($normalizedHeaders, $rawBody);

            return $this->json($res['status'], $res['body'], (bool) ($res['dropAfterCommit'] ?? false));
        }

        if ($method === 'GET' && preg_match('#^/v1/activations/([^/]+)$#', $cleanPath, $m) === 1) {
            $res = $this->activationEndpoint->get(rawurldecode($m[1]), $normalizedHeaders);

            return $this->json($res['status'], $res['body']);
        }

        if ($method === 'GET' && preg_match('#^/v1/releases/([^/]+)$#', $cleanPath, $m) === 1) {
            $res = $this->deliveryEndpoint->getRelease(rawurldecode($m[1]), $normalizedHeaders);

            return $this->json($res['status'], $res['body']);
        }

        if ($method === 'POST' && $cleanPath === '/v1/deliveries') {
            $res = $this->deliveryEndpoint->issue($normalizedHeaders, $rawBody);

            return $this->json($res['status'], $res['body']);
        }

        if ($method === 'GET' && preg_match('#^/v1/artifacts/([^/]+)$#', $cleanPath, $m) === 1) {
            $res = $this->deliveryEndpoint->downloadArtifact(rawurldecode($m[1]), $normalizedHeaders);
            if (isset($res['rawBody'])) {
                return [
                    'status' => $res['status'],
                    'rawBody' => $res['rawBody'],
                    'contentType' => $res['contentType'] ?? 'application/octet-stream',
                ];
            }

            return $this->json($res['status'], $res['body'] ?? ['errorCode' => 'unknown']);
        }

        return $this->json(404, ['errorCode' => 'route_not_found', 'message' => 'Unknown publisher route.']);
    }

    /**
     * @param  array<string, mixed>  $data
     * @return array{status: int, rawBody: string, contentType: string, dropAfterCommit?: bool}
     */
    private function json(int $status, array $data, bool $dropAfterCommit = false): array
    {
        return [
            'status' => $status,
            'rawBody' => CanonicalJson::encode($data),
            'contentType' => 'application/json',
            'dropAfterCommit' => $dropAfterCommit,
        ];
    }
}
