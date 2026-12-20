# T46 · комплект внутреннего тестирования

Этот каталог содержит read-only gate и короткий порядок повтора. Все данные
синтетические, `APP_ENV=testing`, сеть локальная. Используются только
неизменяемая пара T43 и результаты T44/T45. Архивы не пересобираются.

## Подготовка

Neon монтирует RO `/repo`, `/dist`, `vendor` нужного профиля и артефакты как
`/t43`, `/t44`, `/t45`. Для любого тяжёлого запуска держите общий lock до
teardown:

```sh
flock -x "/home/vostrikov/.local/state/flexcms/w2/stand.lock" sh -ceu '
  sh /repo/tools/release/boot.sh
  rm -f bootstrap/cache/config.php
  export PROFILE_PLAN_SHA256="$(sha256sum bootstrap/plan.json | cut -d" " -f1)"
  php -d memory_limit=512M artisan modules:compile
  # штатная установка в пустом корне, без /app/installer:
  php /tmp/flex-setup.php install
  # затем запустите целевой PHPUnit из раздела ниже
  # всегда остановите свои процессы и удалите свою сеть/контейнеры
'
```

До UI сверяйте `PROFILE`, адрес `cms.t44.test` или `store.t44.test` и область
сохранения. В каждом действии сначала проверяйте `auth/domain/site`, затем
payload. HTTP-проверки должны использовать реальный `assertStatus`. CMS и Store
работают в отдельных окнах и базах. Для CMS проверьте отсутствие `cmz_` и
`str_`, для Store — варианты, превью OfferGrid, самовывоз, один заказ и его
идемпотентный повтор.

## Вход и проверка

Войдите штатным администратором из закрытого `credentials.json`. Соберите сайты
через панель, сохраните снимки S/P/N/X/B и HTTP-статусы, затем проверьте меню,
форму, отзыв и возврат поколения. После UI-проверки выполните только этот gate
на каждом профиле:

```sh
flock -x "/home/vostrikov/.local/state/flexcms/w2/stand.lock" sh -ceu '
  php -d memory_limit=512M vendor/bin/phpunit -c /repo/phpunit.xml \
    /repo/tests/Acceptance/Wave2/WaveTwoJourneyTest.php \
    --fail-on-empty-test-suite --fail-on-skipped
'
```

Gate запускает полный `WholeJourneyTest.php` на CMS и Store, сверяет прямых
потребителей, C1–C10, C3 `deltaDigest`, пару подписанных ZIP, браузерные
домены/статусы и T45 physical PITR. Studio проверяет подписанный комплект без
подключения торговой базы.

## Сброс и восстановление

После прогона удалите только одноразовый корень и свои ресурсы. Для контрольного
возврата используйте `LocalRestoreTest.php` и физический отчёт T45, затем
снова выполните teardown под тем же lock. Не запускайте публикацию наружу,
реальную оплату, push, общие матрицы или дампы.
