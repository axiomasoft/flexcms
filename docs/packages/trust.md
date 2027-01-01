# Доверие к дистрибутивам (Trust)

[Все пакеты](README.md) · [`core/trust`](../../core/trust)

Проверяет подписанные данные, ожидаемые свойства выпуска и последовательность версий. Состояние доверия хранится независимо от импортируемого архива. Развёртыванием занимается [Setup](setup.md).

## Пример

Сопоставьте уже проверенное сообщение с ожидаемым выпуском через [`ReleaseVerifier`](../../core/trust/src/Verify/ReleaseVerifier.php). Для содержимого архива предусмотрен отдельный `verifyArchive`.

```php
$manifest = $verifier->verify($verifiedPayload, $expectation);
```

## Типичная ошибка и защита

Правильная подпись старого выпуска ещё допускает откат. Сверяйте поток, номер последовательности и дайджест с сохранённой границей через `SequenceGuard`. Конфликт номера с другим содержимым требует остановки.

## Стоимость

Чтение и проверка архива растут с его размером. Выполняйте их при подготовке выпуска, вне пути обычного запроса.

<!-- package-reference:start -->

## Сведения из кода

| Что искать | Где смотреть |
| --- | --- |
| Composer | [`flexcms/trust`](../../core/trust/composer.json) · `platform` · `module` |
| Провайдеры Laravel | [`Flex\Trust\TrustServiceProvider`](../../core/trust/src/TrustServiceProvider.php) |
| Модуль Packman | [`Flex\Trust\TrustModule`](../../core/trust/src/TrustModule.php) |
| Префикс модуля | `trs` |
| Фасеты | `WithSchema` |
| Зависит от | — |
| Нужен пакетам | [extensions](extensions.md), [setup](setup.md), [system](system.md) |
| Остальные требования | `axiomasoft/packman-schema ^0.1`, `ext-sodium *`, `ext-zip *`, `illuminate/support ^13.0`, `php >=8.5 <8.7` |

### Интерфейсы

- `Clients` · [`ClientHttpTransport`](../../core/trust/src/Clients/Contracts/ClientHttpTransport.php)

### Хранение данных

| Миграция | Создаваемые таблицы |
| --- | --- |
| [`2026_12_15_000010_create_trs_tables.php`](../../core/trust/database/migrations/2026_12_15_000010_create_trs_tables.php) | `trs_trust_roots`, `trs_sequences`, `trs_receipts` |

<details>
<summary>Связанные тесты (21)</summary>

- [`tests/Acceptance/Bootstrap/BootstrapTrustTest.php`](../../tests/Acceptance/Bootstrap/BootstrapTrustTest.php)
- [`tests/Acceptance/EcosystemUnificationAcceptanceTest.php`](../../tests/Acceptance/EcosystemUnificationAcceptanceTest.php)
- [`tests/Acceptance/Journey/PlatformEndToEndJourneysTest.php`](../../tests/Acceptance/Journey/PlatformEndToEndJourneysTest.php)
- [`tests/Acceptance/Journey/StageOneInstallAndEditionsTest.php`](../../tests/Acceptance/Journey/StageOneInstallAndEditionsTest.php)
- [`tests/Acceptance/Recovery/MissingIntentPhaseTest.php`](../../tests/Acceptance/Recovery/MissingIntentPhaseTest.php)
- [`tests/Acceptance/Recovery/RollbackCodeRecoveryTest.php`](../../tests/Acceptance/Recovery/RollbackCodeRecoveryTest.php)
- [`tests/Feature/Setup/FullInstallerTest.php`](../../tests/Feature/Setup/FullInstallerTest.php)
- [`tests/Feature/Trust/AssembledTrustRootValidityTest.php`](../../tests/Feature/Trust/AssembledTrustRootValidityTest.php)
- [`tests/Issuer/IssuerBoundaryTest.php`](../../tests/Issuer/IssuerBoundaryTest.php)
- [`tests/Unit/Bootstrapper/StageOneProcessTest.php`](../../tests/Unit/Bootstrapper/StageOneProcessTest.php)
- [`tests/Unit/System/WriteBarrierTest.php`](../../tests/Unit/System/WriteBarrierTest.php)
- [`tests/Unit/Trust/CanonicalJsonTest.php`](../../tests/Unit/Trust/CanonicalJsonTest.php)
- [`tests/Unit/Trust/EnvelopeVerifierTest.php`](../../tests/Unit/Trust/EnvelopeVerifierTest.php)
- [`tests/Unit/Trust/LocalPolicyTest.php`](../../tests/Unit/Trust/LocalPolicyTest.php)
- [`tests/Unit/Trust/OfflineLicenseVerificationTest.php`](../../tests/Unit/Trust/OfflineLicenseVerificationTest.php)
- [`tests/Unit/Trust/ReceiptVerifierTest.php`](../../tests/Unit/Trust/ReceiptVerifierTest.php)
- [`tests/Unit/Trust/ReleaseArchiveVerificationTest.php`](../../tests/Unit/Trust/ReleaseArchiveVerificationTest.php)
- [`tests/Unit/Trust/ReleaseVerifierTest.php`](../../tests/Unit/Trust/ReleaseVerifierTest.php)
- [`tests/Unit/Trust/SecretScrubberTest.php`](../../tests/Unit/Trust/SecretScrubberTest.php)
- [`tests/Unit/Trust/SequenceGuardTest.php`](../../tests/Unit/Trust/SequenceGuardTest.php)
- [`tests/Unit/Trust/TrustRootValidityWindowTest.php`](../../tests/Unit/Trust/TrustRootValidityWindowTest.php)

</details>

<!-- package-reference:end -->
