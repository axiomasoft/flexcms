<?php

declare(strict_types=1);

namespace Chatom\Operations\Pipeline;

use Packman\Attributes\Spi;
use Packman\Attributes\SpiKind;

/**
 * The fixed skeleton every operation runs through, in declaration order. Lock..Record run inside one space
 * transaction; Reauthorize..Record additionally run inside the idempotency receipt when the command carries
 * a client key. Core Lock stages only read/acquire locks; contributed Db stages run in Project/Record.
 * Admission before Lock may consume a bounded admission budget, but delivers no business work.
 * A throw before Lock writes no domain rows; a throw in Lock..Record rolls the whole operation back;
 * a throw in AfterCommit is reported and never undoes the committed operation.
 */
#[Spi(kind: SpiKind::Call, since: '1.0')]
enum Phase: string
{
    case Prepare = 'prepare';
    case Authorize = 'authorize';
    case Validate = 'validate';
    case Lock = 'lock';
    case Reauthorize = 'reauthorize';
    case Persist = 'persist';
    case Project = 'project';
    case Record = 'record';
    case AfterCommit = 'after_commit';

    /** @return list<self> */
    public static function ordered(): array
    {
        return self::cases();
    }

    public function transactional(): bool
    {
        return match ($this) {
            self::Lock, self::Reauthorize, self::Persist, self::Project, self::Record => true,
            default => false,
        };
    }

    /** Whether a plugin may add stages here. Persist holds exactly the one core write. */
    public function contributable(): bool
    {
        return $this !== self::Persist;
    }

    /** Stages of these phases may replace the command with a normalized copy; later phases see it frozen. */
    public function mayReplaceCommand(): bool
    {
        return $this === self::Prepare || $this === self::Validate;
    }

    public function allows(Effects $effects): bool
    {
        return match ($effects) {
            Effects::None => true,
            Effects::Db => in_array($this, [self::Lock, self::Persist, self::Project, self::Record], true),
            Effects::Admission => in_array($this, [self::Prepare, self::Authorize, self::Validate], true),
            Effects::Dispatch => $this === self::AfterCommit,
        };
    }
}
