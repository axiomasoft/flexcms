# Запуск 14 фаз унификации `FlexCMS + FlexCRM` через супервизор

> [!IMPORTANT]
> **Перед запуском `P01`** подтвердите единственное микро-решение `M01` в [DECISION-REGISTER.md](DECISION-REGISTER.md) (канонические Composer-имена 5 PHP-вендоров: `axiomasoft/*` или короткие OSS-имена в upstream) и проверьте, что `packman@22c62dbb` опубликован в upstream (`UR-01`).

## 1. Подготовка на другой машине и Preflight

Склонируйте `flexcms` и `flexcrm` как соседние каталоги (`<workspace>/flexcms` и `<workspace>/flexcrm`). Если пути или базовые ветки отличаются, задайте переменные окружения:

```bash
export FLEXCMS_REPO_PATH=/path/to/flexcms       # по умолчанию "."
export FLEXCRM_REPO_PATH=/path/to/flexcrm       # по умолчанию "../flexcrm"
export FLEXCMS_BASE_REF=main
export FLEXCRM_BASE_REF=main
```

Выполнять из корня `<flexcms-root>`:

```bash
chmod +x plan/ecosystem-unification/target/check_target_plan.py \
         plan/supervisor-kit/eco.py \
         plan/supervisor-kit/eco_agents.py \
         plan/supervisor-kit/eco_runner.py \
         plan/supervisor-kit/eco-run-qa.sh
python3 plan/ecosystem-unification/target/check_target_plan.py
python3 plan/supervisor-kit/eco.py check
python3 plan/supervisor-kit/eco.py preflight
python3 plan/supervisor-kit/eco_runner.py --dry-run
```

## 2. Режим 1 (рекомендуемый): автономный раннер `eco_runner.py`

По умолчанию для всех 14 фаз (`P01`–`P14`) назначен **Antigravity Orchestrator**: `agy --model gemini-pro-orchestrator-neon --disable-slash-commands` (`--dangerously-skip-permissions` для пишущих ролей `executor`/`repair`) с per-session `--settings`:
- `planner`: `Gemini Neon (High)`
- `executor`: `Gemini Helium (High)`

При запуске `diagnose` и `review` используется `gemini-4-neon-high` в режиме `--mode plan` (без `--dangerously-skip-permissions` и без `--settings`). Промпт исполнителя не содержит упоминаний оркестратора или имён моделей.

Что делает раннер на каждой фазе:
1. Проверяет `baseRef`/`baseSha` через `merge-base --is-ancestor`, проверяет `dependsOn` и SHA-256 манифесты артефактов зависимостей, фиксирует хэш-отпечаток `plan/` (`--accept-plan-change` для явного перепина), генерирует Ed25519 ключ подписи `pipeline` (`$ECO_SIGNING_KEY` / `$ECO_SIGNING_PUB`) и поднимает `composeFile` с фиксированным `-p`.
2. Создаёт изолированный `git worktree` в целевом репозитории (`../.wt/{repo}-eco-{Pxx}`), безопасно клонирует `vendor/` через `cp -a --reflink=auto` (не копирует `.private-platform`!), обновляет автолоадер через `composer install --no-scripts` и монтирует detached read-only worktree соседнего репозитория.
3. Запускает агента с `--effort`, `--add-dir`, `--sandbox --dangerously-skip-permissions` (для read-only ролей), `--json-schema` (для `review`), подставляя реальные пути текущей машины (`$FLEXCMS_ROOT`, `$QA_WRAPPER`, `FLEXCRM_PROFILE=full`).
4. Проверяет `eco.py gate --run-acceptance`: `--no-renames --name-status -z`, `vendorDeletions` / `vendorSyncAllowed`, все `acceptanceCommands` (`! git grep` под `bash -euo pipefail`) **И** все Dockerized `qaSuites` (`qa`, `pg`, `vendor-verify`, `gate` с `FLEXCRM_PROFILE=full`) с таймаутом и перехватом `TimeoutExpired`.
5. Требует наличия и непустоты всех объявленных `artifacts` (например `build/platform-dist/`), сохраняет их в `$STATE/artifacts/<phase>/` с `manifest.sha256` до удаления worktree.
6. При провале `review` записывает `findings` в `pause`, чтобы `--resume` передал их в `repair`; оборачивает сбои в `pause` (не оставляет фазу в `running`).
7. Продвигает `eco/unification-v1` строго через `--ff-only`.

```bash
# Полный прогон с AGY Orchestrator и независимым read-only ревью
python3 plan/supervisor-kit/eco_runner.py --from P01 --to P14 --with-review

# Переопределение моделей оркестратора
python3 plan/supervisor-kit/eco_runner.py --from P01 --to P14 --planner "Gemini Neon (High)" --exec-model "Gemini Helium (High)"

# Альтернативный запуск через Codex / gpt-6.3-astra
python3 plan/supervisor-kit/eco_runner.py --from P01 --to P14 --engine codex --model gpt-6.3-astra --effort high

# Диапазон или возобновление после паузы (сохраняет исходный BASE_SHA и lastError)
python3 plan/supervisor-kit/eco_runner.py --from P01 --to P09
python3 plan/supervisor-kit/eco_runner.py --from P04 --to P14 --resume
```

## 3. Режим 2: сквозной AI-координатор Helium Low (до завершения `P01`–`P14`)

Скопировать целиком в новую сессию **Helium Low** в `<flexcms-root>`.

