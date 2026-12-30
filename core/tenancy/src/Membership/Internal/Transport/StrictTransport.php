<?php

declare(strict_types=1);

namespace FlexCMS\Tenancy\Membership\Internal\Transport;

use Closure;
use DateTimeImmutable;
use DateTimeZone;
use FlexCMS\Tenancy\Contracts\CentralApiClient;
use FlexCMS\Tenancy\Membership\Data\AccountListEntry;
use FlexCMS\Tenancy\Membership\Data\AccountsQuery;
use FlexCMS\Tenancy\Membership\Data\AvailableAccounts;
use FlexCMS\Tenancy\Membership\Data\MembershipQuery;
use FlexCMS\Tenancy\Membership\Data\MembershipSnapshot;
use FlexCMS\Tenancy\Membership\Data\RevokeMembershipReceipt;
use FlexCMS\Tenancy\Membership\Data\RevokeMembershipRequest;
use FlexCMS\Tenancy\Membership\Exceptions\CentralProtocolViolation;
use FlexCMS\Tenancy\Membership\Exceptions\CentralUnauthorized;
use FlexCMS\Tenancy\Membership\Exceptions\CentralUnavailable;
use FlexCMS\Tenancy\Membership\Exceptions\RevokeUncertain;
use FlexCMS\Tenancy\Membership\Laravel\MembershipSnapshotFactory;
use FlexCMS\Tenancy\Membership\Laravel\RevokeMembershipReceiptFactory;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Factory as HttpFactory;
use Illuminate\Http\Client\PendingRequest;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Str;
use Packman\Attributes\Internal;
use Throwable;

/** @internal Unregistered local transport, no default endpoints or authority writer. */
#[Internal]
final class StrictTransport implements CentralApiClient
{
    /** @var array<string, true> */
    private array $readRequests = [];

    /** @var array<string, string> */
    private array $revokeRequests = [];

    /** @var array<string, MembershipSnapshot> */
    private array $snapshots = [];

    /** @param Closure(): int $clock
     *  @param Closure(): (array{accountId: string, product: string}|null) $context
     * @param Closure(RevokeMembershipRequest):bool $removalPermission */
    public function __construct(
        private readonly HttpFactory $http,
        private readonly ?ChannelBinding $binding,
        private readonly string $accessToken,
        private readonly AccessTokenValidator $tokenValidator,
        private readonly Closure $clock,
        private readonly Closure $context,
        private readonly Closure $removalPermission,
    ) {}

    public function membershipFor(MembershipQuery $query): MembershipSnapshot
    {
        $http = $this->request(accountId: $query->accountId, product: $query->product, capability: 'membership.read');
        $binding = $this->binding ?? throw new CentralUnavailable('Qualified membership binding is absent.');

        if (isset($this->readRequests[$query->requestId])) {
            throw new CentralProtocolViolation('Read correlation ID must be fresh.');
        }
        $this->readRequests[$query->requestId] = true;

        try {
            // Explicit URI bytes avoid framework query/body ambiguity.
            $response = $http->get($binding->readUri.'?'.$query->wireQuery());
        } catch (ConnectionException) {
            throw new CentralUnavailable('Central membership read unavailable.');
        }
        $this->assertResponse(response: $response, revokeId: null);
        $snapshot = MembershipSnapshotFactory::fromPayload(StrictJson::namedObject($response->body()));
        $this->assertEcho(requestId: $query->requestId, identityId: $query->identityId, accountId: $query->accountId, product: $query->product, response: $snapshot);
        $key = $query->accountId.':'.$query->identityId.':'.$query->product;
        $previous = $this->snapshots[$key] ?? null;

        if ($previous !== null && (self::compare(left: $snapshot->revision, right: $previous->revision) < 0
            || self::compare(left: $snapshot->revokeGeneration, right: $previous->revokeGeneration) < 0
            || $snapshot->revision === $previous->revision && ($snapshot->state !== $previous->state
                || $snapshot->membershipId !== $previous->membershipId || $snapshot->revokeGeneration !== $previous->revokeGeneration))) {
            throw new CentralProtocolViolation('Regressed or conflicting snapshot history.');
        }
        $this->snapshots[$key] = $snapshot;

        return $snapshot;
    }

