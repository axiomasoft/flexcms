<?php

declare(strict_types=1);

namespace Tests\Unit\Core\Tenancy;

use Closure;
use Flex\Kernel\Encoding\Base64Url;
use Illuminate\Cache\ArrayStore;
use Illuminate\Cache\Repository as CacheRepository;
use Illuminate\Contracts\Cache\Factory as CacheFactory;
use Illuminate\Contracts\Cache\Repository;
use Illuminate\Http\Client\Factory as HttpFactory;
use PHPUnit\Framework\TestCase;
use ReflectionClass;
use RuntimeException;
use Throwable;

/**
 * Unit verification for R-15: OIDC `IdTokenVerifier` requires `exp` and validates `azp`
 * for multi-audience / azp-bearing tokens; `JwksKeySet` parses and rejects empty/bad
 * responses before caching so broken answers never poison the cache.
 */
final class IdTokenVerifierAndJwksKeySetTest extends TestCase
{
    private const string ISSUER = 'https://idp.example.test';

    private const string CLIENT_ID = 'flexcms-app';

    private const string JWKS_URI = 'https://idp.example.test/.well-known/jwks.json';

    private const string NONCE = 'nonce-12345';

    private const string KID = 'ed25519-k1';

    private static string $secretKey = '';

    private static string $publicKeyB64 = '';

    public static function setUpBeforeClass(): void
    {
        parent::setUpBeforeClass();

        $root = dirname(__DIR__, 4);
        foreach ([
            'core/tenancy/src/Errors/Enums/TenancyErrorCode.php',
            'core/tenancy/src/Authentication/Exceptions/OidcAuthenticationException.php',
            'core/tenancy/src/Authentication/Internal/Oidc/JwksKeySet.php',
            'core/tenancy/src/Authentication/Internal/Oidc/IdTokenVerifier.php',
        ] as $relPath) {
            require_once $root.'/'.$relPath;
        }

        $pair = sodium_crypto_sign_keypair();
        self::$secretKey = sodium_crypto_sign_secretkey($pair);
        self::$publicKeyB64 = Base64Url::encode(sodium_crypto_sign_publickey($pair));
    }

    public function test_valid_id_token_with_exp_and_single_audience_verifies(): void
    {
        $http = new HttpFactory;
        $http->fake([self::JWKS_URI => HttpFactory::response($this->validJwksBody())]);
        $verifier = $this->makeVerifier($http, $this->makeCache());

        $token = $this->signJwt([
            'iss' => self::ISSUER,
            'aud' => self::CLIENT_ID,
            'sub' => 'user-42',
            'nonce' => self::NONCE,
            'exp' => time() + 300,
        ]);

        $claims = $this->verify($verifier, $token);
        self::assertSame('user-42', $claims['sub'] ?? null);
    }

    public function test_missing_and_non_numeric_exp_are_rejected(): void
    {
        $http = new HttpFactory;
        $http->fake([self::JWKS_URI => HttpFactory::response($this->validJwksBody())]);
        $verifier = $this->makeVerifier($http, $this->makeCache());

        $noExp = $this->signJwt([
            'iss' => self::ISSUER,
            'aud' => self::CLIENT_ID,
            'sub' => 'user-42',
            'nonce' => self::NONCE,
        ]);
        self::assertSame(
            'OIDC id_token claim failed validation: exp.',
            $this->verifyFailureMessage($verifier, $noExp),
        );

        $badExp = $this->signJwt([
            'iss' => self::ISSUER,
            'aud' => self::CLIENT_ID,
            'sub' => 'user-42',
            'nonce' => self::NONCE,
            'exp' => 'not-a-timestamp',
        ]);
        self::assertSame(
            'OIDC id_token claim failed validation: exp.',
            $this->verifyFailureMessage($verifier, $badExp),
        );
    }

