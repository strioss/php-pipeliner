# php-pipeliner

Минимальный конвейер долгих PHP-задач на PHP 8.3 или новее и Redis Streams, без Composer и сторонних PHP-библиотек.

## Структура задач

- `jobs/*.job.php` — исполняемые описания джоб;
- `jobs/tasks/*.task.php` — атомарные таски;
- `bin/pipeliner.php` — worker, мониторинг и восстановление;
- `var/runs/<run-id>` — рабочие файлы и stdout/stderr тасков.

Все параметры задаются в файле джобы. На Linux джоба запускается напрямую:

```bash
chmod +x jobs/getsite.job.php
./jobs/getsite.job.php
```

Служебный CLI `bin/pipeliner.php` устроен так же: первая строка `#!/usr/bin/env php` выбирает PHP из `PATH`, поэтому после установки исполняемого флага интерпретатор перед командой указывать не нужно:

```bash
chmod +x bin/pipeliner.php
./bin/pipeliner.php help
```

Команда `php -v` для этого пользователя должна показывать PHP 8.3 или новее. При установке из Git исполняемый флаг уже хранится в репозитории; повторный `chmod` нужен только если способ копирования файлов потерял Unix-права.

На Windows:

```powershell
php jobs/getsite.job.php
```

Команда только резервирует джобу и записывает запуск в Redis, после чего сразу печатает `run_id`. Если джоба уже поставлена или выполняется, команда завершается с кодом `2` и не создаёт дубликат.

## Запуск из PHP

```php
require_once __DIR__ . '/bootstrap.php';

use Pipeliner\Exception\JobAlreadyActiveException;
use function Pipeliner\pipeliner;

try {
    $runId = pipeliner()->dispatcher()->dispatch('getsite.job');
} catch (JobAlreadyActiveException $error) {
    // Показать пользователю существующий $error->activeRunId
    // или осознанно вызвать enqueueAfterCurrent().
}
```

Явно разрешённый повтор:

```php
$runId = pipeliner()->dispatcher()->enqueueAfterCurrent('getsite.job');
```

## Джобы вне проекта Pipeliner

Каталог `jobs` может находиться в любом месте. Рядом с файлами джоб должна находиться директория `tasks`:

```text
/srv/my-site/long-processes/
    rebuild-index.job.php
    tasks/
        download.task.php
        rebuild-index.task.php
```

Внешний файл джобы подключает Pipeliner по заранее известному абсолютному пути:

```php
#!/usr/bin/env php
<?php

declare(strict_types=1);

use function Pipeliner\job;
use function Pipeliner\task;

require_once '/opt/php-pipeliner/bootstrap.php';

return job(__FILE__, [
    task('rebuild-index.task', [
        'batch_size' => 500,
    ]),
]);
```

Запуск из контроллера или обработчика кнопки в админке:

```php
require_once '/opt/php-pipeliner/bootstrap.php';

use function Pipeliner\pipeliner;

$runId = pipeliner()->dispatcher()->dispatchFile(
    '/srv/my-site/long-processes/rebuild-index.job.php',
);
```

`dispatchFile()` только загружает описание, атомарно ставит джобу в Redis и сразу возвращает `run_id`. Для осознанного повтора внешней джобы используется `enqueueFileAfterCurrent()`.

## Worker

Worker — отдельный долгоживущий PHP-процесс. Он читает Redis Stream, выполняет одну джобу за раз, запускает каждый таск в отдельном дочернем PHP-процессе и отслеживает запросы отмены:

```bash
./bin/pipeliner.php worker
```

Для параллельного выполнения разных джоб можно запустить несколько workers. Атомарное резервирование имени джобы всё равно не позволит двум workers одновременно выполнять два экземпляра одной и той же джобы.

### Права на рабочую директорию

В корне Pipeliner используется каталог `var/`, а не `vars/`. Запись требуется прежде всего в `var/runs/` пользователю операционной системы, от имени которого работает worker и запускаются дочерние процессы тасков.

Для каждого запуска worker создаёт отдельную директорию:

```text
var/runs/<run-id>/
    task-0.out.log
    task-0.err.log
    task-1.out.log
    task-1.err.log
```

В эту же директорию указывает `$context->workDirectory()`, поэтому таски могут сохранять в ней временные и результирующие файлы.

Пользователю веб-приложения, который только вызывает `dispatch()` или `dispatchFile()` и ставит джобу в Redis, запись в `var/` не требуется. Если веб-приложение и worker работают от разных пользователей, права записи достаточно предоставить только пользователю worker.

Пример для отдельного пользователя `pipeliner` на Linux:

```bash
sudo mkdir -p /opt/php-pipeliner/var/runs
sudo chown -R pipeliner:pipeliner /opt/php-pipeliner/var
sudo chmod -R 770 /opt/php-pipeliner/var
```

