# CA-31. Удалить утилиты без потребителя из `core/kernel`

**Приоритет:** P2. **Зависимости:** [ADR-013](../../../docs/decisions/ADR-013-local-runtime-topologies.md). **Владелец:** `core/kernel`.

## Объём

- Удалить `core/kernel/src/Money/` (`MoneyAmount`, `ZeroFloatAssertion`).
- Удалить `core/kernel/src/StateMachine/` (`StateMachine`, `TransitionGraph`, `InvalidTransitionException`). **Сохранить** `StateMachineSqlGuard`.
- Удалить `core/kernel/src/Database/Sql/PgTableReferenceScanner.php` (проверив отсутствие потребителей).
- Удалить профильные unit-тесты и неиспользуемую зависимость `brick/math` из `core/kernel/composer.json` (если не осталось потребителей).

## Приёмка

- `scripts/run-qa.sh exec vendor/bin/phpunit tests/Unit tests/Arch`
- `scripts/run-qa.sh exec php -d memory_limit=1G vendor/bin/phpstan analyse --no-progress`
- `lock-editions.php`, `package-reference.php`.
