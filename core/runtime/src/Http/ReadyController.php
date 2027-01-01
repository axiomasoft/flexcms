<?php

declare(strict_types=1);

namespace Flex\Runtime\Http;

use Flex\Foundation\Config\Data\RuntimeOptions;
use Flex\Outbox\Consumer\ConsumerDiagnosticsReader;
use Illuminate\Database\DatabaseManager;
use Illuminate\Http\JsonResponse;
use Throwable;

final readonly class ReadyController
{
    public function __construct(
        private DatabaseManager $db,
        private RuntimeOptions $config,
    ) {}

    public function __invoke(): JsonResponse
    {
        try {
            $db = $this->db->connection($this->config->readinessConnection);
            $result = (new ConsumerDiagnosticsReader($this->config->readinessSchema))->read($db);

            return new JsonResponse($result->toArray(), $result->readyStatusCode(), ['Cache-Control' => 'no-store']);
        } catch (Throwable) {
            return new JsonResponse(['ready' => false], 503, ['Cache-Control' => 'no-store']);
        }
    }
}
