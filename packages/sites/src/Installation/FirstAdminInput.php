<?php

declare(strict_types=1);

namespace FlexCMS\Sites\Installation;

use FlexCMS\Sites\SiteKey;

final readonly class FirstAdminInput
{
    public function __construct(public SiteKey $key, public string $login, #[\SensitiveParameter] public string $password) {}
}