Если несколько системных пользователей должны работать с этой директорией, безопаснее создать для них общую группу и назначить её каталогу, чем открывать запись всем пользователям.

Не рекомендуется использовать:

```bash
chmod -R 777 /opt/php-pipeliner/var
```

Помимо `var/runs/`, worker должен иметь:

- право чтения job- и task-файлов;
- право запуска PHP;
- доступ к Redis по TCP или к файлу Unix socket;
- права на файлы, директории, БД и внешние сервисы, с которыми работают конкретные таски.

## Мониторинг

Мониторинг читает состояние из Redis и не ожидает окончания джобы. Его можно безопасно вызывать из контроллера, AJAX-обработчика или фонового скрипта.

### Состояние джобы

```php
use function Pipeliner\pipeliner;

$status = pipeliner()->monitor()->job('getsite.job');

$status->jobName;      // getsite.job
$status->state;        // free, queued, running, cancelling, blocked или stale
$status->activeRunId;  // string|null
$status->waitingRuns;  // количество явно отложенных запусков
$status->activeRun;    // RunStatus|null
```

Метод возвращает объект `Pipeliner\Monitor\JobStatus`.

| Свойство | Тип | Содержание |
|---|---|---|
| `jobName` | `string` | Имя с обязательным суффиксом `.job` |
| `state` | `string` | Текущее эффективное состояние джобы |
| `activeRunId` | `?string` | Идентификатор активного или зарезервированного запуска |
| `waitingRuns` | `int` | Число запусков, добавленных через `enqueueAfterCurrent()` или `enqueueFileAfterCurrent()` |
| `activeRun` | `?RunStatus` | Подробное состояние активного запуска |

Значения `state`:

| Состояние | Значение |
|---|---|
| `free` | Джоба не зарезервирована, её можно запускать через обычный `dispatch()` |
| `queued` | Запуск записан в Redis и ожидает свободного worker |
| `running` | Worker выполняет один из тасков |
| `cancelling` | Отмена запрошена; worker завершает текущий процесс таска |
| `blocked` | Таск завершился ошибкой; резервирование намеренно сохранено |
| `stale` | Для `queued`, `running` или `cancelling` слишком давно не обновлялись `heartbeat_at` и `updated_at` |

Проверка «свободна или занята»:

```php
$status = pipeliner()->monitor()->job('getsite.job');
$isBusy = $status->state !== 'free';
```

Получить готовый массив можно через `toArray()`:

```php
$data = pipeliner()->monitor()->job('getsite.job')->toArray();
```

Пример сокращённого результата:

```json
{
    "job": "getsite.job",
    "state": "running",
    "active_run_id": "bf6803bde92e74b2b42467fc54f7d307",
    "waiting_runs": 0,
    "active_run": {
        "effective_status": "running",
        "current_task": "getsite.task",
        "current_task_id": "page",
        "current_task_index": "0",
        "task_count": "2",
        "task_progress": "45",
        "progress_message": "Downloading"
    }
}
```

### Состояние конкретного запуска

`run_id` возвращается сразу после успешного `dispatch()`:

```php
$run = pipeliner()->monitor()->run($runId);

$run->effectiveStatus; // вычисленное состояние, включая stale
$run->data;            // исходные поля Redis Hash
$run->toArray();       // data + effective_status
```

Метод возвращает `Pipeliner\Monitor\RunStatus`. Основные поля в `$run->data`:

| Поле | Содержание |
|---|---|
| `id` | Уникальный `run_id` из 32 шестнадцатеричных символов |
| `job` | Имя джобы с суффиксом `.job` |
| `status` | Сохранённое состояние запуска |
| `current_task` | Имя выполняемого таска с суффиксом `.task` |
| `current_task_id` | Идентификатор шага из файла джобы |
| `current_task_index` | Индекс шага с нуля; до первого таска равен `-1` |
| `task_count` | Общее количество тасков в джобе |
| `task_progress` | Прогресс текущего таска от `0` до `100` |
| `progress_message` | Текст последнего сообщения о прогрессе |
| `worker_id` | Идентификатор worker, который забрал запуск |
| `heartbeat_at` | Время последнего heartbeat worker |
| `created_at` | Время создания запуска |
| `started_at` | Время фактического начала выполнения |
| `updated_at` | Время последнего обновления состояния |
| `finished_at` | Время завершения или пустая строка |
| `error` | Класс и текст последней ошибки |
| `resolution` | Результат разрешения: например `completed`, `cancelled`, `retry` или `skipped` |
| `cancel_requested_at` | Время запроса отмены или пустая строка |
| `cancel_reason` | Необязательная причина отмены длиной до 1000 байт |
| `queue_message_id` | Внутренний идентификатор сообщения Redis Stream |
| `definition` | JSON-снимок джобы на момент постановки в очередь |

