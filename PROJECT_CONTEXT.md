# Контекст проекта php-pipeliner

Последнее обновление: 2026-07-18.

Этот файл хранит контекст принятых решений и предназначен для быстрого продолжения разработки после длительного перерыва. Пользовательская документация находится в `README.md`; здесь важнее причины решений, инварианты и незавершённые вопросы.

## Цель проекта

Создать минимальный конвейер долгих PHP-задач:

- PHP 8.3 или новее;
- без Composer и сторонних PHP-библиотек;
- Redis как внешняя очередь и хранилище состояния;
- таски могут выполняться несколько часов;
- запуск из CLI и PHP-кода должен только ставить джобу в очередь и сразу возвращать управление;
- состояние должно быть доступно для админки и CLI.

## Терминология и форматы файлов

- Джоба — последовательность атомарных тасков.
- Файл джобы: `*.job.php`.
- Публичное имя джобы обязательно содержит `.job`, но не `.php`: `getsite.job`.
- Таск — одна атомарная операция.
- Файл таска: `*.task.php`.
- Публичное имя таска обязательно содержит `.task`, но не `.php`: `getsite.task`.
- Одинаковая основа имени допустима: `getsite.job` и `getsite.task` не конфликтуют.
- Повторяющийся таск в одной или разных джобах получает отдельные `run_id`, `task_run_id`, id шага и входные параметры.

## Критические инварианты

Эти правила нельзя случайно нарушать при рефакторинге:

1. Обычный повторный запуск той же джобы не ставится в очередь, если джоба уже `queued`, `running`, `blocked` или иначе зарезервирована.
2. Проверка занятости и создание запуска выполняются одной атомарной Lua-операцией Redis.
3. Имя джобы резервируется уже во время `dispatch()`, а не при получении сообщения worker'ом. Это защищает от двойного клика до старта worker.
4. Явный повтор разрешён только отдельным вызовом `enqueueAfterCurrent()` или `enqueueFileAfterCurrent()`.
5. `dispatch*()` никогда не выполняет таски внутри веб-запроса.
6. Резервирование не снимается автоматически по TTL. При ошибке или пропавшем heartbeat запуск остаётся `blocked`/`stale` до явного решения.
7. Повтор после ошибки выполняет весь конвейер заново, поэтому внешние эффекты тасков должны быть идемпотентными.
8. Redis Streams обеспечивает at-least-once доставку, а не абсолютную exactly-once семантику внешних эффектов.
9. При отмене `running`-запуск остаётся зарезервированным в состоянии `cancelling`, пока worker не подтвердит остановку дочернего процесса и не выставит `cancelled`.
10. Отмена процесса не является транзакционным откатом внешних эффектов таска; таски с собственными дочерними процессами должны обрабатывать запрос через `TaskContext`.
11. Постоянная история запусков не хранится. Только терминальные запуски временно индексируются для cron-очистки Redis и `var/runs/`; активные, blocked и stale данные никогда не удаляются автоматически.
12. Неудачная очистка runtime-каталога сохраняет `run_id` в отдельной Redis-очереди и повторяется следующим cron. Символические ссылки не прослеживаются за пределы каталога запуска.

## Публичный PHP API

Корневой accessor называется `pipeliner()`, а не `app()`, чтобы снизить риск конфликта с существующим сайтом:

```php
use function Pipeliner\pipeliner;

$runId = pipeliner()->dispatcher()->dispatch('getsite.job');
$runId = pipeliner()->dispatcher()->dispatchFile('/srv/site/jobs/getsite.job.php');

$runId = pipeliner()->dispatcher()->enqueueAfterCurrent('getsite.job');
$runId = pipeliner()->dispatcher()->enqueueFileAfterCurrent('/srv/site/jobs/getsite.job.php');

$jobStatus = pipeliner()->monitor()->job('getsite.job');
$runStatus = pipeliner()->monitor()->run($runId);
```

Обычный конфликт запуска выбрасывает `JobAlreadyActiveException`, содержащий имя джобы, активный `run_id` и его статус.

## Внешние каталоги jobs