    public function test_multiple_audiences_require_matching_azp_and_present_azp_must_match(): void
    {
        $http = new HttpFactory;
        $http->fake([self::JWKS_URI => HttpFactory::response($this->validJwksBody())]);
        $verifier = $this->makeVerifier($http, $this->makeCache());

        $multiNoAzp = $this->signJwt([
            'iss' => self::ISSUER,
            'aud' => [self::CLIENT_ID, 'other-client'],
            'sub' => 'user-42',
            'nonce' => self::NONCE,
            'exp' => time() + 300,
        ]);
        self::assertSame(
            'OIDC id_token claim failed validation: azp.',
            $this->verifyFailureMessage($verifier, $multiNoAzp),
        );

        $multiWrongAzp = $this->signJwt([
            'iss' => self::ISSUER,
            'aud' => [self::CLIENT_ID, 'other-client'],
            'azp' => 'other-client',
            'sub' => 'user-42',
            'nonce' => self::NONCE,
            'exp' => time() + 300,
        ]);
        self::assertSame(
            'OIDC id_token claim failed validation: azp.',
            $this->verifyFailureMessage($verifier, $multiWrongAzp),
        );

        $singleWrongAzp = $this->signJwt([
            'iss' => self::ISSUER,
            'aud' => self::CLIENT_ID,
            'azp' => 'other-client',
            'sub' => 'user-42',
            'nonce' => self::NONCE,
            'exp' => time() + 300,
        ]);
        self::assertSame(
            'OIDC id_token claim failed validation: azp.',
            $this->verifyFailureMessage($verifier, $singleWrongAzp),
        );

        $multiValidAzp = $this->signJwt([
            'iss' => self::ISSUER,
            'aud' => [self::CLIENT_ID, 'other-client'],
            'azp' => self::CLIENT_ID,
            'sub' => 'user-42',
            'nonce' => self::NONCE,
            'exp' => time() + 300,
        ]);
        $claims = $this->verify($verifier, $multiValidAzp);
        self::assertSame('user-42', $claims['sub'] ?? null);
    }

    public function test_empty_and_malformed_jwks_are_never_cached_and_subsequent_good_jwks_logs_in(): void
    {
        $http = new HttpFactory;
        $http->fakeSequence(self::JWKS_URI)
            ->push(['keys' => []], 200)
            ->push('not-json', 200)
            ->push($this->validJwksBody(), 200);

        $cache = $this->makeCache();
        $verifier = $this->makeVerifier($http, $cache);
        $token = $this->signJwt([
            'iss' => self::ISSUER,
            'aud' => self::CLIENT_ID,
            'sub' => 'user-99',
            'nonce' => self::NONCE,
            'exp' => time() + 300,
        ]);

        // 1. Empty JWKS fails without poisoning cache.
        self::assertSame(
            'OIDC JWKS could not be retrieved.',
            $this->verifyFailureMessage($verifier, $token),
        );
        self::assertNull($cache->store()->get('tnt_oidc_jwks:'.md5(self::JWKS_URI)));

        // 2. Malformed non-JSON JWKS fails without poisoning cache.
        self::assertSame(
            'OIDC JWKS could not be retrieved.',
            $this->verifyFailureMessage($verifier, $token),
        );
        self::assertNull($cache->store()->get('tnt_oidc_jwks:'.md5(self::JWKS_URI)));

        // 3. Immediately following valid JWKS logs in cleanly and caches the valid key set.
        $claims = $this->verify($verifier, $token);
        self::assertSame('user-99', $claims['sub'] ?? null);
        self::assertIsArray($cache->store()->get('tnt_oidc_jwks:'.md5(self::JWKS_URI)));

        // 4. Subsequent verification reuses cached JWKS without any extra HTTP request.
        $claims2 = $this->verify($verifier, $token);
        self::assertSame('user-99', $claims2['sub'] ?? null);
        $http->assertSentCount(3);
    }

    public function test_bad_jwks_on_forced_refetch_preserves_previously_cached_valid_keys(): void
    {
        $http = new HttpFactory;
        $http->fakeSequence(self::JWKS_URI)
            ->push($this->validJwksBody(), 200)
            ->push(['keys' => []], 200);

        $cache = $this->makeCache();
        $verifier = $this->makeVerifier($http, $cache);

        $validToken = $this->signJwt([
            'iss' => self::ISSUER,
            'aud' => self::CLIENT_ID,
            'sub' => 'user-1',
            'nonce' => self::NONCE,
            'exp' => time() + 300,
        ], self::KID);
        $unknownKidToken = $this->signJwt([
            'iss' => self::ISSUER,
            'aud' => self::CLIENT_ID,
            'sub' => 'user-1',
            'nonce' => self::NONCE,
            'exp' => time() + 300,
        ], 'rotated-missing');

        // Prime cache with valid JWKS.
        self::assertSame('user-1', $this->verify($verifier, $validToken)['sub'] ?? null);

        // Forced refetch triggered by unknown kid receives empty JWKS -> fails without overwriting cache.
        self::assertSame(
            'OIDC JWKS could not be retrieved.',
            $this->verifyFailureMessage($verifier, $unknownKidToken),
        );

        // Previously cached valid JWKS still verifies existing tokens.
        self::assertSame('user-1', $this->verify($verifier, $validToken)['sub'] ?? null);
        $http->assertSentCount(2);
    }

    /** @return array<string, mixed> */
    private function validJwksBody(): array
    {
        return [
            'keys' => [
                ['kid' => self::KID, 'x' => self::$publicKeyB64],
            ],
        ];
    }

