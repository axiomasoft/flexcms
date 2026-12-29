<?php

declare(strict_types=1);

namespace Chatom\Diagnostics\Internal\Services;

use Chatom\Operations\Internal\Services\FingerprintVersions;
use Packman\Attributes\Internal;

/**
 * Privacy-safe receipt diagnostics.
 *
 * Labels are a closed set. Client keys, actor ids, fingerprints and message
 * bodies are not accepted as labels.
 */
#[Internal]
final class ReceiptDiagnostics
{
    /**
     * @return array{code: string, retention_horizon: string, fingerprint_versions: list<int>, labels: list<string>}
     */
    public static function describe(): array
    {
        return [
            'code' => 'RCPT-RET-001',
            'retention_horizon' => 'none',
            'fingerprint_versions' => FingerprintVersions::SUPPORTED,
            'labels' => ['operation', 'outcome'],
        ];
    }

    /**
     * @return array{operation: string, outcome: string|null}
     */
    public static function labels(string $operation, ?string $outcome): array
    {
        return [
            'operation' => self::operation($operation),
            'outcome' => self::outcome($outcome),
        ];
    }

    private static function operation(string $operation): string
    {
        return in_array($operation, ['message.send', 'extension.act'], true) ? $operation : 'other';
    }

    private static function outcome(?string $outcome): ?string
    {
        return in_array($outcome, ['created', 'unchanged'], true) ? $outcome : null;
    }
}
