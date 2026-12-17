<?php

declare(strict_types=1);

use Illuminate\Contracts\Console\Kernel;
use Packman\Modules\Contracts\Lifecycle\ModuleActivationGate;
use Symfony\Component\Console\Input\ArrayInput;
use Symfony\Component\Console\Output\ConsoleOutput;

require getcwd().'/vendor/autoload.php';
$app = require getcwd().'/bootstrap/app.php';
$kernel = $app->make(Kernel::class);
$kernel->bootstrap();
if ($argv[1] === 'gate') {
    // Exercise the actual Packman aggregate with no configured policy.
    $app->instance(ModuleActivationGate::class, new (app(ModuleActivationGate::class)::class)(
        new Illuminate\Foundation\Application(getcwd()),
    ));
    Illuminate\Foundation\Application::setInstance($app);
} else {
    $app['events']->listen('extensions.handler.ready', static function () {
        echo "paused\n";
        fflush(STDOUT);
        if (trim((string) fgets(STDIN)) !== 'continue') {
            throw new RuntimeException('interrupted');
        }
    });
}
$input = new ArrayInput(['command' => 'flex:extensions:run', '--once' => true]);
$code = $kernel->handle($input, new ConsoleOutput());
$kernel->terminate($input, $code);
exit($code);
