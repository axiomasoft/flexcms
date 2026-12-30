<?php

declare(strict_types=1);

namespace FlexCMS\Runtime\Http;

use FlexCMS\Outbox\Consumer\ConsumerDiagnosticsReader;
use Illuminate\Contracts\Config\Repository as ConfigRepository;
use Illuminate\Database\DatabaseManager;
use Illuminate\Http\JsonResponse;
use Throwable;

final readonly class ReadyController
{
    public function __construct(
        private DatabaseManager $db,
        private ConfigRepository $config,
    ) {}

    public function __invoke(): JsonResponse
    {
        try {
            $connectionName = $this->config->get('runtime.readiness_connection');
            $schema = $this->config->get('runtime.readiness_schema', 'integration');
            $db = $this->db->connection(is_string($connectionName) ? $connectionName : null);
            $result = (new ConsumerDiagnosticsReader(is_string($schema) && $schema !== '' ? $schema : 'integration'))->read($db);

            return new JsonResponse($result->toArray(), $result->readyStatusCode(), ['Cache-Control' => 'no-store']);
        } catch (Throwable) {
            return new JsonResponse(['ready' => false], 503, ['Cache-Control' => 'no-store']);
        }
    }
}
