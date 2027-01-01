# Изоляция тестовых ресурсов (Testing)

[Все пакеты](README.md) · [`core/testing`](../../core/testing)

Помогает создавать изолированное окружение PostgreSQL и проверять принадлежность базы конкретному запуску. Используйте только в тестовой инфраструктуре.

## Пример

Перед очисткой проверьте физическую принадлежность через [`TestResourceGuard`](../../core/testing/src/TestResourceGuard.php). Этот фрагмент только читает сведения о ресурсе.

```php
$owner = $guard->assertOwnedDestructiveTarget($database);
```

## Типичная ошибка и защита

Совпадения имени базы недостаточно. Защита сверяет среду, хост, запуск, OID и метку владельца. При `UnsafeDatabaseTargetException` прекратите очистку и проверьте конфигурацию запуска.

## Стоимость

На проверку требуется чтение системного каталога. В параллельных тестах отдельно измеряйте создание временных баз и число занятых подключений.

<!-- package-reference:start -->

## Сведения из кода

| Что искать | Где смотреть |
| --- | --- |
| Composer | [`flexcms/testing`](../../core/testing/composer.json) · `platform` · `library` |
| Провайдеры Laravel | — |
| Модуль Packman | — |
| Зависит от | [kernel](kernel.md) `2.0.0`, [runtime](runtime.md) `2.0.0` |
| Нужен пакетам | — |
| Остальные требования | `ext-json *`, `ext-pdo *`, `ext-pdo_pgsql *`, `ext-posix *`, `laravel/framework ^13.0`, `php >=8.5 <8.7`, `phpunit/phpunit ^11.5 \|\| ^12.0 \|\| ^13.0` |

### Интерфейсы

- `src` · [`DatabaseCatalog`](../../core/testing/src/DatabaseCatalog.php)

### Хранение данных

Миграций в пакете нет.

<details>
<summary>Связанные тесты (2)</summary>

- [`tests/Unit/Core/CorePackagesSmokeTest.php`](../../tests/Unit/Core/CorePackagesSmokeTest.php)
- [`tests/Unit/Core/Testing/GuardedPostgresProvisionerTest.php`](../../tests/Unit/Core/Testing/GuardedPostgresProvisionerTest.php)

</details>

<!-- package-reference:end -->
