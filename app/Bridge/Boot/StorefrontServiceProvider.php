<?php

declare(strict_types=1);

namespace App\Bridge\Boot;

require_once dirname(__DIR__).'/packages/storefront/src/autoload.php';

final class StorefrontServiceProvider extends \FlexStore\Storefront\StorefrontServiceProvider {}