Временные поля хранят Unix-время в миллисекундах. Пока событие не произошло, поле содержит пустую строку или `0`.

Сохранённый `status` может иметь значения:

| Статус | Значение |
|---|---|
| `waiting` | Повторный запуск явно поставлен после текущего экземпляра |
| `queued` | Запуск готов и ожидает worker |
| `running` | Выполняется |
| `cancelling` | Запрос принят, но worker ещё завершает текущий процесс таска |
| `blocked` | Остановлен после ошибки и сохраняет резервирование джобы |
| `completed` | Все таски успешно завершены |
| `cancelled` | Запуск остановлен по явному запросу; это конечное состояние |
| `failed` | Заблокированный или stale-запуск был явно пропущен |

`effectiveStatus` обычно совпадает с `status`, но может вернуть `stale`. Это вычисляемое состояние: Redis-поле `status` при такой проверке не перезаписывается.

Прогресс меняется только тогда, когда таск явно сообщает его через контекст:

```php
$context->progress(50, 'Обработана половина записей');
```

Сам worker независимо обновляет heartbeat с интервалом `PIPELINER_HEARTBEAT_SECONDS`. Запуск в состояниях `queued`, `running` или `cancelling` считается `stale`, если последнее обновление старше `PIPELINER_STALE_AFTER_SECONDS`. Система только показывает `stale`, но не снимает резервирование автоматически.

### Мониторинг из админки

Пример короткого JSON-обработчика для периодического опроса:

```php
<?php

declare(strict_types=1);

require_once '/opt/php-pipeliner/bootstrap.php';

use function Pipeliner\pipeliner;

$job = pipeliner()->monitor()->job('rebuild-index.job');
$run = $job->activeRun?->toArray();

header('Content-Type: application/json; charset=utf-8');

echo json_encode([
    'state' => $job->state,
    'busy' => $job->state !== 'free',
    'run_id' => $job->activeRunId,
    'waiting_runs' => $job->waitingRuns,
    'current_task' => $run['current_task'] ?? null,
    'progress' => isset($run['task_progress']) ? (int) $run['task_progress'] : null,
    'message' => $run['progress_message'] ?? null,
    'error' => $run['error'] ?? null,
], JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE);
```

Обычно достаточно опрашивать такой обработчик раз в 2–5 секунд. Не рекомендуется без фильтрации отправлять в браузер весь `toArray()`: поле `definition` содержит параметры джобы и может включать внутренние пути или чувствительные значения.

### CLI-мониторинг

```bash
./bin/pipeliner.php ping
./bin/pipeliner.php status getsite.job
./bin/pipeliner.php run-status <run-id>
```

`ping` проверяет соединение с Redis и печатает `PONG`. Две команды мониторинга печатают JSON: `status` показывает джобу и её активный запуск, а `run-status` позволяет проверить конкретный запуск, в том числе уже завершённый.

Если имя джобы, формат `run_id` или сам запуск некорректны, PHP API выбрасывает `Pipeliner\Exception\PipelinerException`. Ошибки соединения с Redis также выбрасываются как исключения и должны обрабатываться HTTP-слоем сайта.

### Остановка и отмена джобы

Отмена из PHP-скрипта, например обработчика кнопки в админке:

```php
use function Pipeliner\pipeliner;

$result = pipeliner()->cancellation()->cancelJob(
    'getsite.job',
    'Остановлено администратором',
);

$result->runId; // отменяемый run_id
$result->status; // cancelling или cancelled
```

Если известен точный идентификатор запуска, можно исключить отмену более нового экземпляра той же джобы:

```php
$result = pipeliner()->cancellation()->cancelRun($runId, 'Запрос пользователя');
```

CLI-команды выполняют те же операции и печатают JSON:

```bash
./bin/pipeliner.php cancel getsite.job "Остановлено администратором"
./bin/pipeliner.php cancel-run <run-id> "Запрос пользователя"
```

Поведение зависит от текущего состояния:

- `queued` отменяется сразу, получает конечный статус `cancelled`, после чего активируется явно отложенный повтор или джоба становится `free`;
- `running` атомарно переходит в `cancelling`; вызов сразу возвращает управление, а worker завершает дочерний процесс таска и затем выставляет `cancelled`;
- повторный запрос для уже `cancelling` безопасен и не создаёт дополнительных запусков;
- `blocked`, `waiting`, завершённый или уже не активный запуск этой командой не отменяется. Для `blocked`/`stale` остаются явные `blocked:retry` и `blocked:skip`.

