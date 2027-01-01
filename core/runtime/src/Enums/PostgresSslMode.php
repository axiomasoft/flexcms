<?php

declare(strict_types=1);

namespace Flex\Runtime\Enums;

enum PostgresSslMode: string
{
    case Disable = 'disable';
    case Allow = 'allow';
    case Prefer = 'prefer';
    case Require = 'require';
    case VerifyCa = 'verify-ca';
    case VerifyFull = 'verify-full';
}
