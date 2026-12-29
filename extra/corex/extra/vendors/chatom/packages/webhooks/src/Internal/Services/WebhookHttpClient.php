<?php

declare(strict_types=1);

namespace Chatom\Webhooks\Internal\Services;

use Chatom\Spaces\Data\SpaceId;
use Chatom\Webhooks\Contracts\WebhookSecretStore;
use Chatom\Webhooks\Data\WebhookEndpointId;
use Chatom\Webhooks\Internal\Settings\WebhookDeliveryPolicy;
use Chatom\Webhooks\Internal\Support\StoredValue;
use Chatom\Webhooks\Models\Internal\WebhookDelivery;
use Chatom\Webhooks\Models\Internal\WebhookEndpoint;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\Http;
use Packman\Attributes\Internal;
use RuntimeException;

/**
 * Signs and sends webhook payloads over HTTPS with DNS-pinned cURL options,
 * deadline enforcement, response size caps, and same-origin 307/308 redirect checks.
 */
#[Internal]
final readonly class WebhookHttpClient
{
    private const int MAX_RESPONSE_BYTES = 65536;

    public function __construct(
        private WebhookDeliveryPolicy $policy,
        private DeliveryGate $gate,
        private WebhookSecretStore $secrets,
        private WebhookSignature $signature,
    ) {}

    public function send(
        WebhookDelivery $delivery,
        WebhookEndpoint $endpoint,
        SpaceId $space,
        string $body,
        EgressDecision $decision,
    ): Response|EgressDecision {
        $url = StoredValue::string($decision->url);
        $host = StoredValue::string($decision->host);
        $port = (int) $decision->port;
        $pin = StoredValue::string($decision->pin);
        $redirects = 0;
        $limit = $this->policy->maxRedirects;
        $deadline = microtime(true) + max(1, $this->policy->timeout);

        $currentEndpoint = $endpoint->newQuery()->find($endpoint->getKey());
        $denial = $this->currentDenial($delivery, $endpoint, $currentEndpoint);

        if ($denial !== null) {
            return EgressDecision::deny($denial);
        }

        $at = now()->toDateTimeImmutable();
        $endpointId = StoredValue::string($endpoint->getKey());
        $endpointRef = WebhookEndpointId::from($endpointId);
        $current = $this->secrets->current($space, $endpointRef);
        $headers = [
            'webhook-id' => StoredValue::string($delivery->event_id),
            'webhook-timestamp' => (string) $at->getTimestamp(),
            'webhook-signature' => $this->signature->header(
                current: $current,
                previous: $this->secrets->previous($space, $endpointRef, $at),
                id: StoredValue::string($delivery->event_id),
                timestamp: $at->getTimestamp(),
                body: $body,
            ),
            'chatom-delivery-id' => StoredValue::string($delivery->getKey()),
            'chatom-endpoint-revision' => $delivery->destination_revision ?? ($endpointId.':'.$endpoint->revision),
            'chatom-key-version' => (string) $current->version(),
        ];

        // Re-check endpoint grant after external secret-store IO before the first POST.
        $currentEndpoint = $endpoint->newQuery()->find($endpoint->getKey());
        $denial = $this->currentDenial($delivery, $endpoint, $currentEndpoint);

        if ($denial !== null) {
            return EgressDecision::deny($denial);
        }

        while (true) {
            $remaining = $deadline - microtime(true);

            if ($remaining <= 0) {
                throw new RuntimeException('Webhook request deadline exceeded.');
            }

            $response = $this->post(
                body: $body,
                headers: $headers,
                url: $url,
                host: $host,
                port: $port,
                pin: $pin,
                timeoutSeconds: max(1, (int) ceil($remaining)),
            );

            if (! $this->isRedirect($response)) {
                return $response;
            }

            $status = $response->status();

            // 301/302/303 would re-send the signed body to a place the owner never configured.
            if (! in_array($status, [307, 308], true)) {
                return EgressDecision::deny('redirect_denied');
            }

            $redirects++;

            if ($redirects > $limit) {
                return EgressDecision::deny('redirect_limit');
            }

            $location = $response->header('Location');

            if ($location === '') {
                return EgressDecision::deny('redirect_denied');
            }

            $next = WebhookRedirectUrl::resolveReference(base: $url, reference: $location);

            if ($next === null || WebhookRedirectUrl::origin($next) === null || WebhookRedirectUrl::origin($next) !== WebhookRedirectUrl::origin($url)) {
                return EgressDecision::deny('redirect_denied');
            }

            $currentEndpoint = $endpoint->newQuery()->find($endpoint->getKey());
            $denial = $this->currentDenial($delivery, $endpoint, $currentEndpoint);

            if ($denial !== null || ! $currentEndpoint instanceof WebhookEndpoint) {
                return EgressDecision::deny($denial ?? 'endpoint_revoked');
            }

            $hop = $this->gate->egress(endpoint: $currentEndpoint, url: $next);

            if (! $hop->allowed || $hop->url === null) {
                return EgressDecision::deny($hop->reason ?? 'redirect_denied');
            }

            $url = $hop->url;
            $host = StoredValue::string($hop->host);
            $port = (int) $hop->port;
            $pin = StoredValue::string($hop->pin);
        }
    }

    /** @param array<string, string> $headers */
    private function post(
        string $body,
        array $headers,
        string $url,
        string $host,
        int $port,
        string $pin,
        ?int $timeoutSeconds = null,
    ): Response {
        $timeout = max(1, $timeoutSeconds ?? 10);
        $curl = [];

        // A literal address is already the URL curl will open. CURLOPT_RESOLVE cannot
        // express [ipv6]:port:[ipv6], and curl 8 rejects that entry before the POST.
        if (filter_var($host, FILTER_VALIDATE_IP) === false) {
            $curl[CURLOPT_RESOLVE] = [
                $host.':'.$port.':'.(str_contains($pin, ':') ? '['.$pin.']' : $pin),
            ];
        }

        $curl[CURLOPT_PROTOCOLS] = CURLPROTO_HTTPS;
        $curl[CURLOPT_REDIR_PROTOCOLS] = CURLPROTO_HTTPS;
        $curl[CURLOPT_MAXFILESIZE] = self::MAX_RESPONSE_BYTES;
        $curl[CURLOPT_NOPROGRESS] = false;
        $curl[CURLOPT_PROGRESSFUNCTION] = static fn (mixed $ch, int $downloadTotal, int $downloaded, int $uploadTotal, int $uploaded): int => ($downloadTotal > self::MAX_RESPONSE_BYTES || $downloaded > self::MAX_RESPONSE_BYTES) ? 1 : 0;

        $options = [
            'allow_redirects' => false,
            'verify' => true,
            // An omitted proxy option falls through to HTTPS_PROXY. The proxy resolves the
            // hostname itself, so CURLOPT_RESOLVE would no longer be the connection.
            'proxy' => '',
            'curl' => $curl,
        ];

        $response = Http::connectTimeout(min(5, $timeout))
            ->timeout($timeout)
            ->withOptions($options)
            ->withHeaders($headers)
            ->withBody($body, 'application/cloudevents+json; charset=utf-8')
            ->post($url);

        if (strlen($response->body()) > self::MAX_RESPONSE_BYTES) {
            throw new RuntimeException('Webhook response exceeded maximum allowed bytes.');
        }

        return $response;
    }

    private function isRedirect(Response $response): bool
    {
        return in_array($response->status(), [301, 302, 303, 307, 308], true);
    }

    private function currentDenial(
        WebhookDelivery $delivery,
        WebhookEndpoint $snapshotEndpoint,
        mixed $currentEndpoint,
    ): ?string {
        if (! $currentEndpoint instanceof WebhookEndpoint) {
            return 'endpoint_revoked';
        }

        $denial = $this->gate->denial(delivery: $delivery, endpoint: $currentEndpoint);

        if ($denial !== null) {
            return $denial;
        }

        if (($currentEndpoint->revision ?? 1) !== ($snapshotEndpoint->revision ?? 1)
            || $currentEndpoint->url !== $snapshotEndpoint->url
            || $currentEndpoint->egress_profile !== $snapshotEndpoint->egress_profile) {
            return 'destination_revised';
        }

        return null;
    }
}
