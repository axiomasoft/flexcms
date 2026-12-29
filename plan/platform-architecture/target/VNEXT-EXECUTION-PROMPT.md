# Инструкция запуска 12 фаз FlexCMS vNext через супервизор (`P01`–`P12`)

> **12 фаз = 12 отдельных изолированных агентов строго последовательно.** Каждый агент получает свой `git worktree` от ветки `vnext/architecture-v2`, компактный бриф `briefs/Pxx.md` (до 12 КиБ + точный `readMap`), выполняет фазу, прогоняет все проверки внутри закреплённого Docker-образа **`flexcms-t01:p1` (`PHP 8.5.13`)** + PG 17, делает 1 чистый коммит (`feat(vnext/Pxx): ...`), формирует `handoff.json`, проходит автоматический `vnext.py gate --run-acceptance`, после чего супервизор делает `git merge --ff-only` и запускает следующий агент.

Связанные документы: [AUDIT-REPORT.md](AUDIT-REPORT.md) · [REBUILD-ROADMAP.md](REBUILD-ROADMAP.md) · [operations.vnext.json](operations.vnext.json) · [seams.v2.json](seams.v2.json) · [../../supervisor-kit/README.md](../../supervisor-kit/README.md).

## 1. Предзапускная проверка (один раз)

```bash
cd /home/vostrikov/projects/flexcms
chmod +x plan/supervisor-kit/vnext-run-qa.sh
python3 -B plan/supervisor-kit/vnext.py preflight
python3 -B plan/supervisor-kit/vnext_runner.py --dry-run
```

Убедись, что:
- `mode` = `"OK"` (свободно ≥ 30 ГиБ после резервов);
- `dockerImages`: `flexcms-t01:p1` = `true`, `postgres:17-alpine` = `true`;
- `targetPlanCheck` = `OK: ... 12 phases DAG clean ... 0 banned tokens`.

## 2. Режим 1 (рекомендуемый) — автономный Python-раннер без расхода токенов диспетчера

Полный прогон всех 12 фаз (по умолчанию Antigravity Orchestrator: `agy --model gemini-pro-orchestrator-neon` с per-session `--settings` — planner High + executor Helium High для `P01`–`P07`/`P09`–`P12`, Helium Medium для `P08`; промпт исполнителя не содержит инструкций про оркестратор):

```bash
python3 -B plan/supervisor-kit/vnext_runner.py
```

Альтернативный запуск через `codex` / `gpt-6.3-astra`:

```bash
python3 -B plan/supervisor-kit/vnext_runner.py --engine codex --model gpt-6.3-astra --effort high
```

Запуск одной фазы или диапазона (удобно для контроля первой фазы `P01`):

```bash
python3 -B plan/supervisor-kit/vnext_runner.py --from P01 --to P01
python3 -B plan/supervisor-kit/vnext_runner.py --from P02 --to P12
```

Включить дополнительное read-only ревью после автоматического gate:

```bash
python3 -B plan/supervisor-kit/vnext_runner.py --with-review
```

Продолжить после паузы / исчерпания `maxAttempts` (сохраняет worktree, историю и журнал):

```bash
python3 -B plan/supervisor-kit/vnext_runner.py --state "$HOME/.local/state/flexcms/vnext" --from P04 --resume
```

## 3. Режим 2 — сквозной AI-координатор Helium Low (до полного завершения `P01`–`P12`)

Скопировать целиком в новую сессию **Helium Low** в `/home/vostrikov/projects/flexcms`.