    public function revokeMembership(RevokeMembershipRequest $request): RevokeMembershipReceipt
    {
        // Actor is audit-only. This injected consumer permission decision is
        // required even when an acting identity or a service capability is present.
        if (! ($this->removalPermission)($request)) {
            throw new CentralUnauthorized('Consumer removal permission denied.');
        }
        $http = $this->request(accountId: $request->accountId, product: $request->product, capability: 'membership.revoke');
        $binding = $this->binding ?? throw new CentralUnavailable('Qualified membership binding is absent.');

        if (! $binding->deduplicationQualified) {
            throw new CentralUnavailable('Revoke idempotency profile is unqualified.');
        }
        $payload = $request->payload();
        $digest = hash('sha256', json_encode($payload, JSON_THROW_ON_ERROR));

        if (isset($this->revokeRequests[$request->requestId]) && $this->revokeRequests[$request->requestId] !== $digest) {
            throw new CentralProtocolViolation('Conflicting local revoke request ID reuse.');
        }
        $this->revokeRequests[$request->requestId] = $digest;

        try {
            $response = $http->post($binding->revokeUri, $payload);
        } catch (ConnectionException) {
            throw new RevokeUncertain($request->requestId);
        }
        $this->assertResponse(response: $response, revokeId: $request->requestId);
        $receipt = RevokeMembershipReceiptFactory::fromPayload(StrictJson::namedObject($response->body()));
        $this->assertEcho(requestId: $request->requestId, identityId: $request->identityId, accountId: $request->accountId, product: $request->product, response: $receipt);

        return $receipt;
    }

    /**
     * Internal, explicitly composed accounts-list read.  There is deliberately
     * no binding field, default URI, or provider registration for this profile
     * extension: the supplied URI must be the already-negotiated read URI.
     */
    public function accountsFor(AccountsQuery $query, string $accountsUri): AvailableAccounts
    {
        if ($this->binding === null || $accountsUri !== $this->binding->readUri) {
            throw new CentralUnavailable('Accepted accounts read URI is absent.');
        }

        $context = ($this->context)();

        if ($context === null || $context['product'] !== $query->product) {
            throw new CentralUnauthorized('Trusted tenant context mismatch.');
        }

        $http = $this->request(accountId: $context['accountId'], product: $query->product, capability: 'accounts.read');
        $requestId = Str::uuid()->toString();

        try {
            $response = $http->get($accountsUri.'?'.http_build_query([
                'identity_id' => $query->identityId,
                'product' => $query->product,
                'request_id' => $requestId,
            ], encoding_type: PHP_QUERY_RFC3986));
        } catch (ConnectionException) {
            throw new CentralUnavailable('Central accounts read unavailable.');
        }

        $this->assertResponse(response: $response, revokeId: null);

        return $this->accountsResult(payload: StrictJson::namedObject($response->body()), query: $query, requestId: $requestId);
    }

    private function request(string $accountId, string $product, string $capability): PendingRequest
    {
        $context = ($this->context)();

        if ($context === null || $context['accountId'] !== $accountId || $context['product'] !== $product) {
            throw new CentralUnauthorized('Trusted tenant context mismatch.');
        }

        if ($this->binding === null || $this->accessToken === '') {
            throw new CentralUnavailable('Supplied channel profile is absent.');
        }
        $now = ($this->clock)();
        $this->binding->assertUsable(accountId: $accountId, product: $product, now: $now);
        $this->tokenValidator->validate(token: $this->accessToken, binding: $this->binding, capability: $capability, now: $now);

        return $this->http->createPendingRequest()->acceptJson()->asJson()->withToken($this->accessToken)
            ->timeout(5)->connectTimeout(5)
            ->withOptions(['cert' => $this->binding->certificatePath, 'ssl_key' => $this->binding->keyPath, 'verify' => $this->binding->caPath, 'allow_redirects' => false])
            ->withHeaders(['Cache-Control' => 'no-store', 'X-CoreX-Membership-Profile' => 'corex-membership/1']);
    }