Пока состояние равно `cancelling`, имя джобы остаётся зарезервированным. Обычный `dispatch()` по-прежнему вернёт `JobAlreadyActiveException`; новый экземпляр не начнётся одновременно с останавливаемым процессом. Веб-обработчик после запроса отмены может опрашивать `monitor()->run($runId)`, пока `effectiveStatus` не станет `cancelled`.

Таск может заметить запрос и самостоятельно корректно закрыть файлы, транзакции или запущенные им процессы:

```php
$context->cancellationRequested();
$context->throwIfCancellationRequested();
```

Worker опрашивает запрос с интервалом `PIPELINER_CANCEL_POLL_MS`. После обнаружения он ждёт `PIPELINER_CANCEL_GRACE_SECONDS`, позволяя таску выйти самостоятельно, затем отправляет дочернему PHP-процессу сигнал завершения, а при необходимости — принудительный сигнал. Отмена останавливает процесс Pipeliner, но не откатывает уже выполненные изменения в файлах, БД или внешних сервисах. Если таск самостоятельно запускает другие процессы, он должен завершать их при проверке `cancellationRequested()`; иначе они могут пережить родительский PHP-процесс.

Если worker аварийно завершился после принятия запроса, состояние `cancelling` со временем станет эффективным `stale`. Резервирование намеренно сохраняется до ручного `blocked:retry` или `blocked:skip`.

### Очистка Redis без хранения истории

Pipeliner не хранит постоянную историю запусков. После перехода в `completed`, `cancelled` или `failed` запуск добавляется во временный индекс очистки. По умолчанию его состояние, результаты, события и файлы `var/runs/<run-id>/` доступны ещё 24 часа, чтобы админка успела увидеть конечный статус и логи тасков.

Очистка запускается отдельной короткой командой и не требует работающего worker:

```bash
./bin/pipeliner.php cleanup
```

Предварительная проверка без удаления:

```bash
./bin/pipeliner.php cleanup --dry-run
```

Команда удаляет только терминальные запуски старше `PIPELINER_CLEANUP_DELAY_HOURS`. Непосредственно перед `UNLINK` она атомарно перепроверяет статус, активное резервирование и очередь повторов. Затем удаляется строго соответствующий каталог `var/runs/<run-id>`. Состояния `waiting`, `queued`, `running`, `cancelling`, `blocked` и `stale` не удаляются.

Перед удалением Redis записывает `run_id` во временную очередь `runs:runtime-cleanup`. Запись удаляется только после успешной файловой очистки. Если каталог недоступен из-за прав или ошибки файловой системы, следующий cron повторит попытку. Рекурсивное удаление не следует по символическим ссылкам: удаляется сама ссылка, но не внешний файл или каталог, на который она указывает.

После удаления вызов `monitor()->run($runId)` или `run-status <run-id>` вернёт ошибку `Run not found`. Это ожидаемо: Redis используется для выполнения и оперативного мониторинга, а не как архив.

Параметры одного запуска можно переопределить:

```bash
./bin/pipeliner.php cleanup \
    --delay-hours=24 \
    --batch=200 \
    --max-runs=2000
```

`--batch` задаёт размер обрабатываемой PHP-порции, а `--max-runs` ограничивает общее число удалений за один запуск cron. Redis-lock не допускает двух одновременных очисток. Если lock уже занят, команда возвращает JSON со статусом `skipped_locked` и кодом завершения `0`.

После обновления проекта один раз следует обработать данные старого формата:

```bash
./bin/pipeliner.php cleanup --legacy --dry-run
./bin/pipeliner.php cleanup --legacy
```

Режим `--legacy` через `SCAN` находит старые терминальные запуски, удаляет прежние ключи `job:*:history` и очищает обработанные сообщения старого Redis Stream. Обычному ежедневному cron флаг `--legacy` не требуется.

Команда печатает JSON-отчёт с числом найденных, удалённых и пропущенных запусков, а также полями `runtime_directories_deleted`, `runtime_directories_missing`, `runtime_directories_failed`, `runtime_pending` и `runtime_last_error`. При ошибке Redis, некорректной опции или неудачной файловой очистке она завершается с кодом `1`.

### Заблокированные и stale-запуски

При ошибке или потере heartbeat джоба остаётся зарезервированной. Решение принимается вручную:

```bash
./bin/pipeliner.php blocked:retry <run-id>
./bin/pipeliner.php blocked:skip <run-id>
```

`blocked:retry` повторяет весь конвейер, поэтому таски с внешними эффектами должны быть идемпотентными. `blocked:skip` помечает запуск как `failed`, освобождает джобу и активирует следующий явно отложенный запуск, если он есть.

## Конфигурация

Основные переменные окружения:

