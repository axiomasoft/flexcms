<?php

declare(strict_types=1);

require_once dirname(__DIR__, 2).'/delivery/src/Trust/autoload.php';

$loader = new Composer\Autoload\ClassLoader();
$loader->addPsr4('FlexCMS\\Extensions\\', __DIR__);
$loader->addPsr4('FlexCMS\\Extensions\\Blocks\\', dirname(__DIR__).'/blocks');
$loader->register();
