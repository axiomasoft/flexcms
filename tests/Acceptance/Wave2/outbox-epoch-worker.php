<?php

declare(strict_types=1);

use FlexCMS\Delivery\Schema\DisposableDatabaseGuard;
use FlexStore\Storefront\Events\OutboxDispatcher;
use Illuminate\Contracts\Console\Kernel;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Support\Facades\DB;

require_once getcwd().'/vendor/autoload.php';
if (is_file(getcwd().'/bootstrap/local-autoload.php')) {
    require_once getcwd().'/bootstrap/local-autoload.php';
}

$app = require getcwd().'/bootstrap/app.php';
$app->make(Kernel::class)->bootstrap();
$db = DB::connection();
DisposableDatabaseGuard::fromEnvironment()->assertDisposable($db, (string) getenv('DB_DATABASE'));
$input = json_decode(stream_get_contents(STDIN), true, flags: JSON_THROW_ON_ERROR);
config(['storefront.receiver' => $input['receiver']]);
$pid = (int) $db->selectOne('select pg_backend_pid() as pid')->pid;
$db->statement("set lock_timeout = '12s'");

if ($input['first']) {
    // Stop after the signed GET and both row locks. Only release when PostgreSQL
    // confirms that the other backend is actually waiting on this transaction.
    $db->listen(static function (QueryExecuted $query) use ($db, $input, $pid): void {
        if (! str_contains($query->sql, 'cmz_outbox_messages') || ! str_contains($query->sql, 'for update')) {
            return;
        }
        file_put_contents($input['ready'], (string) $pid);
        $deadline = microtime(true) + 10;
        do {
            if ($db->selectOne('select pg_backend_pid() = any(pg_blocking_pids(?)) as blocked', [$input['parent']])->blocked) {
                return;
            }
            usleep(10000);
        } while (microtime(true) < $deadline);
        throw new RuntimeException('Expected a competing writer blocked on the installation marker.');
    });
} else {
    file_put_contents($input['ready'], (string) $pid);
}

$result = app(OutboxDispatcher::class)->reconcile($input['event'], $input['order'], new DateTimeImmutable($input['time']));
file_put_contents($input['result'], json_encode($result, JSON_THROW_ON_ERROR));