Каталог джоб не обязан находиться внутри Pipeliner. Поддерживаются два варианта:

- каталог по умолчанию через `PIPELINER_JOBS_DIRECTORY` и `dispatch('name.job')`;
- любой явно указанный файл через `dispatchFile('/absolute/path/name.job.php')`.

Ожидаемая структура:

```text
/srv/site/long-processes/
    rebuild-index.job.php
    tasks/
        download.task.php
        rebuild-index.task.php
```

Job-файл самостоятельно подключает Pipeliner по известному абсолютному пути:

```php
require_once '/opt/php-pipeliner/bootstrap.php';
```

Путь к соседней директории `tasks/` записывается в JSON-снимок определения в Redis. Worker должен видеть этот абсолютный путь. При нескольких серверах каталог должен быть смонтирован по одинаковому пути на каждом worker.

## CLI

Job-файлы имеют shebang `#!/usr/bin/env php`. На Linux ожидается исполняемый бит:

```bash
chmod +x jobs/*.job.php bin/pipeliner.php
./jobs/getsite.job.php
```

`bin/pipeliner.php` имеет такой же shebang и запускается напрямую как служебная CLI-команда. Исполняемый режим для него и примера джобы хранится в Git; `chmod +x` требуется после копирования только тогда, когда транспорт потерял Unix-права.

На Windows используется:

```powershell
php jobs/getsite.job.php
```

Успешный запуск печатает только `run_id` и возвращает код `0`. Повтор активной джобы возвращает код `2`. Техническая ошибка, включая недоступный Redis, возвращает код `1`.

Служебные команды:

```bash
./bin/pipeliner.php ping
./bin/pipeliner.php worker
./bin/pipeliner.php status getsite.job
./bin/pipeliner.php run-status <run-id>
./bin/pipeliner.php cancel getsite.job [reason]
./bin/pipeliner.php cancel-run <run-id> [reason]
./bin/pipeliner.php cleanup [--dry-run] [--legacy] [--delay-hours=N] [--batch=N] [--max-runs=N]
./bin/pipeliner.php blocked:retry <run-id>
./bin/pipeliner.php blocked:skip <run-id>
```

## Redis

Стороннее расширение `ext-redis` не используется. В проекте реализован минимальный RESP-клиент на `stream_socket_client()`.

Подключение возможно через:

- TCP: `PIPELINER_REDIS_HOST` и `PIPELINER_REDIS_PORT`;
- TLS поверх TCP: `PIPELINER_REDIS_TLS=1`;
- Unix socket: `PIPELINER_REDIS_SOCKET=/run/redis/redis.sock`.

Непустой `PIPELINER_REDIS_SOCKET` имеет приоритет над host, port и TLS. AUTH, выбор database, тайм-ауты и префикс ключей работают для обоих транспортов.

Основные Redis-сущности используют общий hash tag `{prefix}`:

- Stream готовых запусков;
- ключ активного `run_id` для каждой джобы;
- список явно ожидающих повторов;
- Hash состояния запуска;
- Hash результатов шагов;
- Stream событий запуска;
- временный sorted set терминальных запусков, ожидающих cron-очистки.
- временный sorted set runtime-каталогов, удаление которых ещё не подтверждено.

Lua-скрипты встроены в `Scripts::source()` внутри `src/Pipeliner.php`. Отдельного каталога `lua/` больше нет.

## Worker и выполнение тасков

Worker читает Redis Stream через consumer group. Один worker обрабатывает одну джобу за раз; разные workers могут параллельно выполнять разные джобы.

Каждый таск запускается отдельным PHP-процессом через `proc_open()`:

- stdout пишется в `var/runs/<run-id>/task-N.out.log`;
- stderr пишется в `var/runs/<run-id>/task-N.err.log`;
- на Unix worker читает оба неблокирующих pipe и независимо ротирует файлы по `PIPELINER_TASK_LOG_MAX_BYTES`, сохраняя `PIPELINER_TASK_LOG_MAX_ARCHIVES` архивов `.1`–`.N`;
- Windows использует прямые файлы без live-ротации из-за ограничений неблокирующих `proc_open` pipe;
- родительский worker обновляет heartbeat;
- worker опрашивает запрос отмены, даёт таску настроенный grace-период и затем завершает его процесс;
- ошибка дочернего процесса переводит запуск в `blocked`;
- успешное завершение активирует следующий явно отложенный запуск либо освобождает джобу.