    private function assertResponse(Response $response, ?string $revokeId): void
    {
        $status = $response->status();

        if ($status === 401 || $status === 403) {
            throw new CentralUnauthorized('Central denied membership request.');
        }

        if ($status >= 500 || $status === 429) {
            if ($revokeId !== null) {
                throw new RevokeUncertain($revokeId);
            }

            throw new CentralUnavailable('Central read unavailable.');
        }

        if ($status !== 200 || $response->header('Cache-Control') !== 'no-store'
            || $response->header('X-CoreX-Membership-Profile') !== 'corex-membership/1'
            || strtolower(trim(explode(';', $response->header('Content-Type'))[0])) !== 'application/json'
            || $response->header('Age') !== '' || $response->header('ETag') !== '' || $response->header('Last-Modified') !== '') {
            throw new CentralProtocolViolation('Unexpected or cached membership response.');
        }
    }

    private function assertEcho(string $requestId, string $identityId, string $accountId, string $product, MembershipSnapshot|RevokeMembershipReceipt $response): void
    {
        if ($response->requestId !== $requestId || $response->identityId !== $identityId || $response->accountId !== $accountId || $response->product !== $product) {
            throw new CentralProtocolViolation('Membership response correlation/context mismatch.');
        }
    }

    /** @param array<string, mixed> $payload */
    private function accountsResult(array $payload, AccountsQuery $query, string $requestId): AvailableAccounts
    {
        $expected = ['accounts', 'identity_id', 'membership_version', 'observed_at', 'product', 'profile_version', 'request_id'];
        $keys = array_keys($payload);
        sort($keys);

        if ($keys !== $expected
            || $payload['profile_version'] !== 'corex-membership/1'
            || $payload['request_id'] !== $requestId
            || $payload['identity_id'] !== $query->identityId
            || $payload['product'] !== $query->product
            || ! is_string($payload['membership_version'])
            || ! is_string($payload['observed_at'])
            || ! is_array($payload['accounts'])) {
            throw new CentralProtocolViolation('Invalid accounts response envelope.');
        }

        if (preg_match('/^\d{4}-\d{2}-\d{2}T\d{2}:\d{2}:\d{2}(?:\.\d+)?Z$/D', $payload['observed_at']) !== 1) {
            throw new CentralProtocolViolation('Accounts observation must be canonical UTC RFC3339.');
        }

        try {
            $observedAt = new DateTimeImmutable($payload['observed_at'])->setTimezone(new DateTimeZone('+00:00'));
            $accounts = array_map(function (mixed $account): AccountListEntry {
                if (! is_object($account)) {
                    throw new CentralProtocolViolation('Invalid accounts response entry.');
                }
                $entry = get_object_vars($account);
                $keys = array_keys($entry);
                sort($keys);

                if ($keys !== ['account_id', 'name', 'primary_host', 'slug', 'status']
                    || ! is_string($entry['account_id'])
                    || ! is_string($entry['name'])
                    || ! is_string($entry['slug'])
                    || ! is_string($entry['primary_host'])
                    || ! is_string($entry['status'])) {
                    throw new CentralProtocolViolation('Invalid accounts response entry.');
                }

                return new AccountListEntry(
                    accountId: $entry['account_id'],
                    name: $entry['name'],
                    slug: $entry['slug'],
                    primaryHost: $entry['primary_host'],
                    status: $entry['status'],
                );
            }, $payload['accounts']);

            return new AvailableAccounts(
                identityId: $query->identityId,
                product: $query->product,
                membershipVersion: $payload['membership_version'],
                accounts: array_values($accounts),
                observedAt: $observedAt,
            );
        } catch (Throwable) {
            throw new CentralProtocolViolation('Invalid accounts response payload.');
        }
    }

    private static function compare(string $left, string $right): int
    {
        $lengthComparison = strlen($left) <=> strlen($right);

        return $lengthComparison !== 0 ? $lengthComparison : strcmp($left, $right);
    }
}