```text
PIPELINER_REDIS_SOCKET=
PIPELINER_REDIS_HOST=127.0.0.1
PIPELINER_REDIS_PORT=6379
PIPELINER_REDIS_USERNAME=
PIPELINER_REDIS_PASSWORD=
PIPELINER_REDIS_DATABASE=0
PIPELINER_REDIS_TLS=0
PIPELINER_REDIS_PREFIX=pipeliner
PIPELINER_JOBS_DIRECTORY=/srv/my-site/long-processes
PIPELINER_STALE_AFTER_SECONDS=60
PIPELINER_CANCEL_POLL_MS=500
PIPELINER_CANCEL_GRACE_SECONDS=3
PIPELINER_CLEANUP_DELAY_HOURS=24
PIPELINER_CLEANUP_BATCH_SIZE=200
PIPELINER_CLEANUP_MAX_RUNS=2000
PIPELINER_CLEANUP_LOCK_SECONDS=3600
```

### Подключение Redis через Unix socket

На Linux и других Unix-подобных системах Redis можно подключить через локальный Unix socket вместо TCP:

```text
PIPELINER_REDIS_SOCKET=/run/redis/redis.sock
```

Можно также указать полный URI:

```text
PIPELINER_REDIS_SOCKET=unix:///run/redis/redis.sock
```

Если `PIPELINER_REDIS_SOCKET` задан и не пуст, он имеет приоритет над `PIPELINER_REDIS_HOST`, `PIPELINER_REDIS_PORT` и `PIPELINER_REDIS_TLS`. Настройки `PIPELINER_REDIS_USERNAME`, `PIPELINER_REDIS_PASSWORD`, `PIPELINER_REDIS_DATABASE`, тайм-ауты и префикс ключей продолжают применяться.

Пользователь операционной системы, от имени которого запущены PHP worker и веб-приложение, должен иметь права чтения и записи на файл сокета и права доступа ко всем его родительским директориям. Путь к сокету должен быть одинаково доступен веб-процессу, CLI и workers.

Пример фрагмента конфигурации Redis Server:

```text
unixsocket /run/redis/redis.sock
unixsocketperm 770
```

После изменения конфигурации Redis необходимо перезапустить его и добавить пользователя PHP в группу, которой принадлежит сокет. Конкретные имя пользователя, группа и путь зависят от операционной системы и способа установки Redis.

`PIPELINER_JOBS_DIRECTORY` задаёт необязательный каталог по умолчанию для короткого вызова `dispatch('name.job')`. При использовании `dispatchFile()` он не требуется.

Для надёжного хранения резервирований Redis должен иметь постоянное хранилище, предпочтительно AOF. Система не снимает блокировку автоматически по TTL: это защищает от одновременного запуска тяжёлой джобы после временной потери связи.

## Установка на Ubuntu Server 24.04 LTS

Автоматический установщик размещает проект в `/opt/php-pipeliner`, создаёт отдельного системного пользователя `pipeliner`, environment-файл, worker-сервис `systemd` и ежедневную cron-очистку:

```bash
chmod +x install.sh
sudo ./install.sh
```

Установщик обязательно проверяет запуск от `root`, PHP 8.3 или новее, наличие `proc_open()`, команд `redis-server`/`redis-cli`, сервисов Redis и cron. Затем он запускает Redis и проверяет подключение к нему через Pipeliner от имени сервисного пользователя. При отсутствии PHP, Redis или cron установка останавливается с указанием требуемого пакета — системные пакеты автоматически не загружаются.

По умолчанию создаются:

- `/opt/php-pipeliner` — код и `var/runs/`;
- `/etc/php-pipeliner/worker.env` — конфигурация Redis, worker и cleanup;
- `/etc/systemd/system/php-pipeliner.service` — worker с автоматическим восстановлением после падения;
- `/etc/cron.d/php-pipeliner-cleanup` — ежедневная очистка Redis и временных файлов.

Существующий `worker.env` сохраняется. Если `php-pipeliner.service` уже работает, установщик отказывается продолжать, чтобы обновление не оборвало выполняющуюся многочасовую джобу. После проверки состояния джоб сервис можно остановить и запустить установщик повторно.

Путь и системную учётную запись при необходимости можно изменить:

```bash
sudo \
    PIPELINER_INSTALL_DIR=/opt/php-pipeliner \
    PIPELINER_SERVICE_USER=pipeliner \
    PIPELINER_SERVICE_GROUP=pipeliner \
    PIPELINER_ENV_DIR=/etc/php-pipeliner \
    ./install.sh
```

Ниже приведена ручная процедура той же установки. Она также нужна как справочник для настройки Redis ACL, пароля, Unix socket и внешней директории jobs.

### 1. Установка PHP 8.3

