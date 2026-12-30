<?php

declare(strict_types=1);

namespace FlexCMS\Tenancy\Authentication\Internal\Http\Controllers;

use FlexCMS\Foundation\Context\Contracts\ImpersonationService;
use FlexCMS\Foundation\Context\Contracts\TenantContextResolver;
use FlexCMS\Foundation\Context\Data\AccountRef;
use FlexCMS\Tenancy\Authentication\Exceptions\OidcAuthenticationException;
use FlexCMS\Tenancy\Authentication\Internal\Oidc\IdTokenVerifier;
use FlexCMS\Tenancy\Authentication\Internal\Oidc\OidcClient;
use FlexCMS\Tenancy\Authentication\Internal\Oidc\OidcDiscovery;
use FlexCMS\Tenancy\Identity\Contracts\IdentitySyncer;
use FlexCMS\Tenancy\Laravel\Support\ImpersonationPolicy;
use FlexCMS\Tenancy\Laravel\Support\TenancyOptions;
use Illuminate\Contracts\Auth\Factory as AuthFactory;
use Illuminate\Contracts\Auth\StatefulGuard;
use Illuminate\Database\ConnectionResolverInterface;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use LogicException;
use Packman\Attributes\Internal;
use Psr\Clock\ClockInterface;

/**
 * Authorization-code + PKCE RP endpoints. `callback()` runs the
 * checks in the following order, including the `imp` branch: one-time `state` → code
 * exchange → id_token header/signature/`iss`/`aud`/`nonce`/`sub` (all inside
 * {@see IdTokenVerifier}) → `acct` === current tenant (BOTH lanes) → `imp`
 * claim: present ⇒ {@see ImpersonationService::start()} (membership NOT
 * checked — support is not a member) BEFORE `IdentitySyncer` ever
 * runs; absent ⇒ `root_identity_accounts.status === 'active'` (RIGID
 * equality — the enum is three-valued, `invited` must NOT pass) →
 * {@see IdentitySyncer::syncToAccount()}. Both lanes converge on
 * `session()->regenerate()` → `Guard::loginUsingId()` (the ONLY seam that
 * constructs the Principal — never a class from `flexcms/access`) →
 * `_flex_auth_at` marker (read by `EnforceSessionLifetime`). Any
 * failure is an {@see OidcAuthenticationException} and prevents a partial login.
 */
