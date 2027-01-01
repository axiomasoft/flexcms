# Первый запуск и выпуск

[К списку задач](README.md) · [Чек-лист выпуска](../release-checklist.md)

## 1. Развернуть рабочую копию и проверить установку

1. Установите Docker с Compose. Проверьте наличие локального образа `flexcms-t01:p1`. Если его нет, соберите образ из [закреплённого Dockerfile](../../tools/release/Dockerfile). Первой установке зависимостей нужен доступ к архивам Composer или уже заполненный кеш.
2. Выполните команды ниже из корня проекта. [Скрипт QA](../../scripts/run-qa.sh) монтирует рабочую копию в `/repo`, кеш Composer в `/tmp/composer-cache` и устанавливает `APP_ENV=testing`. Команды Artisan видят изменения в рабочем дереве.
3. Для репетиции установки используйте отдельное окружение с [тестовыми кластерами PG17](../../docker-compose.test.yml). Убедитесь, что порты 55431 и 55432 свободны. [FullInstallerTest](../../tests/Feature/Setup/FullInstallerTest.php) **пересоздаёт и удаляет базы** `full_inst_*`. Не подключайте к нему рабочие базы.

```sh
docker image inspect flexcms-t01:p1 >/dev/null || docker build -t flexcms-t01:p1 -f tools/release/Dockerfile .
scripts/run-qa.sh vendor-verify
scripts/run-qa.sh exec composer install --prefer-dist --no-interaction --no-progress --no-scripts
scripts/run-qa.sh exec composer test:core-unit
scripts/run-qa.sh pg tests/Feature/Setup/FullInstallerTest.php
```

Проверка собирает архив, распаковывает его в закрытый каталог и доводит установку CMS до `ready: true`. Для собственного стенда выберите [топологию](../operations/TOPOLOGIES.md), подготовьте защищённые параметры и проверенный архив. [StageOne](../../bootstrapper/src/StageOne.php) передаёт дочернему процессу ссылку на конфигурацию, идентификаторы операции и релиза, путь к закрытому состоянию и хеш дерева. Оставьте проверку дерева и блокировки в этом процессе установки.

Перед приёмом трафика проверьте [параметры установки](../../config/flexcms.php), миграцию `site_sites.app_id`, активную привязку домена, [правила раздачи медиа](../deploy/nginx-media.conf) и готовность рабочих процессов. Уберите `public/flex-setup.php`. В тесте и рабочей среде используются разные ключи доверия. Приведённые команды запускают тестовую среду.

## 23. Собрать издания и проверить воспроизводимость

1. Сверьте [состав приложения](composition.md), зависимые пакеты и файлы `composer.lock` в [platform-core](../../editions/platform-core/composer.json), [cms](../../editions/cms/composer.json) и [agency](../../editions/agency/composer.json). Если сознательно меняли входы сборки, выполните `scripts/run-qa.sh exec php tools/release/lock-editions.php` и проверьте разницу в `editions/` и `config/platform/`. [Генератор](../../tools/release/lock-editions.php) перезаписывает эти файлы.
2. Подготовьте тестовые кластеры и заполненный кеш архивов Composer. [Сборщик](../../tools/release/build-editions.php) создаёт и удаляет временные БД для профиля релиза, проверяет хеши и происхождение пакетов, отключает сеть Composer и требует **новые** выходные каталоги. Выберите свободные имена внутри `build/`, чтобы сохранить результаты после выхода контейнера.
3. Повторите сборку на том же коммите. [Сравнение](../../tools/release/compare-editions.php) должно вывести `OK` для всех трёх изданий, подтвердить одинаковые артефакты и отсутствие расхождений общих зависимостей.

```sh
scripts/run-qa.sh pg tests/Feature/Schema/SchemaGroupExecutorTest.php
scripts/run-qa.sh exec php tools/release/build-editions.php /repo/build/release-a
scripts/run-qa.sh exec php tools/release/build-editions.php /repo/build/release-b
scripts/run-qa.sh exec php tools/release/compare-editions.php /repo/build/release-a/editions /repo/build/release-b/editions
```

У каждого издания проверьте `application.zip`, манифест и перечень зависимостей. [Проверка изоляции](../../tests/Arch/EditionIsolationTest.php) помогает найти случайную зависимость платформы от CMS. Перед активацией пройдите [процедуру выпуска и отката](../operations/RECOVERY-AND-RELEASE.md).

## 25. Найти причину ошибки

1. Запишите SHA, издание, топологию, идентификатор операции, канал и область действия. Для HTTP сохраните из [ответа об ошибке](../../core/operations/src/Errors/Laravel/ProblemProjection.php) `status`, `code`, `category`, `retryable` и при наличии `path`. Удалите токены и персональные данные.
2. На настроенной копии с доступом к её БД выполните `scripts/run-qa.sh exec php artisan flex:doctor --json`. [Doctor](../../core/system/src/Release/Console/DoctorCommand.php) возвращает `errors`, `warnings`, `failedOutboxEvents` и `disabledFeatures`. Проверьте код выхода и `ok`.
3. Выберите следующую проверку по признаку. После устранения причины повторите исходный запрос в той же области и убедитесь, что запрос к чужому сайту по-прежнему отклоняется.

| Признак | Куда смотреть |
| --- | --- |
| HTTP 421 | Идентификатор установки, домен, префикс пути, активность привязки и [выбор сайта](../../packages/site/src/Http/ResolveSite.php). |
| `operations.operation_not_found` | Код издания, `operations()`, оба скомпилированных реестра, версия v2 и [объявление операции](operations.md). |
| `bus_in_transaction` | Найдите исходную транзакцию на любом подключении и [перенесите вызов на подходящую границу](data.md). |
| `outbox_failed_events` | Проверьте версию события, обработчик и состояние доставки по [руководству outbox](events.md). |
| `write_barrier_active` | Проверьте незавершённое восстановление или переключение выпуска. Следуйте процедуре оператора, сохраните барьер до завершения проверок. |
