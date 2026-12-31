<?php

declare(strict_types=1);

namespace Tests\Unit\Core\Foundation;

use Flex\Foundation\Settings\CascadeSettingsStore;
use Flex\Foundation\Settings\SettingsSecretCipher;
use Illuminate\Database\Connection;
use Illuminate\Database\ConnectionResolverInterface;
use Illuminate\Database\Query\Builder as QueryBuilder;
use Illuminate\Support\Collection;
use PHPUnit\Framework\TestCase;
use RuntimeException;

final class CascadeSettingsQueryCountTest extends TestCase
{
    public function test_get_executes_single_query_for_four_level_chain_and_applies_guest_filter_after_resolution(): void
    {
        $rows = [
            (object) [
                'scope_type' => 'global',
                'tenant_id' => null,
                'scope_id' => null,
                'scope_key' => null,
                'value_json' => json_encode('global-public', JSON_THROW_ON_ERROR),
                'is_secret' => false,
                'public_safe' => true,
            ],
            (object) [
                'scope_type' => 'site',
                'tenant_id' => 't1',
                'scope_id' => 's1',
                'scope_key' => null,
                'value_json' => json_encode('site-private', JSON_THROW_ON_ERROR),
                'is_secret' => false,
                'public_safe' => false,
            ],
        ];
        $queryCount = 0;
        $conn = $this->makeFakeConnection($rows, $queryCount);
        $store = new CascadeSettingsStore($conn);
        $chain = [
            ['global', null, null, null],
            ['tenant', 't1', null, null],
            ['workspace', 't1', 'w1', null],
            ['site', 't1', 's1', null],
        ];

        self::assertSame('site-private', $store->get('seo', 'mode', forGuest: false, scopeChain: $chain));
        self::assertSame(1, $queryCount);

        // Guest filter MUST run strictly AFTER selecting the site override (must NOT leak global-public).
        self::assertNull($store->get('seo', 'mode', forGuest: true, scopeChain: $chain));
        self::assertSame(2, $queryCount);
    }

    public function test_autoload_executes_single_query_and_respects_autoload_false_shadow(): void
    {
        $rows = [
            (object) [
                'scope_type' => 'global',
                'tenant_id' => null,
                'scope_id' => null,
                'scope_key' => null,
                'namespace' => 'site',
                'setting_key' => 'brand',
                'autoload' => true,
                'is_secret' => false,
                'public_safe' => true,
                'value_json' => json_encode('GlobalBrand', JSON_THROW_ON_ERROR),
            ],
            (object) [
                'scope_type' => 'global',
                'tenant_id' => null,
                'scope_id' => null,
                'scope_key' => null,
                'namespace' => 'site',
                'setting_key' => 'tagline',
                'autoload' => true,
                'is_secret' => false,
                'public_safe' => true,
                'value_json' => json_encode('GlobalTag', JSON_THROW_ON_ERROR),
            ],
            (object) [
                'scope_type' => 'site',
                'tenant_id' => 't1',
                'scope_id' => 's1',
                'scope_key' => null,
                'namespace' => 'site',
                'setting_key' => 'tagline',
                'autoload' => false,
                'is_secret' => false,
                'public_safe' => false,
                'value_json' => null,
            ],
        ];
        $queryCount = 0;
        $conn = $this->makeFakeConnection($rows, $queryCount);
        $store = new CascadeSettingsStore($conn);
        $chain = [
            ['global', null, null, null],
            ['tenant', 't1', null, null],
            ['site', 't1', 's1', null],
        ];

        $result = $store->autoload(guestOnly: true, scopeChain: $chain);

        self::assertSame(1, $queryCount);
        self::assertSame(['site.brand' => 'GlobalBrand'], $result);
    }

