<?php

declare(strict_types=1);

namespace Tests\Unit\Core\Foundation;

use Flex\Foundation\Settings\Data\ResolvedSettingFlags;
use Flex\Foundation\Settings\Data\SettingDefinition;
use Flex\Foundation\Settings\SettingsSchemaRegistry;
use InvalidArgumentException;
use PHPUnit\Framework\TestCase;

final class SettingsFlagsDtoTest extends TestCase
{
    public function test_definition_and_resolved_flags_dto_round_trip(): void
    {
        $registry = new SettingsSchemaRegistry(['mail.host']);
        $registry->define('payments', 'api_key', isSecret: true, allowedLevels: ['tenant', 'site']);
        $registry->define('branding', 'logo_url', publicSafe: true, autoload: true);

        $secretDef = $registry->definition('payments', 'api_key');
        self::assertInstanceOf(SettingDefinition::class, $secretDef);
        self::assertTrue($secretDef->isSecret);
        self::assertTrue($secretDef->allowsScope('site'));
        self::assertFalse($secretDef->allowsScope('global'));

        $flags = $registry->resolveFlags('site', 'payments', 'api_key', requestedSecret: true);
        self::assertInstanceOf(ResolvedSettingFlags::class, $flags);
        self::assertTrue($flags->isSecret);
        self::assertFalse($flags->publicSafe);
        self::assertFalse($flags->autoload);
        self::assertSame(
            $flags->toArray(),
            $registry->resolveFlagsForWrite('site', 'payments', 'api_key', requestedSecret: true, requestedPublicSafe: false, requestedAutoload: false),
        );

        self::assertTrue($registry->isEnvLocked('mail', 'host'));
        self::assertNull($registry->definition('unknown', 'key'));
    }

    public function test_definition_rejects_secret_combined_with_public_safe_or_autoload(): void
    {
        try {
            new SettingDefinition(isSecret: true, publicSafe: true, autoload: false, allowedLevels: null, envLocked: false);
            self::fail('Expected InvalidArgumentException for secret+publicSafe.');
        } catch (InvalidArgumentException) {
            self::addToAssertionCount(1);
        }

        $this->expectException(InvalidArgumentException::class);
        new SettingDefinition(isSecret: true, publicSafe: false, autoload: true, allowedLevels: null, envLocked: false);
    }
}
