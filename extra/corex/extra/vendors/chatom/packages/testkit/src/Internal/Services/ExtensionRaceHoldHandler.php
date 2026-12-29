<?php

declare(strict_types=1);

namespace Chatom\Testkit\Internal\Services;

use Chatom\Documents\Contracts\ExtensionHandler;
use Chatom\Documents\Data\ExtensionActionResult;
use Chatom\Documents\Data\NodeActionContext;
use Chatom\Documents\Data\NodeActionProjection;
use Chatom\Documents\Data\NodeActionReadContext;
use Chatom\Testkit\Internal\Support\StoredValue;
use Packman\Attributes\Internal;

/** Holds an authorized counter mutation inside its receipt transaction for concurrency fixtures. */
#[Internal]
final readonly class ExtensionRaceHoldHandler implements ExtensionHandler
{
    public function __construct(private CounterHandler $counter) {}

    public function handle(NodeActionContext $context): ExtensionActionResult
    {
        $result = $this->counter->handle($context);
        $payload = StoredValue::map(resolve('extension-race-payload'));
        $response = $result->responseState;

        if (($payload['inspect_document'] ?? false) === true) {
            $nodes = $context->message->content->extensionNodes();
            $response['document_label'] = StoredValue::map($nodes[0]['data'] ?? [])['label'] ?? null;
        }

        if (($payload['role'] ?? null) === 'A') {
            MessageRaceHoldStage::signalAndWait($payload);
        }

        return new ExtensionActionResult($result->changed, $response, $result->sharedData, $result->viewerState);
    }

    public function projectAction(NodeActionReadContext $context): NodeActionProjection
    {
        return $this->counter->projectAction($context);
    }
}
