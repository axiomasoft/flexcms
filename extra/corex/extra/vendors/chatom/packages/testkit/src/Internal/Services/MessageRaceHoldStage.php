<?php

declare(strict_types=1);

namespace Chatom\Testkit\Internal\Services;

use Chatom\Messages\Contracts\MessagePipeData;
use Chatom\Operations\Pipeline\OperationContext;
use Chatom\Operations\Pipeline\Stage;
use Chatom\Testkit\Internal\Support\StoredValue;
use Illuminate\Support\Sleep;
use Packman\Attributes\Internal;
use PDO;
use RuntimeException;

/**
 * Holds actor A inside the open send transaction after the message insert.
 * The gate row is written on a second connection so the parent can see it
 * before the receipt transaction commits.
 */
#[Internal]
final class MessageRaceHoldStage implements Stage
{
    public function handle(OperationContext $context): void
    {
        $data = $context->command();
        assert($data instanceof MessagePipeData);
        /** @var array<string, mixed> $payload */
        $payload = resolve('message-race-payload');

        if (($payload['role'] ?? null) === 'A') {
            self::signalAndWait($payload);
        }

    }

    /**
     * @param  array<string, mixed>  $payload
     */
    public static function signalAndWait(array $payload): void
    {
        /** @var array<string, mixed> $connection */
        $connection = $payload['connection'];
        $pdo = self::pdo($connection);
        $pdo->exec('insert into message_race_gate (id) values (1)');
        $statement = $pdo->prepare('select pg_advisory_lock(?)');
        $statement->execute([StoredValue::integer($payload['lock_key'])]);
        $statement->fetch();
    }

    public static function waitForGate(PDO $pdo): void
    {
        $deadline = microtime(true) + 15;

        while (microtime(true) < $deadline) {
            $found = PdoQuery::run($pdo, 'select id from message_race_gate')->fetchColumn();

            if ($found !== false) {
                return;
            }

            Sleep::usleep(20_000);
        }

        throw new RuntimeException('message race gate was not signaled');
    }

    /**
     * @param  array<string, mixed>  $connection
     */
    public static function pdo(array $connection): PDO
    {
        $pdo = new PDO(
            sprintf('pgsql:host=%s;port=%d;dbname=%s', StoredValue::string($connection['host']), StoredValue::integer($connection['port']), StoredValue::string($connection['database'])),
            StoredValue::string($connection['username']),
            StoredValue::string($connection['password']),
            [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION],
        );
        $searchPath = $connection['search_path'] ?? null;

        if (is_string($searchPath) && $searchPath !== '') {
            $pdo->exec('set search_path to '.$pdo->quote($searchPath));
        }

        return $pdo;
    }
}
