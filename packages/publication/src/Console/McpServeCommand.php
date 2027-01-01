<?php

declare(strict_types=1);

namespace Flex\Publication\Console;

use Flex\Access\Enums\PrincipalKind;
use Flex\Publication\Mcp\CmsMcpServerFactory;
use Illuminate\Console\Command;

/**
 * Line-delimited JSON-RPC 2.0 `stdio` MCP 2025-11-25 server for local AI coding agents and CLI runners.
 */
final class McpServeCommand extends Command
{
    #[\Override]
    protected $signature = 'flex:mcp:serve
        {--agent-client-id=flexcms-cli : Logical MCP client identifier recorded in audit logs}
        {--principal-kind=ai_agent : Principal kind (ai_agent|staff)}
        {--principal-id=00000000-0000-7000-8000-000000000000 : Delegating principal UUID}
        {--once : Read and dispatch a single JSON-RPC line from STDIN (or --payload) then exit}
        {--payload= : Optional single JSON-RPC payload for non-interactive invocation}';

    #[\Override]
    protected $description = 'Runs the FlexCMS MCP 2025-11-25 JSON-RPC 2.0 server over stdio.';

    public function handle(CmsMcpServerFactory $factory): int
    {
        $rawKind = $this->option('principal-kind');
        $principalKind = is_string($rawKind) && $rawKind === 'staff'
            ? PrincipalKind::Staff
            : PrincipalKind::AiAgent;

        $rawPrincipalId = $this->option('principal-id');
        $principalId = is_string($rawPrincipalId) && trim($rawPrincipalId) !== ''
            ? trim($rawPrincipalId)
            : '00000000-0000-7000-8000-000000000000';

        $rawClientId = $this->option('agent-client-id');
        $agentClientId = is_string($rawClientId) && trim($rawClientId) !== ''
            ? trim($rawClientId)
            : 'flexcms-cli';

        $server = $factory->build();
        $payload = $this->option('payload');
        if (is_string($payload) && trim($payload) !== '') {
            $result = $server->dispatchJson(
                rawJson: $payload,
                principalKind: $principalKind,
                principalId: $principalId,
                agentClientId: $agentClientId,
                instance: 'stdio://flex:mcp:serve',
            );
            if ($result['body'] !== null) {
                $this->output->writeln(json_encode($result['body'], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR));
            }

            return $result['httpStatus'] >= 400 ? self::FAILURE : self::SUCCESS;
        }

        $once = $this->option('once') === true;
        $stdin = fopen('php://stdin', 'r');
        if (! is_resource($stdin)) {
            $this->error('Unable to open STDIN stream.');

            return self::FAILURE;
        }

        try {
            while (($line = fgets($stdin)) !== false) {
                $trimmed = trim($line);
                if ($trimmed === '') {
                    continue;
                }

                $result = $server->dispatchJson(
                    rawJson: $trimmed,
                    principalKind: $principalKind,
                    principalId: $principalId,
                    agentClientId: $agentClientId,
                    instance: 'stdio://flex:mcp:serve',
                );
                if ($result['body'] !== null) {
                    $this->output->writeln(json_encode($result['body'], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR));
                }

                if ($once) {
                    break;
                }
            }
        } finally {
            fclose($stdin);
        }

        return self::SUCCESS;
    }
}
