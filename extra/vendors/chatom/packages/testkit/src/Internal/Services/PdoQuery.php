<?php

declare(strict_types=1);

namespace Chatom\Testkit\Internal\Services;

use Packman\Attributes\Internal;
use PDO;
use PDOStatement;
use RuntimeException;

#[Internal]
final class PdoQuery
{
    public static function run(PDO $pdo, string $sql): PDOStatement
    {
        $statement = $pdo->query($sql);

        if ($statement === false) {
            throw new RuntimeException('Test database query failed.');
        }

        return $statement;
    }
}