    public function test_get_and_autoload_match_uppercase_caller_uuids_against_lowercase_pg_rows_and_preserve_secret_aad(): void
    {
        $tenantLower = '01950000-0000-7000-8000-0000000000aa';
        $siteLower = '01950000-0000-7000-8000-0000000000bb';
        $tenantUpper = strtoupper($tenantLower);
        $siteUpper = strtoupper($siteLower);

        $cipher = new SettingsSecretCipher('k1', ['k1' => str_repeat('x', 32)]);
        $aad = SettingsSecretCipher::buildAad($tenantUpper, 'site', $siteUpper, null, 'smtp', 'password');
        $encrypted = $cipher->encrypt('super-secret', $aad);

        $rows = [
            (object) [
                'scope_type' => 'site',
                'tenant_id' => $tenantLower,
                'scope_id' => $siteLower,
                'scope_key' => null,
                'namespace' => 'smtp',
                'setting_key' => 'password',
                'autoload' => false,
                'is_secret' => true,
                'public_safe' => false,
                'value_json' => json_encode($encrypted, JSON_THROW_ON_ERROR),
            ],
            (object) [
                'scope_type' => 'site',
                'tenant_id' => $tenantLower,
                'scope_id' => $siteLower,
                'scope_key' => null,
                'namespace' => 'site',
                'setting_key' => 'title',
                'autoload' => true,
                'is_secret' => false,
                'public_safe' => true,
                'value_json' => json_encode('CaseSafeTitle', JSON_THROW_ON_ERROR),
            ],
        ];
        $queryCount = 0;
        $conn = $this->makeFakeConnection($rows, $queryCount);
        $store = new CascadeSettingsStore($conn, cipher: $cipher);
        $chain = [
            ['global', null, null, null],
            ['tenant', $tenantUpper, null, null],
            ['site', $tenantUpper, $siteUpper, null],
        ];

        self::assertSame('super-secret', $store->get('smtp', 'password', forGuest: false, scopeChain: $chain));
        self::assertSame(['site.title' => 'CaseSafeTitle'], $store->autoload(guestOnly: true, scopeChain: $chain));
        self::assertSame(2, $queryCount);
    }

    public function test_resolver_backed_store_tracks_current_connection_across_switches(): void
    {
        $queriesA = 0;
        $queriesB = 0;
        $connA = $this->makeFakeConnection([
            (object) [
                'scope_type' => 'global',
                'tenant_id' => null,
                'scope_id' => null,
                'scope_key' => null,
                'value_json' => json_encode('from-a', JSON_THROW_ON_ERROR),
                'is_secret' => false,
                'public_safe' => true,
            ],
        ], $queriesA);
        $connB = $this->makeFakeConnection([
            (object) [
                'scope_type' => 'global',
                'tenant_id' => null,
                'scope_id' => null,
                'scope_key' => null,
                'value_json' => json_encode('from-b', JSON_THROW_ON_ERROR),
                'is_secret' => false,
                'public_safe' => true,
            ],
        ], $queriesB);

        $resolver = new class($connA, $connB) implements ConnectionResolverInterface
        {
            public bool $useB = false;

            public function __construct(
                private readonly Connection $a,
                private readonly Connection $b,
            ) {}

            public function connection($name = null): Connection
            {
                return $this->useB ? $this->b : $this->a;
            }

            public function getDefaultConnection(): string
            {
                return $this->useB ? 'b' : 'a';
            }

            public function setDefaultConnection($name): void {}
        };

        $store = new CascadeSettingsStore($resolver);
        self::assertSame('from-a', $store->get('site', 'brand'));
        self::assertSame(1, $queriesA);
        self::assertSame(0, $queriesB);

        $resolver->useB = true;
        self::assertSame('from-b', $store->get('site', 'brand'));
        self::assertSame(1, $queriesA);
        self::assertSame(1, $queriesB);
    }

    /** @param list<\stdClass> $rows */
    private function makeFakeConnection(array $rows, int &$queryCount): Connection
    {
        return new class($rows, $queryCount) extends Connection
        {
            /** @param list<\stdClass> $rows */
            public function __construct(
                public array $rows,
                public int &$queryCount,
            ) {
                parent::__construct(static fn (): never => throw new RuntimeException('No PDO expected.'));
            }

            public function query(): QueryBuilder
            {
                $conn = $this;

                return new class($conn) extends QueryBuilder
                {
                    public function __construct(private readonly Connection $connRef)
                    {
                        parent::__construct($connRef);
                    }

                    /**
                     * @param  array<int|string, mixed>|string  $columns
                     * @return Collection<int, \stdClass>
                     */
                    public function get($columns = ['*'])
                    {
                        if (property_exists($this->connRef, 'queryCount') && is_int($this->connRef->queryCount)) {
                            $this->connRef->queryCount++;
                        }
                        /** @var list<\stdClass> $data */
                        $data = property_exists($this->connRef, 'rows') && is_array($this->connRef->rows) ? $this->connRef->rows : [];

                        return new Collection($data);
                    }
                };
            }
        };
    }
}
