<?php

declare(strict_types=1);

namespace Tests\Unit\Core\Kernel;

use FlexCMS\Kernel\Database\CrossModuleTransactionException;
use FlexCMS\Kernel\Database\LocalPortTransactionGuard;
use PHPUnit\Framework\TestCase;
use Tests\Unit\Core\Kernel\Support\FakePgConnection;

final class LocalPortTransactionGuardTest extends TestCase
{
    public static function setUpBeforeClass(): void
    {
        parent::setUpBeforeClass();
        require_once __DIR__.'/Fixtures/PortFixtures.php';
    }

    private const string HMAC_SECRET = 'test-allowlist-hmac-secret-32-bytes!';

    private const string MEETING_PAIR_PORT = 'Demo\\Modules\\Calendar\\Contracts\\MeetingPairPort';

    private const string LOCAL_MEETING_PAIR_ADAPTER = 'Demo\\Modules\\Calendar\\Contracts\\LocalMeetingPairAdapter';

    private const string PLAIN_CROSS_MODULE_PORT = 'Demo\\Modules\\Billing\\Contracts\\PlainCrossModulePort';

    private const string UNLISTED_ATTRIBUTED_PORT = 'Demo\\Modules\\Billing\\Contracts\\UnlistedAttributedPort';

    private const string VERTICAL_SAMPLE_PORT = 'Modules\\Verticals\\Sample\\VerticalSamplePort';

    private const string NESTED_VERTICAL_PORT = 'Demo\\Verticals\\Extra\\NestedVerticalPort';

    /**
     * @return array<string, mixed>
     */
    private function allowlist(): array
    {
        return [
            'schema_version' => 1,
            'forbidden_prefixes' => ['modules/verticals/'],
            'entries' => [
                [
                    'id' => 'meeting_pair',
                    'port' => self::MEETING_PAIR_PORT,
                    'method' => 'syncPair',
                    'path' => 'modules/core/Calendar/Contracts/MeetingPairPort.php',
                    'attribute' => 'InTransactionPort',
                ],
            ],
        ];
    }

    /**
     * @param  array<string, mixed>  $allowlist
     * @return array<string, mixed>
     */
    private function signed(array $allowlist): array
    {
        $allowlist['signature'] = LocalPortTransactionGuard::signAllowlist($allowlist, self::HMAC_SECRET);

        return $allowlist;
    }

    public function test_guarded_port_without_attribute_or_allowlist_throws_inside_transaction_but_succeeds_outside(): void
    {
        $db = new FakePgConnection;
        $allowlist = $this->signed($this->allowlist());

        // Outside TX: allowed
        LocalPortTransactionGuard::refuseInsideTransaction($db, self::PLAIN_CROSS_MODULE_PORT, 'mutate', $allowlist);
        self::addToAssertionCount(1);

        $db->beginTransaction();
        try {
            // Unattributed inside TX -> refuses
            try {
                LocalPortTransactionGuard::refuseInsideTransaction($db, self::PLAIN_CROSS_MODULE_PORT, 'mutate', $allowlist, self::HMAC_SECRET);
                self::fail('Expected CrossModuleTransactionException for unattributed port.');
            } catch (CrossModuleTransactionException) {
                self::addToAssertionCount(1);
            }

            // Attributed but NOT in allowlist -> refuses
            try {
                LocalPortTransactionGuard::refuseInsideTransaction($db, self::UNLISTED_ATTRIBUTED_PORT, 'charge', $allowlist, self::HMAC_SECRET);
                self::fail('Expected CrossModuleTransactionException for unlisted attributed port.');
            } catch (CrossModuleTransactionException) {
                self::addToAssertionCount(1);
            }
        } finally {
            $db->rollBack();
        }
    }