#[Internal]
final readonly class OidcLoginController
{
    public function __construct(
        private OidcDiscovery $discovery,
        private OidcClient $client,
        private IdTokenVerifier $verifier,
        private IdentitySyncer $syncer,
        private ImpersonationService $impersonation,
        private ImpersonationPolicy $impersonationPolicy,
        private TenancyOptions $options,
        private AuthFactory $auth,
        private ConnectionResolverInterface $connections,
        private ClockInterface $clock,
        private TenantContextResolver $contexts,
    ) {}

    public function redirect(Request $request): RedirectResponse
    {
        return redirect()->away($this->client->authorizationUrl($request));
    }

    public function callback(Request $request): RedirectResponse
    {
        $codeVerifier = $this->consumeState($request);
        $nonce = $this->consumeNonce($request);

        $tokens = $this->client->exchangeCodeForTokens(
            code: $this->requireQueryString(request: $request, key: 'code'),
            codeVerifier: $codeVerifier,
        );

        $claims = $this->verifier->verify(
            idToken: $tokens['id_token'],
            jwksUri: $this->discovery->jwksUri(),
            nonce: $nonce,
        );

        $sub = $claims['sub'];

        // IdTokenVerifier::verify() already guarantees a non-empty string
        // sub — this narrows the type for PHPStan without re-trusting input.
        if (! is_string($sub)) {
            throw OidcAuthenticationException::claimMismatch('sub');
        }

        $account = $this->contexts->current()->account;

        $this->assertAccountClaim(claims: $claims, account: $account);

        $grantId = $this->impersonationClaim($claims);

        if ($grantId !== null) {
            // Support is NOT a member of this account: membership is
            // NOT checked (authorization is the grant itself) and
            // IdentitySyncer is NOT called (it would project a staff
            // identity into the client's own `users` table).
            $request->session()->regenerate();

            $this->impersonation->start(grantId: $grantId, staffIdentityId: $sub);

            $request->session()->put('_flex_auth_at', $this->clock->now()->format(DATE_ATOM));

            return redirect()->intended('/');
        }

        $this->assertMembership(sub: $sub, account: $account);

        $this->syncer->syncToAccount(identityId: $sub, accountId: $account->id);

        $request->session()->regenerate();

        $authenticated = $this->statefulGuard()->loginUsingId($sub);

        // loginUsingId() returns `false` (WITHOUT throwing) when the
        // configured provider's retrieveById($sub) resolves to null — e.g.
        // IdentitySyncer::syncToAccount() projected a row the provider then
        // refuses to surface (inactive/unavailable). Continuing past this
        // would silently redirect an unauthenticated request — the exact
        // partial login this docblock forbids.
        if ($authenticated === false) {
            throw OidcAuthenticationException::loginFailed();
        }

        $request->session()->put('_flex_auth_at', $this->clock->now()->format(DATE_ATOM));

        return redirect()->intended('/');
    }

    /**
     * Reads `state` from the session and forgets the key IMMEDIATELY
     * before even comparing it — a repeated
     * callback with the same query string can never replay it. Returns the
     * `code_verifier` consumed in the same pass (also one-time).
     */
    private function consumeState(Request $request): string
    {
        // pull() reads AND removes the key in one call — the one-time
        // secret is gone from the session the instant it is read, before
        // it is even compared.
        $sessionState = $request->session()->pull(OidcClient::SESSION_STATE_KEY);

        $queryState = $request->query('state');

        if (
            ! is_string($sessionState) || $sessionState === ''
            || ! is_string($queryState) || $queryState === ''
            || ! hash_equals($sessionState, $queryState)
        ) {
            throw OidcAuthenticationException::invalidState();
        }

        $codeVerifier = $request->session()->pull(OidcClient::SESSION_CODE_VERIFIER_KEY);

        if (! is_string($codeVerifier) || $codeVerifier === '') {
            throw OidcAuthenticationException::invalidState();
        }

        return $codeVerifier;
    }

    private function consumeNonce(Request $request): string
    {
        $nonce = $request->session()->pull(OidcClient::SESSION_NONCE_KEY);

        if (! is_string($nonce) || $nonce === '') {
            throw OidcAuthenticationException::invalidState();
        }

        return $nonce;
    }

    private function requireQueryString(Request $request, string $key): string
    {
        $value = $request->query($key);

        if (! is_string($value) || $value === '') {
            throw OidcAuthenticationException::invalidState();
        }

        return $value;
    }

    /**
     * `acct` sanity check — BOTH lanes: impersonation is authorized
     * by the grant, not by membership, but the id_token still names the
     * account it was issued for.
     *
     * @param  array<string, mixed>  $claims
     */
    private function assertAccountClaim(array $claims, AccountRef $account): void
    {
        $acct = $claims['acct'] ?? null;

        if (! is_string($acct) || $acct !== $account->id) {
            throw OidcAuthenticationException::membershipDenied();
        }
    }

    /**
     * Ordinary (non-`imp`) lane only — support is never a member of
     * the client's account, so this check must not run on the impersonation
     * branch.
     */
    private function assertMembership(string $sub, AccountRef $account): void
    {
        $membership = $this->connections->connection($this->centralConnection())
            ->table('root_identity_accounts')
            ->where('identity_id', $sub)
            ->where('account_id', $account->id)
            ->first();

        // RIGID equality — the enum is three-valued
        // (invited/active/blocked); `<> 'blocked'` would let an
        // un-onboarded `invited` identity in.
        if ($membership === null || $membership->status !== 'active') {
            throw OidcAuthenticationException::membershipDenied();
        }
    }

    /**
     * @param  array<string, mixed>  $claims
     * @return non-empty-string|null grant id, or null outside impersonation
     */
    private function impersonationClaim(array $claims): ?string
    {
        $imp = $claims['imp'] ?? null;
        $isImpersonating = $imp !== null && $imp !== '';

        if (! $isImpersonating) {
            return null;
        }

        // Reject impersonation claims when the feature is disabled.
        if (! $this->impersonationPolicy->enabled) {
            throw OidcAuthenticationException::impersonationDenied();
        }

        if (! is_string($imp)) {
            throw OidcAuthenticationException::claimMismatch('imp');
        }

        return $imp;
    }

    private function statefulGuard(): StatefulGuard
    {
        $guard = $this->auth->guard($this->guard());

        if (! $guard instanceof StatefulGuard) {
            throw new LogicException("Auth guard [{$this->guard()}] must be stateful to log an identity in.");
        }

        return $guard;
    }

    private function guard(): string
    {
        return $this->options->oidcGuard;
    }

    private function centralConnection(): string
    {
        return $this->options->centralConnection;
    }
}