Pipeliner требует PHP 8.3 или новее. В официальных репозиториях Ubuntu 24.04 доступен пакет `php8.3-cli`, поэтому подключать сторонний PPA не требуется:

```bash
sudo apt update
sudo apt install -y php8.3-cli
```

Проверка:

```bash
/usr/bin/php8.3 -v
/usr/bin/php8.3 -r 'var_export(function_exists("proc_open")); echo PHP_EOL;'
```

Ожидается PHP `8.3.x` или новее и `true` для `proc_open()`.

Если на сервере установлено несколько версий PHP, в командах и unit-файлах следует явно указывать бинарный файл PHP 8.3 или более новой совместимой версии.

### 2. Установка Redis

Установить Redis из репозитория Ubuntu:

```bash
sudo apt update
sudo apt install -y redis-server redis-tools
sudo systemctl enable --now redis-server.service
```

Проверить сервис и соединение:

```bash
sudo systemctl status redis-server.service
redis-cli ping
```

Ожидаемый ответ:

```text
PONG
```

Для production необходимо настроить Redis persistence. Pipeliner хранит в Redis не только очередь, но и резервирование имён джоб, состояния и результаты шагов. При использовании локального Redis рекомендуется включить AOF в `/etc/redis/redis.conf`:

```text
appendonly yes
appendfsync everysec
```

После изменения:

```bash
sudo systemctl restart redis-server.service
redis-cli ping
```

Не открывайте TCP-порт Redis в публичную сеть. Для локальной установки используйте loopback-интерфейс или Unix socket, а для удалённого Redis — закрытую сеть, ACL и TLS.

### 3. Размещение Pipeliner

Создать отдельного пользователя без интерактивного входа:

```bash
sudo useradd --system \
    --home-dir /opt/php-pipeliner \
    --shell /usr/sbin/nologin \
    pipeliner
```

Если пользователь уже существует, повторно создавать его не нужно.

Скопировать проект:

```bash
sudo install -d -o root -g pipeliner -m 0750 /opt/php-pipeliner
sudo cp -a /path/to/php-pipeliner/. /opt/php-pipeliner/
```

Назначить исходникам чтение для группы Pipeliner, но оставить запись только root:

```bash
sudo chown -R root:pipeliner /opt/php-pipeliner
sudo find /opt/php-pipeliner -type d -exec chmod 0750 {} \;
sudo find /opt/php-pipeliner -type f -exec chmod 0640 {} \;
sudo chmod 0750 /opt/php-pipeliner/bin/pipeliner.php
sudo chmod 0750 /opt/php-pipeliner/jobs/*.job.php
```

Отдельно создать доступную для записи runtime-директорию:

```bash
sudo install -d \
    -o pipeliner \
    -g pipeliner \
    -m 0770 \
    /opt/php-pipeliner/var/runs
```

Если job-файлы находятся вне Pipeliner, пользователь `pipeliner` должен иметь право чтения job-файлов, соседнего `tasks/` и всех родительских директорий. Запись следует выдавать только в те внешние каталоги, которые реально изменяют таски.

### 4. Environment-файл worker

Создать закрытый каталог конфигурации:

```bash
sudo install -d -o root -g pipeliner -m 0750 /etc/php-pipeliner
sudo touch /etc/php-pipeliner/worker.env
sudo chown root:pipeliner /etc/php-pipeliner/worker.env
sudo chmod 0640 /etc/php-pipeliner/worker.env
sudoedit /etc/php-pipeliner/worker.env
```

Пример подключения по TCP:

```text
PIPELINER_REDIS_SOCKET=
PIPELINER_REDIS_HOST=127.0.0.1
PIPELINER_REDIS_PORT=6379
PIPELINER_REDIS_DATABASE=0
PIPELINER_REDIS_PREFIX=my_site_pipeliner
PIPELINER_JOBS_DIRECTORY=/srv/my-site/long-processes
PIPELINER_HEARTBEAT_SECONDS=10
PIPELINER_STALE_AFTER_SECONDS=60
PIPELINER_CANCEL_POLL_MS=500
PIPELINER_CANCEL_GRACE_SECONDS=3
PIPELINER_CLEANUP_DELAY_HOURS=24
PIPELINER_CLEANUP_BATCH_SIZE=200
PIPELINER_CLEANUP_MAX_RUNS=2000
PIPELINER_CLEANUP_LOCK_SECONDS=3600
```

Пример подключения через Unix socket:

```text
PIPELINER_REDIS_SOCKET=/run/redis/redis-server.sock
PIPELINER_REDIS_PREFIX=my_site_pipeliner
PIPELINER_JOBS_DIRECTORY=/srv/my-site/long-processes
PIPELINER_HEARTBEAT_SECONDS=10
PIPELINER_STALE_AFTER_SECONDS=60
PIPELINER_CANCEL_POLL_MS=500
PIPELINER_CANCEL_GRACE_SECONDS=3
PIPELINER_CLEANUP_DELAY_HOURS=24
PIPELINER_CLEANUP_BATCH_SIZE=200
PIPELINER_CLEANUP_MAX_RUNS=2000
PIPELINER_CLEANUP_LOCK_SECONDS=3600
```