    public function test_allowlisted_in_transaction_port_succeeds_inside_transaction(): void
    {
        $db = new FakePgConnection;
        $allowlist = $this->allowlist();
        $entries = is_array($allowlist['entries'] ?? null) ? $allowlist['entries'] : [];
        $entries[] = ['port' => self::LOCAL_MEETING_PAIR_ADAPTER, 'methods' => ['syncPair']];
        $allowlist['entries'] = $entries;
        $allowlist = $this->signed($allowlist);

        $db->beginTransaction();
        try {
            LocalPortTransactionGuard::refuseInsideTransaction($db, self::LOCAL_MEETING_PAIR_ADAPTER, 'syncPair', $allowlist, self::HMAC_SECRET);
            LocalPortTransactionGuard::refuseInsideTransaction($db, self::MEETING_PAIR_PORT, 'syncPair', $allowlist, self::HMAC_SECRET);
            self::addToAssertionCount(2);

            // An unattributed sibling method on the same adapter still refuses!
            $this->expectException(CrossModuleTransactionException::class);
            LocalPortTransactionGuard::refuseInsideTransaction($db, self::LOCAL_MEETING_PAIR_ADAPTER, 'unattributedMethod', $allowlist, self::HMAC_SECRET);
        } finally {
            $db->rollBack();
        }
    }

    public function test_vertical_module_classes_always_throw_even_with_attribute_and_forged_allowlist_entry(): void
    {
        $db = new FakePgConnection;
        $forgedAllowlist = [
            'schema_version' => 1,
            'forbidden_prefixes' => ['modules/verticals/'],
            'entries' => [
                [
                    'id' => 'forged_vertical_1',
                    'port' => self::VERTICAL_SAMPLE_PORT,
                    'path' => 'modules/verticals/Sample/VerticalSamplePort.php',
                    'attribute' => 'InTransactionPort',
                ],
                [
                    'id' => 'forged_vertical_2',
                    'port' => self::NESTED_VERTICAL_PORT,
                    'path' => 'modules/core/Bypass/Fake.php',
                    'attribute' => 'InTransactionPort',
                ],
            ],
        ];

        $db->beginTransaction();
        try {
            foreach ([[self::VERTICAL_SAMPLE_PORT, 'submit'], [self::NESTED_VERTICAL_PORT, 'sync']] as [$cls, $method]) {
                try {
                    LocalPortTransactionGuard::refuseInsideTransaction($db, $cls, $method, $forgedAllowlist);
                    self::fail("Expected unconditional rejection for vertical {$cls}::{$method}.");
                } catch (CrossModuleTransactionException) {
                    self::addToAssertionCount(1);
                }
            }
        } finally {
            $db->rollBack();
        }

        $this->expectException(CrossModuleTransactionException::class);
        LocalPortTransactionGuard::assertAllowlistValid($forgedAllowlist);
    }

    public function test_signed_allowlist_hmac_verification(): void
    {
        $db = new FakePgConnection;
        $allowlist = $this->signed($this->allowlist());

        $db->beginTransaction();
        try {
            LocalPortTransactionGuard::refuseInsideTransaction($db, self::MEETING_PAIR_PORT, 'syncPair', $allowlist, self::HMAC_SECRET);
            self::addToAssertionCount(1);

            $allowlist['signature'] = str_repeat('0', 64);
            $this->expectException(CrossModuleTransactionException::class);
            LocalPortTransactionGuard::refuseInsideTransaction($db, self::MEETING_PAIR_PORT, 'syncPair', $allowlist, self::HMAC_SECRET);
        } finally {
            $db->rollBack();
        }
    }

    public function test_unsigned_class_wide_and_interface_only_authorizations_are_refused(): void
    {
        $db = new FakePgConnection;
        $db->beginTransaction();
        $classWide = ['entries' => [['port' => self::LOCAL_MEETING_PAIR_ADAPTER], self::LOCAL_MEETING_PAIR_ADAPTER]];
        try {
            foreach ([
                [self::MEETING_PAIR_PORT, $this->allowlist(), null],
                [self::MEETING_PAIR_PORT, $this->allowlist(), self::HMAC_SECRET],
                [self::LOCAL_MEETING_PAIR_ADAPTER, $this->signed($classWide), self::HMAC_SECRET],
                [self::LOCAL_MEETING_PAIR_ADAPTER, $this->signed($this->allowlist()), self::HMAC_SECRET],
            ] as [$port, $allowlist, $secret]) {
                try {
                    LocalPortTransactionGuard::refuseInsideTransaction($db, $port, 'syncPair', $allowlist, $secret);
                    self::fail('Expected refusal without a verified exact pair.');
                } catch (CrossModuleTransactionException) {
                    self::addToAssertionCount(1);
                }
            }
        } finally {
            $db->rollBack();
        }
    }
}
