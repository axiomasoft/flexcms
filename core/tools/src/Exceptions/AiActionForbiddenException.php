<?php

declare(strict_types=1);

namespace FlexCMS\Tools\Exceptions;

use RuntimeException;

/**
 * RFC 9457 Problem Details exception for blocked AI agent operations (K05).
 */
final class AiActionForbiddenException extends RuntimeException
{
    public const string PROBLEM_TYPE = 'urn:flexcms:problem:ai-action-forbidden';

    public const string PROBLEM_CODE = 'ai_action_forbidden';

    public function __construct(
        public readonly string $category,
        public readonly string $instance = '/mcp/v1/tools/call',
        public readonly string $correlationId = '',
    ) {
        parent::__construct(sprintf(
            'Principal kind ai_agent cannot execute operation category %s.',
            $category,
        ), 403);
    }

    /**
     * @return array{
     *     type: string,
     *     title: string,
     *     status: int,
     *     detail: string,
     *     instance: string,
     *     code: string,
     *     correlation_id: string,
     * }
     */
    public function toProblemDetails(): array
    {
        return [
            'type' => self::PROBLEM_TYPE,
            'title' => 'Action forbidden for AI agent',
            'status' => 403,
            'detail' => $this->getMessage(),
            'instance' => $this->instance,
            'code' => self::PROBLEM_CODE,
            'correlation_id' => $this->correlationId,
        ];
    }
}