    private function makeCache(): CacheFactory
    {
        $repo = new CacheRepository(new ArrayStore);

        return new readonly class($repo) implements CacheFactory
        {
            public function __construct(private Repository $repo) {}

            public function store($name = null): Repository
            {
                return $this->repo;
            }
        };
    }

    private function makeVerifier(HttpFactory $http, CacheFactory $cache): object
    {
        /** @var class-string $jwksClass */
        $jwksClass = implode('\\', ['Flex', 'Tenancy', 'Authentication', 'Internal', 'Oidc', 'JwksKeySet']);
        /** @var class-string $verifierClass */
        $verifierClass = implode('\\', ['Flex', 'Tenancy', 'Authentication', 'Internal', 'Oidc', 'IdTokenVerifier']);

        $parser = static function (array $jwks): array {
            $rawKeys = $jwks['keys'] ?? null;
            if (! is_array($rawKeys) || $rawKeys === []) {
                throw new RuntimeException('empty_jwks');
            }

            $parsed = [];
            foreach ($rawKeys as $entry) {
                if (is_array($entry) && is_string($entry['kid'] ?? null) && is_string($entry['x'] ?? null)) {
                    $parsed[$entry['kid']] = $entry['x'];
                }
            }

            return $parsed;
        };

        $decoder = static function (string $jwt, array $keys, int $leeway): array {
            $parts = explode('.', $jwt);
            if (count($parts) !== 3) {
                throw new RuntimeException('malformed');
            }
            $headerRaw = Base64Url::decode($parts[0]);
            $payloadRaw = Base64Url::decode($parts[1]);
            $signature = Base64Url::decode($parts[2]);
            if ($headerRaw === null || $payloadRaw === null || $signature === null) {
                throw new RuntimeException('invalid_encoding');
            }
            $header = json_decode($headerRaw, true, flags: JSON_THROW_ON_ERROR);
            $kid = is_array($header) ? ($header['kid'] ?? null) : null;
            $pubB64 = is_string($kid) ? ($keys[$kid] ?? null) : null;
            $pub = is_string($pubB64) ? Base64Url::decode($pubB64) : null;
            if (! is_string($pub) || strlen($pub) !== SODIUM_CRYPTO_SIGN_PUBLICKEYBYTES || strlen($signature) !== SODIUM_CRYPTO_SIGN_BYTES) {
                throw new RuntimeException('unknown_kid');
            }
            if (! sodium_crypto_sign_verify_detached($signature, $parts[0].'.'.$parts[1], $pub)) {
                throw new RuntimeException('bad_signature');
            }
            $claims = json_decode($payloadRaw, true, flags: JSON_THROW_ON_ERROR);
            if (! is_array($claims)) {
                throw new RuntimeException('bad_claims');
            }
            if (isset($claims['exp']) && (is_int($claims['exp']) || is_float($claims['exp']))) {
                if (time() > $claims['exp'] + $leeway) {
                    throw new RuntimeException('expired');
                }
            }

            /** @var array<string, mixed> $claims */
            return $claims;
        };

        $jwks = (new ReflectionClass($jwksClass))->newInstanceArgs([
            $http,
            $cache,
            null,
            300,
            60,
            Closure::fromCallable($parser),
        ]);

        return (new ReflectionClass($verifierClass))->newInstanceArgs([
            $jwks,
            self::ISSUER,
            self::CLIENT_ID,
            ['EdDSA'],
            30,
            Closure::fromCallable($decoder),
        ]);
    }

    /** @return array<string, mixed> */
    private function verify(object $verifier, string $token): array
    {
        $method = (new ReflectionClass($verifier))->getMethod('verify');
        /** @var array<string, mixed> $claims */
        $claims = $method->invoke($verifier, $token, self::JWKS_URI, self::NONCE);

        return $claims;
    }

    private function verifyFailureMessage(object $verifier, string $token): string
    {
        try {
            $this->verify($verifier, $token);
            self::fail('Expected OIDC verification to fail.');
        } catch (Throwable $e) {
            return $e->getMessage();
        }
    }

    /** @param array<string, mixed> $claims */
    private function signJwt(array $claims, string $kid = self::KID): string
    {
        if (self::$secretKey === '') {
            throw new RuntimeException('Ed25519 key missing.');
        }
        $header = Base64Url::encode(json_encode(['alg' => 'EdDSA', 'typ' => 'JWT', 'kid' => $kid], JSON_THROW_ON_ERROR));
        $payload = Base64Url::encode(json_encode($claims, JSON_THROW_ON_ERROR));
        $signingInput = $header.'.'.$payload;

        $signature = sodium_crypto_sign_detached($signingInput, self::$secretKey);

        return $signingInput.'.'.Base64Url::encode($signature);
    }
}
