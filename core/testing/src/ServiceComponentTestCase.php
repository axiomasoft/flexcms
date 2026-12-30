<?php

declare(strict_types=1);

namespace FlexCMS\Testing;

use FlexCMS\Runtime\PostgresIdentity;
use Illuminate\Contracts\Config\Repository;
use Illuminate\Contracts\Console\Kernel;
use Illuminate\Database\Connection;
use Illuminate\Database\DatabaseManager;
use Illuminate\Foundation\Application;
use Illuminate\Foundation\Testing\TestCase;
use RuntimeException;

abstract class ServiceComponentTestCase extends TestCase
{
    private ?Application $bootedApp = null;

    public function createApplication(): Application
    {
        $path = getenv('TEST_SERVICE_PATH');
        if ($path === false || ! is_file($path.'/bootstrap/app.php')) {
            throw new RuntimeException('TEST_SERVICE_PATH must identify the cell under test.');
        }
        $app = require $path.'/bootstrap/app.php';
        if (! $app instanceof Application) {
            throw new RuntimeException('Cell bootstrap must return a Laravel Application instance.');
        }
        $app->make(Kernel::class)->bootstrap();
        $this->verifyRuntimeConnection($app);

        return $this->bootedApp = $app;
    }

    final protected function runtimeConnection(): Connection
    {
        if ($this->bootedApp === null) {
            throw new RuntimeException('Service application has not booted.');
        }

        return $this->verifyRuntimeConnection($this->bootedApp);
    }

    private function verifyRuntimeConnection(Application $app): Connection
    {
        $role = $app->make(Repository::class)->get('runtime.runtime_role');
        $db = $app->make(DatabaseManager::class)->connection();
        if (getenv('APP_ENV') !== 'testing' || ! is_string($role) || ! str_ends_with($role, '_runtime')
            || $db->getDriverName() !== 'pgsql' || $db->getConfig('username') !== $role) {
            throw new RuntimeException('Component tests require the cell runtime LOGIN role.');
        }
        $app->make(LaravelDestructiveGuard::class)->assertOwned($db);
        PostgresIdentity::verify($db->getPdo(), $db->getDatabaseName(), $role, restricted: true);

        return $db;
    }
}
