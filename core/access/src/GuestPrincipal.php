<?php

declare(strict_types=1);

namespace CoreX\Access;

use CoreX\Access\Enums\PrincipalKind;
use CoreX\Context\Contracts\Principal as PrincipalContract;
use CoreX\Context\Enums\PrincipalType;
use Override;

/**
 * Single immutable guest principal singleton (K04).
 */
final readonly class GuestPrincipal implements PrincipalContract
{
    public const string ID = 'guest';

    private function __construct() {}

    public static function instance(): self
    {
        /** @var self|null $instance */
        static $instance = null;

        return $instance ??= new self;
    }

    public function kind(): PrincipalKind
    {
        return PrincipalKind::Guest;
    }

    #[Override]
    public function principalType(): PrincipalType
    {
        return PrincipalType::User;
    }

    #[Override]
    public function principalId(): string
    {
        return self::ID;
    }

    public function asPrincipal(): Principal
    {
        return new Principal(PrincipalKind::Guest, self::ID);
    }
}
