<?php

declare(strict_types=1);

namespace FlexCMS\Sites\Context;

enum PublicAction: string
{
    case Read = 'pages.read_public';
    case SubmitForm = 'forms.submit';
}