```text
/goal В /home/vostrikov/projects/flexcms прочитай plan/platform-architecture/target/VNEXT-EXECUTION-PROMPT.md, plan/platform-architecture/target/AUDIT-REPORT.md и plan/supervisor-kit/roles-vnext.md. Ты — постоянный супервизор-координатор Helium Low. Твоя единственная задача — довести ВСЕ 12 фаз пересборки (P01 -> P02 -> ... -> P12) до complete=true в локальной ветке vnext/architecture-v2.

Разрешаю полную автономную локальную разработку, работу с git worktree, локальные коммиты в vnext/Pxx и fast-forward merge в vnext/architecture-v2, запуск Docker (flexcms-t01:p1 и docker-compose.test.yml с PG 17) и запуск изолированных агентов через plan/supervisor-kit/vnext_runner.py или plan/supervisor-kit/vnext.py + plan/supervisor-kit/vnext_agents.py. Строго БЕЗ git push, БЕЗ изменения соседних репозиториев (кроме чтения upstream corex в P01) и БЕЗ внешних публикаций.

Правила координации (не отступай):
1. Подготовка перед P01: проверь `git status`. Если в `plan/` есть незакоммиченные файлы аудита/плана/супервизора, закоммить ТОЛЬКО их локальным коммитом (`chore(plan): finalize vNext target plan and supervisor kit`). Затем выполни `chmod +x plan/supervisor-kit/vnext-run-qa.sh && python3 -B plan/supervisor-kit/vnext.py preflight` и подними тёплый стенд `docker compose -f docker-compose.test.yml up -d --wait`. При восстановлении сначала проверь `vnext.py status "$HOME/.local/state/flexcms/vnext" --compact`, `vnext_agents.py "$HOME/.local/state/flexcms/vnext" status` и `git worktree list` — никогда не сбрасывай журнал `events.jsonl` и не запускай второго писателя.
2. Исполнение (строго 1 изолированный агент на 1 фазу последовательно):
   - Запускай по очереди: `python3 -B plan/supervisor-kit/vnext_runner.py --from P01 --to P12` (или по одной фазе `--from Pxx --to Pxx`, чтобы контролировать каждый шаг).
   - Сам код приложения НЕ пиши — всю реализацию, тесты и коммиты фазы делает назначенный агент в режиме Antigravity Orchestrator (`agy --model gemini-pro-orchestrator-neon` с per-phase `--settings`: planner High + executor Helium High, для `P08` — Helium Medium; в промпты исполнителя ничего про оркестратор или модели не добавляй).
   - Все PHP/Composer/QA/PG команды запускаются ТОЛЬКО через `plan/supervisor-kit/vnext-run-qa.sh` (`flexcms-t01:p1`, PHP 8.5.13), никогда через хостовый `/usr/bin/php`.
3. Самостоятельное разруливание сбоев:
   - Не останавливайся между фазами и НЕ спрашивай «продолжать?».
   - Очевидные сбои среды (остановился PG 17, устаревший lock без живого PID, нехватка прав на файл, таймаут Docker, оборвавшийся CLI) устраняй сам и сразу продолжай с `--resume`.
   - При провале автоматического gate (`vnext.py gate --run-acceptance`) передавай точные ошибки агенту на `repair` (максимум 2 попытки в `vnext_runner.py`).
   - Если фаза встала на `pause` после 2 попыток: прочитай свежий отчёт `diagnose` из `$HOME/.local/state/flexcms/vnext/runs/`. Если причина техническая (не хватило пути в `writeSet` для новой директории/конфига, мелкая нестыковка пути теста, проблема среды или незавершённый коммит) — внеси минимальную чистую правку (при правке `writeSet` синхронизируй `seams.v2.json` и `operations.vnext.json`, затем прогони `vnext.py render && check_target_plan.py`), и возобнови фазу через `python3 -B plan/supervisor-kit/vnext_runner.py --state "$HOME/.local/state/flexcms/vnext" --from Pxx --resume`.
   - Жёстко сохраняй качество: НЕ редактируй `extra/vendors/*` (в `P01` разрешён только перенос 1-в-1 без изменения байтов), НЕ ослабляй PHPStan Level 8, AST-тесты `tests/Arch/*`, пороги `J01`–`J10` и НЕ добавляй `|| true` к проверкам.
4. Отчётность: не пиши промежуточные длинные отчёты в чат. Выдай итоговое сообщение по-русски ТОЛЬКО когда `vnext.py status` покажет `complete: true` (все `P01`–`P12` `done`, `vnext/architecture-v2` содержит финальный SHA, `vendor-verify` + `qa` + `pg` + `J01`–`J10` зелёные) с итоговым SHA, краткой сводкой по 12 фазам и статусом upstream-заявок `UR-01`–`UR-04` — ЛИБО если встретится действительно неразрешимый архитектурный конфликт, требующий решения владельца. Начинай сейчас.
```

## 4. Что проверяет автоматический gate (`vnext.py gate --run-acceptance`)

1. `BASE_SHA` — строгий предок `HEAD`, и `CANDIDATE_SHA != BASE_SHA` (есть новый коммит).
2. Дерево чистое (`git status --porcelain` пусто).
3. Каждый изменённый файл в `git diff --name-only BASE_SHA..CANDIDATE_SHA` входит в `writeSet` фазы из `operations.vnext.json`.
4. `extra/vendors/*` не изменён (`strict-readonly` в `P02`–`P12`; в `P01` разрешён только перенос 5 вендоров без изменения `commerz`/`themeply`).
5. `handoff.json` лежит внутри `$VNEXT_STATE`, имеет валидный JSON без дубликатов ключей, совпадающие `BASE_SHA`/`CANDIDATE_SHA`, `qaExitCode: 0`, `pgExitCode: 0`, `vendorVerifyExitCode: 0`, `deferred: []`, заполненные `S P N X B I` и все фазовые `extraHandoffChecks`.
6. Независимо перепроверяются все fail-fast `acceptanceCommands` фазы и `plan/supervisor-kit/vnext-run-qa.sh vendor-verify`.

## 5. Схема `handoff.json` (неизменяема после записи)

```json
{
  "phase": "P01",
  "BASE_SHA": "<40-char base commit>",
  "CANDIDATE_SHA": "<40-char HEAD commit>",
  "qaExitCode": 0,
  "pgExitCode": 0,
  "vendorVerifyExitCode": 0,
  "deferred": [],
  "checks": {
    "S": "writeSet соблюдён, extra/vendors без правок",
    "P": "реализован основной объём фазы",
    "N": "отрицательные тесты прошли",
    "X": "инварианты и fail-fast grep чистые",
    "B": "git revert проверен / откат безопасен",
    "I": "vendor-verify, qa, pg завершены с exit 0"
  },
  "nextPhaseNotes": "Короткие факты <= 500 символов для следующего агента"
}
```

## 6. Наблюдение за состоянием

```bash
export VNEXT_STATE="$HOME/.local/state/flexcms/vnext"
python3 -B plan/supervisor-kit/vnext.py status "$VNEXT_STATE" --compact
python3 -B plan/supervisor-kit/vnext.py next "$VNEXT_STATE"
python3 -B plan/supervisor-kit/vnext_agents.py "$VNEXT_STATE" status
```

## 7. Запреты и гигиена

- **Не запускать хостовый `/usr/bin/php`** (там PHP 8.6 без `ext-zip`/`ext-bcmath`) — только `plan/supervisor-kit/vnext-run-qa.sh`.
- **Не делать `git push`** и не менять соседние репозитории.
- **Не удалять** `$VNEXT_STATE/events.jsonl` и незавершённые worktree при сбое — используй `--resume`.
- Старые инструменты `w1.py` / `w2.py` в `plan/supervisor-kit/` предназначены для архивных волн W1/W2 и не используются в vNext.
