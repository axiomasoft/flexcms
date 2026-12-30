# Пример 05: Подключение подписанного `type: "artifact"` `flexcms` во `flexcrm` (`P10`)

## 1. `flexcrm/architecture/manifests/platform-lock.json`

```json
{
  "format": "flexcrm.platform-lock.v1",
  "platform": "flexcms",
  "version": "3.0.0",
  "source_commit": "0000000000000000000000000000000000000000",
  "manifest_sha256": "1111111111111111111111111111111111111111111111111111111111111111",
  "sig_key_id": "flexcms-release-2026-01",
  "dest": ".private-platform/flexcms/dist",
  "packages": [
    "flexcms/sdk",
    "flexcms/kernel",
    "flexcms/wire",
    "flexcms/outbox",
    "flexcms/runtime",
    "flexcms/panels",
    "flexcms/testing"
  ]
}
```

## 2. Корневой `flexcrm/composer.json` (путь от корня!)

```json
{
  "repositories": [
    {
      "type": "artifact",
      "url": ".private-platform/flexcms/dist"
    }
  ],
  "require-dev": {
    "flexcms/testing": "3.0.0"
  }
}
```

## 3. Клеточный `flexcrm/apps/crm/composer.json` (путь от клетки!)

```json
{
  "repositories": [
    {
      "type": "artifact",
      "url": "../../.private-platform/flexcms/dist"
    }
  ],
  "require": {
    "flexcms/sdk": "3.0.0",
    "flexcms/kernel": "3.0.0",
    "flexcms/wire": "3.0.0",
    "flexcms/outbox": "3.0.0",
    "flexcms/runtime": "3.0.0",
    "flexcms/panels": "3.0.0"
  }
}
```