Для socket-подключения настройте путь и `unixsocketperm 770` в Redis, затем добавьте worker в группу Redis:

```bash
sudo usermod -aG redis pipeliner
sudo systemctl restart redis-server.service
```

После изменения членства в группах необходимо перезапустить worker. Проверить доступ можно от имени сервисного пользователя:

```bash
sudo -u pipeliner redis-cli -s /run/redis/redis-server.sock ping
```

Environment-файл `systemd` применяется только к worker. Веб-приложение, которое вызывает `dispatch*()`, должно получить те же Redis database и prefix через конфигурацию PHP-FPM или окружение сайта. Если prefix/database различаются, сайт и worker фактически будут работать с разными очередями.

### 5. Очистка Redis по cron

Сначала выполнить одноразовую миграцию старых данных от имени сервисного пользователя:

```bash
sudo -u pipeliner bash -c '
set -a
. /etc/php-pipeliner/worker.env
set +a
exec /opt/php-pipeliner/bin/pipeliner.php cleanup --legacy --dry-run
'
```

После проверки отчёта повторить без `--dry-run`.

Для ежедневной очистки создать `/etc/cron.d/php-pipeliner-cleanup`:

```cron
SHELL=/bin/bash
PATH=/usr/local/sbin:/usr/local/bin:/usr/sbin:/usr/bin:/sbin:/bin

17 3 * * * pipeliner set -a; . /etc/php-pipeliner/worker.env; set +a; /opt/php-pipeliner/bin/pipeliner.php cleanup >> /opt/php-pipeliner/var/cleanup.log 2>&1
```

Применить права и проверить cron:

```bash
sudo chown root:root /etc/cron.d/php-pipeliner-cleanup
sudo chmod 0644 /etc/cron.d/php-pipeliner-cleanup
sudo systemctl restart cron.service
sudo systemctl status cron.service
```

Пользователь `pipeliner` уже имеет запись в `/opt/php-pipeliner/var`, поэтому cron сможет создать `cleanup.log` и удалить каталоги запусков. В журнале следует контролировать `status`, `deleted_runs`, `skipped_runs`, `runtime_directories_failed`, `runtime_pending` и ошибки подключения к Redis.

### 6. Сервис systemd

Создать `/etc/systemd/system/php-pipeliner.service`:

```ini
[Unit]
Description=PHP Pipeliner Worker
Documentation=file:/opt/php-pipeliner/README.md
Wants=network-online.target
After=network-online.target redis-server.service
StartLimitIntervalSec=300
StartLimitBurst=20

[Service]
Type=simple
User=pipeliner
Group=pipeliner
WorkingDirectory=/opt/php-pipeliner
EnvironmentFile=/etc/php-pipeliner/worker.env
ExecStart=/opt/php-pipeliner/bin/pipeliner.php worker

Restart=on-failure
RestartSec=5
KillMode=control-group
TimeoutStopSec=30
UMask=0007
NoNewPrivileges=true

StandardOutput=journal
StandardError=journal
SyslogIdentifier=php-pipeliner

[Install]
WantedBy=multi-user.target
```

Значимые настройки:

- `Restart=on-failure` автоматически перезапускает worker после ненулевого exit code, сигнала или аварии;
- `RestartSec=5` предотвращает слишком частые немедленные рестарты;
- `StartLimitBurst=20` ограничивает двадцать попыток за пять минут, после чего unit переходит в `failed`;
- `KillMode=control-group` при остановке сервиса завершает worker и запущенные им дочерние task-процессы;
- `UMask=0007` не позволяет создавать runtime-файлы, доступные всем пользователям;
- `NoNewPrivileges=true` запрещает процессам приобретать новые привилегии.

Проверить unit-файл и запустить сервис:

```bash
sudo systemd-analyze verify /etc/systemd/system/php-pipeliner.service
sudo systemctl daemon-reload
sudo systemctl enable --now php-pipeliner.service
sudo systemctl status php-pipeliner.service
```

После этого worker запускается автоматически при загрузке Ubuntu. Вручную держать терминал с `./bin/pipeliner.php worker` не требуется.

### 7. Управление сервисом

Основные команды:

```bash
sudo systemctl status php-pipeliner.service
sudo systemctl is-active php-pipeliner.service
sudo systemctl is-enabled php-pipeliner.service

sudo systemctl restart php-pipeliner.service
sudo systemctl stop php-pipeliner.service
sudo systemctl start php-pipeliner.service
```

