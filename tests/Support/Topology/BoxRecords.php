<?php

declare(strict_types=1);

namespace Tests\Support\Topology;

use Flex\Foundation\Invocation\Contracts\OperationHandler;
use Flex\Foundation\Invocation\Contracts\RequestContext;
use Illuminate\Database\DatabaseManager;

/** Intentionally omits tenant predicates to exercise the database policies independently of the ORM. */
final readonly class BoxRecords implements OperationHandler
{
    public function __construct(private DatabaseManager $database) {}

    public function handle(RequestContext $context, array $input, array $parameters = []): array
    {
        $db = $this->database->connection();
        if (isset($parameters['writeTo'])) {
            $db->table('box_records')->insert([
                'account_id' => $context->tenant()->id(),
                'scope_id' => $parameters['writeTo'],
                'title' => 'written',
            ]);
        }

        return [
            'isolation' => $db->scalar('SHOW transaction_isolation'),
            'readOnly' => $db->scalar('SHOW transaction_read_only'),
            'role' => $db->scalar('SELECT current_user'),
            'login' => $db->scalar('SELECT session_user'),
            'rls' => $db->scalar("SELECT row_security_active('box_records')"),
            'plan' => $db->scalar('EXPLAIN (FORMAT JSON) SELECT * FROM box_records'),
            'titles' => $db->table('box_records')->orderBy('title')->pluck('title')->all(),
        ];
    }
}
