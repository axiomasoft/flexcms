<?php

declare(strict_types=1);

namespace Chatom\Configuration\Internal\Sections;

use Chatom\Audit\Contracts\IdempotentAuditSink;
use Chatom\Audit\Internal\DatabaseAuditRecorder;
use Chatom\Configuration\Internal\Settings\OperationRecorders;
use Chatom\Telemetry\Contracts\SignalRecorder;
use Chatom\Telemetry\Internal\NullSignalRecorder;
use Packman\Attributes\Internal;
use Packman\Config\Contracts\ConfigReader;
use Packman\Config\Contracts\ConfigSection;

#[Internal]
final class OperationsSection implements ConfigSection
{
    public function key(): string
    {
        return 'chatom.operations';
    }

    public function settingsClass(): string
    {
        return OperationRecorders::class;
    }

    public function compile(ConfigReader $config): OperationRecorders
    {
        return new OperationRecorders($config->className('signal_recorder', NullSignalRecorder::class, SignalRecorder::class, doc: 'SignalRecorder class for operation telemetry; null keeps the built-in no-op recorder.'), $config->className('audit_recorder', DatabaseAuditRecorder::class, IdempotentAuditSink::class, doc: 'IdempotentAuditSink class; null keeps the built-in database recorder.'));
    }
}