Просмотр последних сообщений и наблюдение в реальном времени:

```bash
sudo journalctl -u php-pipeliner.service -n 100 --no-pager
sudo journalctl -u php-pipeliner.service -f
sudo journalctl -u php-pipeliner.service --since "1 hour ago"
```

Количество автоматических рестартов и результат последнего запуска:

```bash
sudo systemctl show php-pipeliner.service \
    -p NRestarts \
    -p Result \
    -p ExecMainStatus
```

stdout/stderr самого worker попадает в journal. stdout/stderr каждого таска хранится отдельно:

```text
/opt/php-pipeliner/var/runs/<run-id>/task-N.out.log
/opt/php-pipeliner/var/runs/<run-id>/task-N.err.log
```

### 8. Что происходит при падении

Если основной worker завершается аварийно, `systemd` запускает новый процесс через пять секунд. При этом Pipeliner намеренно не освобождает активную джобу автоматически: Redis-резервирование защищает от одновременного запуска второго экземпляра тяжёлой операции.

Следствие: перезапуск worker и восстановление прерванной джобы — разные операции.

После превышения `PIPELINER_STALE_AFTER_SECONDS` прерванный запуск отображается как `stale`. Программист или администратор должен явно решить, что делать:

```bash
sudo -u pipeliner bash -c '
set -a
. /etc/php-pipeliner/worker.env
set +a
exec /opt/php-pipeliner/bin/pipeliner.php run-status <run-id>
'
```

Полностью повторить конвейер:

```bash
sudo -u pipeliner bash -c '
set -a
. /etc/php-pipeliner/worker.env
set +a
exec /opt/php-pipeliner/bin/pipeliner.php blocked:retry <run-id>
'
```

Либо пометить запуск неуспешным, освободить джобу и перейти к следующему явно отложенному запуску:

```bash
sudo -u pipeliner bash -c '
set -a
. /etc/php-pipeliner/worker.env
set +a
exec /opt/php-pipeliner/bin/pipeliner.php blocked:skip <run-id>
'
```

Перед ручным `restart` или обновлением Pipeliner рекомендуется проверить, нет ли выполняющихся многочасовых джоб. Остановка сервиса прервёт дочерние таски, а их запуски затем потребуют явного retry или skip.

Если worker падает чаще двадцати раз за пять минут, `systemd` остановит автоматические попытки и покажет состояние `failed`. После устранения причины:

```bash
sudo systemctl reset-failed php-pipeliner.service
sudo systemctl start php-pipeliner.service
sudo systemctl status php-pipeliner.service
```

Для внешнего мониторинга следует контролировать как минимум:

- результат `systemctl is-active php-pipeliner.service`;
- рост `NRestarts`;
- записи уровня error в journal;
- джобы в состояниях `blocked` и `stale`, а также долго не завершающиеся `cancelling`;
- свободное место в `/opt/php-pipeliner/var` и Redis;
- доступность Redis через `redis-cli ping` или `redis-cli -s <socket> ping`.

Сам `systemd` перезапускает процесс, но не отправляет уведомления. Для оповещений подключите существующую систему мониторинга либо отдельный `OnFailure=` unit.

### 9. Обновление unit-файла или кода

После изменения unit-файла:

```bash
sudo systemd-analyze verify /etc/systemd/system/php-pipeliner.service
sudo systemctl daemon-reload
sudo systemctl restart php-pipeliner.service
```

После обновления PHP-кода сначала выполнить проверки:

```bash
cd /opt/php-pipeliner
/usr/bin/php8.3 -d zend.assertions=1 -d assert.exception=1 tests/run.php
```

Затем проверить состояние активных джоб и только после этого перезапускать worker.

Справочные материалы: [пакет PHP CLI в Ubuntu 24.04](https://packages.ubuntu.com/noble/php-cli), [установка Redis на Ubuntu/Debian](https://redis.io/docs/latest/operate/oss_and_stack/install/archive/install-redis/install-redis-on-linux/), [управление systemd unit-файлами в Ubuntu](https://documentation.ubuntu.com/server/explanation/software/changing-package-files/), [journalctl](https://www.freedesktop.org/software/systemd/man/latest/journalctl.html).

## Тесты

```bash
php -d zend.assertions=1 -d assert.exception=1 tests/run.php
php -d zend.assertions=1 -d assert.exception=1 tests/integration.php
```

`tests/integration.php` требует доступный Redis из текущей конфигурации окружения. Он проверяет очередь, блокировки, отмену долгого процесса, отсутствие постоянной истории, dry-run, legacy-миграцию, удаление терминальных запусков и безопасную очистку `var/runs/` без перехода по символическим ссылкам.
