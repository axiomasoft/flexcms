<?php

declare(strict_types=1);

namespace Chatom\Telemetry\Enums;

use Chatom\Repair\Contracts\Projection;
use Packman\Attributes\Spi;
use Packman\Attributes\SpiKind;

/**
 * The projections core verifies and rebuilds (PRJ-*). Plugins add theirs as their own Projection enum.
 *
 * @api
 */
#[Spi(kind: SpiKind::Call, since: '1.0')]
enum ProjectionCode: string implements Projection
{
    case Position = 'PRJ-POSITION';
    case Revision = 'PRJ-REVISION';
    case PublicRead = 'PRJ-PUBLIC-READ';
    case Reaction = 'PRJ-REACTION';
    case MemberCount = 'PRJ-MEMBER-COUNT';
    case Activity = 'PRJ-ACTIVITY';
    case Receipt = 'PRJ-RECEIPT';
    case Attempt = 'PRJ-ATTEMPT';
    case ThreadRoot = 'PRJ-THREAD-ROOT';
}
