<?php

declare(strict_types=1);

namespace Flex\Runtime\Tenancy;

use Flex\Kernel\Identifiers\UuidV7;
use Flex\Kernel\Json\JcsCanonicalizer;
use Flex\Runtime\FileSecrets;
use Flex\Runtime\Wire\MountedWireKeys;
use Flex\Wire\Client\CurlWireTransport;
use Flex\Wire\Client\WireDeadlineBudget;
use Flex\Wire\Client\WireDeadlineClass;
use Flex\Wire\Signing\WireSignatureVerifier;
use Flex\Wire\Signing\WireSigner;
use Flex\Wire\WireRequest;
use Illuminate\Http\Request;
use Tenant\Exceptions\Context\ContextDenied;

/** Exchange a single request-bound challenge with the configured authorization authority. */
final class CellAdmissionExchange
{
    /** @var array<string, MountedWireKeys> */
    private array $keysByDir = [];

    public function __construct(
        private readonly JcsCanonicalizer $jcs,
        private readonly string $domain,
        private readonly string $signatureHeader,
        private readonly string $authority,
        private readonly string $scopeNoun,
        private readonly string|false $origin,
        private readonly string|false $ca,
        private readonly bool $local,
    ) {}

    /** @return array<string, string> */
    public static function fingerprint(Request $request): array
    {
        $parts = [
            'method' => $request->getRealMethod(), 'path' => $request->getPathInfo(),
            'query_sha256' => hash('sha256', (string) $request->server->get('QUERY_STRING')),
            'body_sha256' => hash('sha256', $request->getContent()),
            'if_match_sha256' => hash('sha256', json_encode($request->headers->all('If-Match'), JSON_THROW_ON_ERROR)),
            'idempotency_key_sha256' => hash('sha256', json_encode($request->headers->all('Idempotency-Key'), JSON_THROW_ON_ERROR)),
        ];

        return $parts + ['request_sha256' => hash('sha256', implode("\n", $parts))];
    }

    /** @return array<string, mixed> */
    public function verify(
        Request $request, CellTenantBinding $tenant, string $issuer, string $endpoint, string $dir,
        string $permission, WireDeadlineBudget $budget, bool $additionalPermissions = false,
    ): array {
        $authority = $this->authority;
        $scope = $request->header($this->domain.'-'.ucfirst($this->scopeNoun).'-Id');
        $role = $request->header($this->domain.'-Active-Role');
        $rawAuthorization = $request->header('Authorization');
        $authorization = is_string($rawAuthorization) ? $rawAuthorization : '';
        $keys = $this->keysByDir[$dir] ??= new MountedWireKeys(new FileSecrets($dir));
        $issued = (int) (microtime(true) * 1000);
        $nonce = bin2hex(random_bytes(32));
        $fingerprint = self::fingerprint($request);
        $body = $this->jcs->canonicalizeValue($fingerprint + [
            'issuer' => $issuer, 'audience' => $authority, 'issued_ms' => $issued, 'expires_ms' => $issued + 3000,
            'nonce' => $nonce, 'credential_sha256' => hash('sha256', substr($authorization, 7)),
            'account_id' => $tenant->accountId, $this->scopeNoun.'_id' => $scope, 'role_id' => $role,
            'resource_ref' => $tenant->resourceRef, 'incarnation' => $tenant->incarnation,
            'recovery_generation' => $tenant->recoveryGeneration,
        ], zeroFloat: true);
        $response = $this->transport()->send(new WireRequest('POST', $endpoint, [
            'Authorization' => $authorization, 'Accept' => 'application/json', 'Content-Type' => 'application/json',
            $this->signatureHeader => (new WireSigner($keys))->sign($issuer, "{$this->domain}:{$issuer}:challenge:v1\n".$body),
        ], $body), $authority, $budget->outboundMs(WireDeadlineClass::Standard));

        $signatures = $response->headers[strtolower($this->signatureHeader)] ?? [];
        $signatureList = is_array($signatures) ? $signatures : [$signatures];
        if ($response->status !== 200 || count($signatureList) !== 1 || strlen($response->body) > 4096
            || $this->jcs->canonicalize($response->body, zeroFloat: true) !== $response->body) {
            throw new ContextDenied;
        }
        (new WireSignatureVerifier($keys))->verify($authority, $signatureList[0], "{$this->domain}:{$issuer}:proof:v1\n".$response->body);
        $proof = json_decode($response->body, true, flags: JSON_THROW_ON_ERROR);
        if (! is_array($proof) || count($proof) !== ($additionalPermissions ? 10 : 9) || ($proof['issuer'] ?? null) !== $authority
            || ($proof['audience'] ?? null) !== $issuer || ($proof['permission'] ?? null) !== $permission
            || preg_match('/\A[a-z][a-z0-9_]{1,63}\z/', is_string($proof['active_role_slug'] ?? null) ? $proof['active_role_slug'] : '') !== 1
            || ($proof['nonce'] ?? null) !== $nonce || ($proof['challenge_sha256'] ?? null) !== hash('sha256', $body)
            || ! is_int($proof['expires_ms'] ?? null) || $proof['expires_ms'] > $issued + 3000
            || $proof['expires_ms'] <= microtime(true) * 1000 || ! UuidV7::isValid(is_string($proof['actor_id'] ?? null) ? $proof['actor_id'] : '')) {
            throw new ContextDenied;
        }

        /** @var array<string, mixed> $proof */
        return $proof;
    }

    private function transport(): CurlWireTransport
    {
        $origin = $this->origin;
        $ca = $this->ca;
        $isLocalHttp = $this->local
            && is_string($origin)
            && preg_match('#\Ahttp://(?:'.preg_quote($this->authority, '#').'-http|127\.0\.0\.1|localhost)(?::[0-9]{1,5})?\z#', $origin) === 1;
        if (! $isLocalHttp && (! is_string($origin) || preg_match('#\Ahttps://[a-zA-Z0-9.-]+(?::[0-9]{1,5})?\z#', $origin) !== 1
            || ! is_string($ca) || ! str_starts_with($ca, '/') || ! is_file($ca))) {
            throw new ContextDenied;
        }

        // CurlWireTransport pins the peer, verifies the hostname and disallows proxies and redirects.
        return new CurlWireTransport([$this->authority => $origin],
            caFile: $isLocalHttp ? null : $ca, maxResponseBytes: 4096);
    }
}