Таск получает `TaskContext`, входной массив и рабочую директорию. Через `cancellationRequested()` или `throwIfCancellationRequested()` он может корректно остановить собственные операции. Небольшой результат должен быть JSON-совместимым. Большие данные сохраняются в файлах, БД или внешнем хранилище, а таск возвращает путь/идентификатор. Подробная документация свойств, методов, прогресса, отмены и файлового жизненного цикла `TaskContext` находится в разделе «Разработка тасков и TaskContext» файла `README.md`.

Результат предыдущего шага передаётся через `result('step_id.path')` и разрешается перед выполнением следующего таска.

## Мониторинг

`Monitor::job()` возвращает `JobStatus`:

- `jobName`;
- `state`;
- `activeRunId`;
- `waitingRuns`;
- `activeRun`.

Эффективные состояния джобы: `free`, `queued`, `running`, `cancelling`, `blocked`, `stale`. Завершённый отменённый запуск имеет статус `cancelled` и больше не является активным.

`Monitor::run()` возвращает `RunStatus` с исходным `data`, вычисленным `effectiveStatus` и `toArray()`.

Прогресс изменяется только при вызове таском:

```php
$context->progress(50, 'Обработана половина');
```

`stale` вычисляется по `heartbeat_at` и `updated_at`, но не перезаписывает сохранённый Redis-статус и не снимает резервирование.

Постоянного `job:*:history` нет. Терминальные запуски (`completed`, `cancelled`, `failed`) попадают во временный `runs:cleanup` и удаляются командой `cleanup` после `PIPELINER_CLEANUP_DELAY_HOURS`. Та же команда удаляет `var/runs/<run-id>` с повтором через `runs:runtime-cleanup` при ошибке. Одноразовый `--legacy` удаляет ключи истории старого формата.

Поле `definition` содержит полный снимок параметров джобы. Нельзя без фильтрации отдавать весь `RunStatus::toArray()` недоверенному пользователю.

## Права файловой системы

Запись в `var/runs/` нужна пользователю worker и дочерних тасков. Веб-пользователю, который только делает `dispatch*()`, запись в `var/` не требуется.

Не использовать `chmod 777`. Предпочтительны отдельный сервисный пользователь или общая системная группа с правами `770`.

## Установка

Корневой Bash-скрипт `install.sh` автоматизирует установку на Ubuntu/Debian с systemd. Он требует `root`, проверяет PHP >= 8.3, `proc_open()`, Redis и cron, копирует проект в `/opt/php-pipeliner`, создаёт пользователя/группу, закрытый `worker.env`, runtime-права, systemd unit и cron cleanup. Доступ к Redis проверяется командой `pipeliner.php ping` от имени сервисного пользователя с загруженным environment-файлом.

Повторный запуск сохраняет существующий `worker.env`. При активном `php-pipeliner.service` установка останавливается до любых изменений, чтобы не прерывать долгую джобу. Пути и сервисная учётная запись переопределяются через `PIPELINER_INSTALL_DIR`, `PIPELINER_SERVICE_USER`, `PIPELINER_SERVICE_GROUP` и `PIPELINER_ENV_DIR`.

Таскам отдельно нужны права на файлы, БД и внешние сервисы, с которыми они работают. Для Redis Unix socket пользователь PHP должен иметь доступ к файлу сокета и его родительским директориям.

## Джоба обновления кэша

`jobs/update_cache_all.job.php` начинается с обзорного комментария: сначала перечислены все зависимые таски, затем назначение, порядок, зависимости и поведение при ошибке. Сейчас джоба содержит `touch_sitemap.task`, затем `get_sitemap.task`, затем `count_words.task`.

