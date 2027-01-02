<?php

declare(strict_types=1);

namespace Flex\Foundation\Modules\Contracts;

use Flex\Foundation\Messaging\Contracts\OutboxEventConsumer;

/**
 * Declares the stored events of a module. Returns only scalars and class names:
 *
 *     return [
 *         'publishes' => [SubmissionReceived::class],
 *         'consumers' => ['flexcms/forms:deliver_submission' => DeliverFormSubmission::class],
 *     ];
 *
 * A consumer is a class with `handle(ExecutionContext $context, SubmissionReceived $event)`. Its name identifies
 * the processed events, so a renamed consumer receives the kept ones again. The array form serves a handler that
 * reads the stored row itself ({@see OutboxEventConsumer}).
 */
interface WithEvents
{
    /**
     * @return array{
     *     publishes?: list<string>,
     *     consumers?: array<array-key, class-string|array{event: string, version: int, handler: class-string, consumer?: string}>,
     *     listens?: array<string, list<class-string>>,
     * }
     */
    public function events(): array;
}
