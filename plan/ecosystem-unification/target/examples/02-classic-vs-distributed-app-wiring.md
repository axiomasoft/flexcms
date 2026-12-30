# Пример 02: Один вызов `OperationBus` в `classic` и `distributed`

## 1. Код вызывающего модуля (не меняется при смене топологии)

```php
<?php

declare(strict_types=1);

use FlexCMS\Operations\OperationBus;
use FlexCMS\Operations\OperationContext;

final readonly class SubmitLeadHandler
{
    public function __construct(
        private OperationBus $bus,
    ) {}

    public function handle(string $email, string $name, OperationContext $ctx, string $idempotencyKey): string
    {
        $result = $this->bus->dispatch(
            operationId: 'crm.leads.create',
            input: ['email' => $email, 'name' => $name],
            context: $ctx,
            idempotencyKey: $idempotencyKey,
        );

        return (string) $result->data['lead_id'];
    }
}
```

## 2. Скомпилированная топология `classic` (`bootstrap/cache/flex-topology.php`)

```json
{
  "format": "flexcms.topology.v1",
  "appId": "cms-box",
  "topology": "classic",
  "isolationMode": "single",
  "outboxDriver": "classic",
  "routes": {
    "crm.leads.*": { "transport": "local" },
    "seo.*": { "transport": "local" },
    "store.*": { "transport": "local" }
  }
}
```

## 3. Скомпилированная топология `distributed` (`apps/cms/bootstrap/cache/flex-topology.php`)

```json
{
  "format": "flexcms.topology.v1",
  "appId": "cms-web",
  "topology": "distributed",
  "isolationMode": "tenant",
  "outboxDriver": "partitioned-pg",
  "routes": {
    "seo.*": { "transport": "local" },
    "crm.leads.*": { "transport": "wire", "targetApp": "crm", "timeoutMs": 3000 },
    "store.*": { "transport": "wire", "targetApp": "store", "timeoutMs": 2500 }
  }
}
```