`touch_sitemap.task` выполняет GET по настроенному в job-файле HTTP(S) URL, следует redirect-ответам и принимает только итоговый HTTP 200. Обе HTTP-таски принимают `accept_encoding`: пустое значение, `identity` или `gzip`. Затем `get_sitemap.task` получает `touch-sitemap.url`, запрашивает gzip, через ext-zlib потоково распаковывает тело с лимитом распакованного размера во временный файл запуска и возвращает `path`, `filename`, размер и SHA-256. `count_words.task` получает `sitemap-file.path`, считает последовательности Unicode-букв, цифр и `_`, атомарно записывает результат в отдельный JSON-файл и возвращает его `path` через результат `word-count-file`. Сетевой сбой, не-200, неизвестный Content-Encoding, превышение лимита или ошибка файла приводит к исключению: `task-process.php` пишет причину в stderr-лог, а worker переводит джобу в `blocked`. Частичный файл удаляется.

## Текущее дерево проекта

```text
install.sh
bootstrap.php
bin/
    pipeliner.php
    task-process.php
config/
    pipeliner.php
jobs/
    getsite.job.php
    update_cache_all.job.php
    tasks/
        getsite.task.php
        analyze-file.task.php
        touch_sitemap.task.php
        get_sitemap.task.php
        count_words.task.php
src/
    Autoload.php
    Pipeliner.php
    Definition/
        OutputReference.php
        TaskDefinition.php
tests/
    run.php
    integration.php
    fixtures/
var/
    runs/
README.md
PROJECT_CONTEXT.md
```

Пустые каталоги модулей и пустой каталог `lua/` были удалены. Большая часть внутренней реализации пока находится в одном `src/Pipeliner.php`.

## Проверки

Быстрые проверки без Redis:

```bash
php -d zend.assertions=1 -d assert.exception=1 tests/run.php
```

Нужно также запускать `php -l` для всех PHP-файлов.

`tests/integration.php` проверяет с настоящим Redis:

- атомарный запрет дубля;
- явную очередь повторов;
- последовательную работу worker;
- внешний каталог jobs с собственным `tasks/`;
- `blocked`, явный retry и skip;
- отмену queued/running-запуска, остановку дочернего процесса и повторный запуск после `cancelled`.
- отсутствие постоянной истории и cron-очистку Redis/runtime только терминальных запусков.
- цепочку `touch_sitemap.task` → `get_sitemap.task` → `count_words.task`: redirect с итоговым HTTP 200, скачивание временного файла, подсчёт слов с записью нового JSON-файла, HTTP 503 и удаление частичного файла при оборванном ответе.

Во время разработки интеграционный тест запускался с временным Docker-контейнером `redis:7-alpine`. Контейнеры и runtime-файлы после тестов удалялись.

## Текущая среда разработки

- Рабочая система: Windows.
- PHP CLI при последней проверке: 8.4.19.
- Docker доступен.
- Исполняемый режим `100755` для `install.sh`, `bin/pipeliner.php` и примера джобы зафиксирован в Git.
- Настройка Unix socket добавлена, но полноценный end-to-end тест socket-транспорта на Windows невозможен.

## Известные ограничения и технический долг

- Большая часть классов находится в одном `src/Pipeliner.php`; при росте проекта стоит разнести классы по отдельным файлам без изменения публичного API.
- Нет API чтения Stream событий запуска.
- Очистка Redis требует настроенного cron; без него временный индекс и терминальные данные будут расти.
- Нет end-to-end теста Unix socket в Linux CI.
- При потере соединения сразу после отправки Redis-команды вызывающая сторона может не знать, успел ли Redis применить команду. Автоматического повтора потенциально записывающих команд намеренно нет.

## Как продолжить работу после перерыва

1. Прочитать этот файл и `README.md`.
2. Проверить `php -v`; требуется PHP 8.3 или новее.
3. Выполнить lint всех PHP-файлов и `tests/run.php`.
4. Запустить временный Redis и `tests/integration.php`.
5. Перед изменением диспетчеризации повторно проверить критические инварианты уникальности джобы.
6. После интеграционных тестов удалить созданные `var/runs/<run-id>`.
7. Обновить этот файл, если меняются публичный API, состояния, Redis-схема или ключевые архитектурные решения.
