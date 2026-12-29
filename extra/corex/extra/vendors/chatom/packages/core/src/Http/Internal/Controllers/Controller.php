<?php

declare(strict_types=1);

namespace Chatom\Http\Internal\Controllers;

use Chatom\Http\Concerns\ResolvesChatomHttp;
use Illuminate\Routing\Controller as BaseController;
use Packman\Attributes\Internal;

#[Internal]
abstract class Controller extends BaseController
{
    use ResolvesChatomHttp;
}
