<?php

declare(strict_types=1);

namespace Chatom\Broadcasting\Internal\Services;

use Chatom\Broadcasting\Internal\Settings\BroadcastingSettings;
use Illuminate\Contracts\Container\Container;
use Illuminate\Support\Facades\Log;
use Packman\Attributes\Internal;
use Throwable;

/**
 * Keeps one realtime envelope under the configured byte budget. Only the optional, derivable
 * `content` and `body` fields of `data` are dropped (content first), and `partial: true` tells
 * the client to hydrate through GET /messages/{message}. Required fields never change; an
 * envelope that still exceeds the budget is published in its minimal form and logged.
 */
#[Internal]
final readonly class PayloadBudget
{
    public function __construct(private Container $container) {}

    /**
     * @param  array<string, mixed>  $envelope
     * @return array<string, mixed>
     */
    public function fit(array $envelope): array
    {
        $budget = $this->budget();

        if ($this->size($envelope) <= $budget) {
            return $envelope;
        }

        $data = $envelope['data'] ?? null;

        if (is_array($data) && (array_key_exists('content', $data) || array_key_exists('body', $data))) {
            $data['partial'] = true;

            foreach (['content', 'body'] as $field) {
                unset($data[$field]);
                $envelope['data'] = $data;

                if ($this->size($envelope) <= $budget) {
                    return $envelope;
                }
            }
        }

        return $envelope;
    }

    /** Report only outside Record; fitting a durable snapshot must remain free of logging I/O.
     * @param  array<string, mixed>  $envelope
     */
    public function report(array $envelope): void
    {
        if ($this->size($envelope) <= $this->budget()) {
            return;
        }

        try {
            Log::warning('chatom.broadcasting.payload_over_budget', [
                'event' => $envelope['type'] ?? null,
                'id' => $envelope['id'] ?? null,
                'bytes' => $this->size($envelope),
                'budget' => $this->budget(),
            ]);
        } catch (Throwable) {
            // Optional telemetry cannot consume a required transport's retry budget.
        }
    }

    private function budget(): int
    {
        return $this->container->bound(BroadcastingSettings::class)
            ? $this->container->make(BroadcastingSettings::class)->maxPayloadBytes
            : BroadcastingSettings::DEFAULT_MAX_PAYLOAD_BYTES;
    }

    /** @param array<string, mixed> $envelope */
    private function size(array $envelope): int
    {
        // Count the escaped representation too: a transport may use PHP's default JSON flags.
        $json = json_encode($envelope, JSON_PARTIAL_OUTPUT_ON_ERROR);

        return $json === false ? 0 : strlen($json);
    }
}
