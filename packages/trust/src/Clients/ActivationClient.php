<?php

declare(strict_types=1);

namespace FlexCMS\Trust\Clients;

use FlexCMS\Trust\Clients\Contracts\ClientHttpTransport;
use FlexCMS\Trust\Clients\Data\ActivationLookup;
use FlexCMS\Trust\Clients\Data\ActivationProof;
use FlexCMS\Trust\Clients\Data\ActivationRequest;
use FlexCMS\Trust\Clients\Data\SignedEnvelope;
use FlexCMS\Trust\Verify\CanonicalJson;
use FlexCMS\Trust\Verify\TrustException;

final readonly class ActivationClient
{
    public function __construct(
        private string $issuerBaseUrl,
        private ClientHttpTransport $transport,
    ) {}

    public function activate(ActivationRequest $request, ActivationProof $proof): SignedEnvelope
    {
        $nonce = bin2hex(random_bytes(16));
        $signInput = "activate\0{$request->activationId}\0{$request->installationId}\0{$request->intentHash}\0{$nonce}";
        $payload = [
            'activationId' => $request->activationId,
            'installationId' => $request->installationId,
            'product' => $request->product,
            'profile' => $request->profile,
            'domain' => $request->domain,
            'intentHash' => $request->intentHash,
            'protocolVersion' => $request->protocolVersion,
            'installPubKey' => $proof->installPubKeyB64,
            'nonce' => $nonce,
            'proofSignature' => $proof->signChallenge($signInput),
        ];
        if ($request->stage1CommitToken !== null && $request->stage1CommitToken !== '') {
            $payload['stage1CommitToken'] = $request->stage1CommitToken;
        }

        $headers = [
            'Content-Type' => 'application/json',
            'Accept' => 'application/json',
            'X-Activation-Key' => $proof->activationKey,
            'X-Installation-Id' => $request->installationId,
            'X-Domain' => $request->domain,
        ];
        if ($request->dropAfterCommit) {
            $headers['X-Test-Drop-After-Commit'] = '1';
        }

        $response = $this->transport->request(
            method: 'POST',
            url: rtrim($this->issuerBaseUrl, '/').'/v1/activations',
            headers: $headers,
            body: CanonicalJson::encode($payload),
        );

        return $this->parseActivationResponse($response['status'], $response['body']);
    }

    public function lookup(string $activationId, ActivationProof $proof, string $domain): ActivationLookup
    {
        $nonce = bin2hex(random_bytes(16));
        $signInput = "lookup\0{$activationId}\0{$proof->installationId}\0{$proof->intentHash}\0{$nonce}";

        $headers = [
            'Accept' => 'application/json',
            'X-Activation-Key' => $proof->activationKey,
            'X-Installation-Id' => $proof->installationId,
            'X-Domain' => $domain,
            'X-Intent-Hash' => $proof->intentHash,
            'X-Install-PubKey' => $proof->installPubKeyB64,
            'X-Proof-Nonce' => $nonce,
            'X-Proof-Signature' => $proof->signChallenge($signInput),
        ];
        if ($proof->stage1CommitToken !== null && $proof->stage1CommitToken !== '') {
            $headers['X-Stage1-Commit-Token'] = $proof->stage1CommitToken;
        }

        $response = $this->transport->request(
            method: 'GET',
            url: rtrim($this->issuerBaseUrl, '/').'/v1/activations/'.rawurlencode($activationId),
            headers: $headers,
        );

        $status = $response['status'];
        if ($status === 404) {
            return new ActivationLookup(found: false, httpStatus: 404, outcomeCode: 'activation_not_found');
        }

        if ($status === 200) {
            $envelope = $this->parseActivationResponse($status, $response['body']);

            return new ActivationLookup(
                found: true,
                httpStatus: 200,
                outcomeCode: $envelope->outcomeCode,
                envelope: $envelope,
            );
        }

        $this->throwForErrorStatus($status, $response['body']);
    }

    private function parseActivationResponse(int $status, string $body): SignedEnvelope
    {
        if ($status !== 200 && $status !== 201) {
            $this->throwForErrorStatus($status, $body);
        }

        try {
            $decoded = CanonicalJson::decodeStrict($body);
        } catch (TrustException $e) {
            throw new ClientException('activation', 'invalid_publisher_response', 'Publisher returned invalid JSON.', 'retry_lookup', [], $e);
        }

        if (! is_array($decoded) || ! isset($decoded['receiptEnvelope']) || ! is_string($decoded['receiptEnvelope'])) {
            throw new ClientException('activation', 'missing_receipt_envelope', 'Publisher response missing signed receiptEnvelope.', 'retry_lookup');
        }

        $outcomeCode = isset($decoded['outcome']) && is_string($decoded['outcome']) ? $decoded['outcome'] : 'activated';

        return new SignedEnvelope(
            rawBytes: $decoded['receiptEnvelope'],
            httpStatus: $status,
            outcomeCode: $outcomeCode,
        );
    }

    private function throwForErrorStatus(int $status, string $body): never
    {
        $errorCode = match ($status) {
            401 => 'activation_unauthorized',
            403 => 'activation_forbidden',
            409 => 'activation_conflict',
            422 => 'activation_invalid_request',
            default => 'publisher_http_error',
        };
        $message = "Publisher rejected activation request with HTTP {$status}.";

        if ($body !== '') {
            try {
                $decoded = CanonicalJson::decodeStrict($body);
                if (is_array($decoded)) {
                    if (isset($decoded['errorCode']) && is_string($decoded['errorCode']) && $decoded['errorCode'] !== '') {
                        $errorCode = $decoded['errorCode'];
                    }
                    if (isset($decoded['message']) && is_string($decoded['message']) && $decoded['message'] !== '') {
                        $message = $decoded['message'];
                    }
                }
            } catch (TrustException) {
                // Keep generic message
            }
        }

        $action = match ($status) {
            401, 403 => 'verify_activation_key_and_domain',
            409 => 'resolve_intent_or_clone_conflict_do_not_rebind',
            default => 'inspect_publisher_error_and_retry',
        };

        throw new ClientException(
            stage: 'activation',
            errorCode: $errorCode,
            message: $message,
            operatorAction: $action,
            context: ['httpStatus' => $status],
        );
    }
}