```text
/goal В текущем репозитории flexcms прочитай plan/ecosystem-unification/target/ECOSYSTEM-EXECUTION-PROMPT.md, plan/ecosystem-unification/target/DECISION-REGISTER.md и plan/supervisor-kit/roles-eco.md. Ты — постоянный супервизор-координатор Helium Low. Твоя задача — довести ВСЕ 14 фаз унификации FlexCMS + FlexCRM (P01 -> P02 -> ... -> P14) до complete=true в локальных ветках eco/unification-v1 обоих репозиториев.

Разрешаю полную автономную локальную разработку, работу с git worktree, локальные коммиты в eco/Pxx и fast-forward merge в eco/unification-v1, запуск Docker (flexcms-t01:p1, docker-compose.test.yml и compose.yaml) и запуск изолированных агентов через plan/supervisor-kit/eco_runner.py. Строго БЕЗ git push и БЕЗ внешних публикаций.

Правила координации (не отступай):
1. Подготовка перед P01: убедись, что `flexcms` на ветке `main` (и проверь `git status` в flexcms и соседнем flexcrm / `$FLEXCRM_REPO_PATH`). Перед свежим стартом (если предыдущий прогон упал до запуска P01) очисти `$HOME/.local/state/flexcms/eco`, при восстановлении реального прогресса — НЕ сбрасывай `events.jsonl`. Выполни `python3 plan/ecosystem-unification/target/check_target_plan.py && python3 plan/supervisor-kit/eco.py check && python3 plan/supervisor-kit/eco.py preflight && python3 plan/supervisor-kit/eco_runner.py --dry-run`. При восстановлении сначала проверь `eco.py status "$HOME/.local/state/flexcms/eco"` и `git worktree list` — никогда не сбрасывай `events.jsonl`.
2. Исполнение (строго 1 изолированный агент на 1 фазу последовательно):
   - Запускай: `python3 plan/supervisor-kit/eco_runner.py --from P01 --to P14 --with-review` (или по фазам `--from Pxx --to Pxx`).
   - Сам код приложения НЕ пиши — реализацию, тесты и коммиты делает назначенный агент в режиме Antigravity Orchestrator (`agy --model gemini-pro-orchestrator-neon` с per-phase `--settings`: planner `Gemini Neon (High)` + executor `Gemini Helium (High)`; в промпты исполнителя ничего про оркестратор или модели не добавляй).
   - Для `flexcms`-фаз все PHP/Composer/QA/PG команды запускаются ТОЛЬКО через `plan/supervisor-kit/eco-run-qa.sh --repo flexcms` (`flexcms-t01:p1`, PHP 8.5 + PG 17). Для `flexcrm`-фаз — через `plan/supervisor-kit/eco-run-qa.sh --repo flexcrm` (`tools/bin/gate`, PHP 8.6 + PG 19).
3. Самостоятельное разруливание сбоев:
   - Не останавливайся между фазами и НЕ спрашивай «продолжать?».
   - Сбои среды (остановился PG/Docker, устаревший lock без живого PID, таймаут) устраняй сам и продолжай через `--resume`.
   - Если фаза встала на `pause` после 2 попыток: прочитай свежий лог `diagnose` из `$HOME/.local/state/flexcms/eco/runs/`. При технической причине внеси минимальную чистую правку (если менялся `writeSet`, синхронизируй `seams.v3.json` и `operations.eco.json`, прогони `eco.py render && check_target_plan.py`) и продолжи через `--from Pxx --to P14 --resume`.
   - Жёстко сохраняй качество: не ослабляй PHPStan, Pint, Rector, Deptrac, AST-тесты `tests/Arch/*`, `tools/bin/gate`, не используй `|| true`, не редактируй read-only вендоры вручную (в `P01` только `vendor:sync`, в `P09` только `D` в `extra/vendors/commerz/`).
4. Отчётность: выдай итоговый отчёт по-русски ТОЛЬКО когда `eco.py status` покажет `complete: true` (все `P01`–`P14` `done`) — ЛИБО при действительно неразрешимом архитектурном блокере, требующем решения владельца. Начинай сейчас.
```

## 4. Схема `handoff.json` (вне Git, без дублирующихся ключей)

```json
{
  "phase": "P04",
  "repo": "flexcms",
  "BASE_SHA": "0000000000000000000000000000000000000000",
  "CANDIDATE_SHA": "1111111111111111111111111111111111111111",
  "qaExitCode": 0,
  "pgExitCode": 0,
  "vendorVerifyExitCode": 0,
  "deferred": [],
  "checks": {
    "S": "writeSet соблюдён, vendor-дерево не изменено",
    "P": "core/wire и core/outbox работают на едином PG 17+ SQL",
    "N": "конфликты 409, lease_epoch и bus_in_transaction проверены",
    "X": "0 sys_outbox_messages в core/foundation/src/",
    "B": "git revert чисто откатывает фазу",
    "I": "vendor-verify, qa и pg exit 0"
  },
  "pg17WireParityPassed": true,
  "nextPhaseNotes": "Краткая сводка до 500 символов."
}
```

Для `flexcrm`-фаз (`P10`–`P13`) обязателен `gateExitCode: 0` (в базовой проверке, без дублирования в `extraHandoffChecks`).

## 5. Команды проверки и запреты

```bash
python3 plan/supervisor-kit/eco.py status "$HOME/.local/state/flexcms/eco"
python3 plan/supervisor-kit/eco.py next "$HOME/.local/state/flexcms/eco"
```

**Запрещено:** запускать хостовый `/usr/bin/php` для `flexcms`-фаз (и для `flexcrm` без `FLEXCRM_USE_HOST_PHP=1`), ослаблять PHPStan/Pint/Rector/Deptrac/`tests/Arch/*`/`tools/bin/gate`, использовать `! grep` вместо `! git grep -n ...`, делать `git push`, править read-only вендоры (кроме фаз с `vendorSyncAllowed` / `vendorDeletions`).
