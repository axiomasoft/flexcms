<?php

declare(strict_types=1);

namespace Tests\Unit\Trust;

use DateTimeImmutable;
use FlexCMS\Delivery\Trust\Data\InstallationIdentity;
use FlexCMS\Delivery\Trust\Data\RequestedAction;
use FlexCMS\Delivery\Trust\Data\VerifiedReceipt;
use FlexCMS\Delivery\Trust\LocalPolicy;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;

#[CoversClass(LocalPolicy::class)]
final class LocalPolicyTest extends TestCase
{
    private ?LocalPolicy $policy = null;

    private ?InstallationIdentity $identity = null;

    private ?DateTimeImmutable $now = null;

    protected function setUp(): void
    {
        $this->policy = new LocalPolicy;
        $this->identity = new InstallationIdentity('inst-1', 'flexstore', 'store', 'shop.example');
        $this->now = new DateTimeImmutable('2026-12-26T00:00:00Z');
    }

    public function test_decides_new_sale_and_existing_order_by_receipt_mode(): void
    {
        $sale = new RequestedAction(RequestedAction::ACTION_NEW_SALE);
        $existing = new RequestedAction(RequestedAction::ACTION_EXISTING_ORDER);

        $active = $this->policy()->decide($this->identity(), $this->receipt(mode: 'active'), $sale, $this->now());
        self::assertTrue($active->allowed);
        self::assertSame('sale_allowed', $active->code);

        foreach (['sales_restricted', 'read_only'] as $restrictedMode) {
            $denied = $this->policy()->decide($this->identity(), $this->receipt(mode: $restrictedMode), $sale, $this->now());
            self::assertFalse($denied->allowed);
            self::assertSame('store_restricted', $denied->code);

            $order = $this->policy()->decide($this->identity(), $this->receipt(mode: $restrictedMode), $existing, $this->now());
            self::assertTrue($order->allowed);
            self::assertSame('read_after_authorization', $order->code);
        }
    }

    public function test_decides_release_and_offline_local_copy_actions(): void
    {
        $installGranted = $this->policy()->decide(
            $this->identity(),
            $this->receipt(grantedReleases: ['b1']),
            new RequestedAction(RequestedAction::ACTION_INSTALL_RELEASE, releaseId: 'b1'),
            $this->now(),
        );
        self::assertTrue($installGranted->allowed);
        self::assertSame('verify_artifact', $installGranted->code);

        $installStudioBase = $this->policy()->decide(
            $this->identity(),
            $this->receipt(grantedReleases: ['b1']),
            new RequestedAction(RequestedAction::ACTION_INSTALL_RELEASE, releaseId: 'studio-b1', baseReleaseId: 'b1'),
            $this->now(),
        );
        self::assertTrue($installStudioBase->allowed);

        $ungranted = $this->policy()->decide(
            $this->identity(),
            $this->receipt(grantedReleases: ['b1']),
            new RequestedAction(RequestedAction::ACTION_INSTALL_RELEASE, releaseId: 'b2'),
            $this->now(),
        );
        self::assertFalse($ungranted->allowed);
        self::assertSame('no_grant', $ungranted->code);

        $offlinePerpetual = $this->policy()->decide(
            $this->identity(),
            $this->receipt(runGrant: 'perpetual', updatesUntil: '2020-01-01T00:00:00Z'),
            new RequestedAction(RequestedAction::ACTION_OFFLINE_LOCAL_COPY, releaseId: 'b1'),
            $this->now(),
        );
        self::assertTrue($offlinePerpetual->allowed);
        self::assertSame('verify_local_copy', $offlinePerpetual->code);

        $offlineSubExpired = $this->policy()->decide(
            $this->identity(),
            $this->receipt(runGrant: 'subscription', updatesUntil: '2026-12-01T00:00:00Z'),
            new RequestedAction(RequestedAction::ACTION_OFFLINE_LOCAL_COPY, releaseId: 'b1'),
            $this->now(),
        );
        self::assertFalse($offlineSubExpired->allowed);
        self::assertSame('run_grant_expired', $offlineSubExpired->code);

        $offlineSubValid = $this->policy()->decide(
            $this->identity(),
            $this->receipt(runGrant: 'subscription', updatesUntil: '2027-01-01T00:00:00Z'),
            new RequestedAction(RequestedAction::ACTION_OFFLINE_LOCAL_COPY, releaseId: 'b1'),
            $this->now(),
        );
        self::assertTrue($offlineSubValid->allowed);
    }

    public function test_rejects_identity_mismatch_missing_release_and_unknown_action(): void
    {
        $mismatch = $this->policy()->decide(
            $this->identity(),
            $this->receipt(installationId: 'other'),
            new RequestedAction(RequestedAction::ACTION_NEW_SALE),
            $this->now(),
        );
        self::assertFalse($mismatch->allowed);
        self::assertSame('identity_mismatch', $mismatch->code);

        $missingRelease = $this->policy()->decide(
            $this->identity(),
            $this->receipt(),
            new RequestedAction(RequestedAction::ACTION_INSTALL_RELEASE),
            $this->now(),
        );
        self::assertFalse($missingRelease->allowed);
        self::assertSame('missing_release_id', $missingRelease->code);

        $unknown = $this->policy()->decide(
            $this->identity(),
            $this->receipt(),
            new RequestedAction('delete_everything'),
            $this->now(),
        );
        self::assertFalse($unknown->allowed);
        self::assertSame('unknown_action', $unknown->code);
    }

    /** @param list<string> $grantedReleases */
    private function receipt(
        string $installationId = 'inst-1',
        string $mode = 'active',
        string $runGrant = 'perpetual',
        string $updatesUntil = '2027-12-26T00:00:00Z',
        array $grantedReleases = ['b1'],
    ): VerifiedReceipt {
        return new VerifiedReceipt(
            format: 'entitlement.v1',
            issuer: 'flexcms-issuer',
            kid: 'ent-1',
            sequence: 1,
            receiptId: 'rcpt-1',
            installationId: $installationId,
            licenseRef: 'lic-1',
            product: 'flexstore',
            profile: 'store',
            domain: 'shop.example',
            issuedAt: new DateTimeImmutable('2026-12-01T00:00:00Z'),
            runGrant: $runGrant,
            updatesUntil: new DateTimeImmutable($updatesUntil),
            grantedReleases: $grantedReleases,
            addons: [],
            mode: $mode,
            envelopeDigest: str_repeat('a', 64),
            rawEnvelopeBytes: '{}',
        );
    }

    private function policy(): LocalPolicy
    {
        return $this->policy ?? throw new \LogicException('Fixture not initialized.');
    }

    private function identity(): InstallationIdentity
    {
        return $this->identity ?? throw new \LogicException('Fixture not initialized.');
    }

    private function now(): DateTimeImmutable
    {
        return $this->now ?? throw new \LogicException('Fixture not initialized.');
    }
}
