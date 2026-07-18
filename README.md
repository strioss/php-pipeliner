# php-pipeliner

Минимальный конвейер долгих PHP-задач на PHP 8.4 и Redis Streams, без Composer и сторонних PHP-библиотек.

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

Worker — отдельный долгоживущий PHP-процесс. Он читает Redis Stream, выполняет одну джобу за раз и запускает каждый таск в отдельном дочернем PHP-процессе:

```bash
php bin/pipeliner.php worker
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
$status->state;        // free, queued, running, blocked или stale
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
| `blocked` | Таск завершился ошибкой; резервирование намеренно сохранено |
| `stale` | Для `queued` или `running` слишком давно не обновлялись `heartbeat_at` и `updated_at` |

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
| `resolution` | Результат разрешения: например `completed`, `retry` или `skipped` |
| `queue_message_id` | Внутренний идентификатор сообщения Redis Stream |
| `definition` | JSON-снимок джобы на момент постановки в очередь |

Временные поля хранят Unix-время в миллисекундах. Пока событие не произошло, поле содержит пустую строку или `0`.

Сохранённый `status` может иметь значения:

| Статус | Значение |
|---|---|
| `waiting` | Повторный запуск явно поставлен после текущего экземпляра |
| `queued` | Запуск готов и ожидает worker |
| `running` | Выполняется |
| `blocked` | Остановлен после ошибки и сохраняет резервирование джобы |
| `completed` | Все таски успешно завершены |
| `failed` | Заблокированный или stale-запуск был явно пропущен |

`effectiveStatus` обычно совпадает с `status`, но может вернуть `stale`. Это вычисляемое состояние: Redis-поле `status` при такой проверке не перезаписывается.

Прогресс меняется только тогда, когда таск явно сообщает его через контекст:

```php
$context->progress(50, 'Обработана половина записей');
```

Сам worker независимо обновляет heartbeat с интервалом `PIPELINER_HEARTBEAT_SECONDS`. Запуск считается `stale`, если последнее обновление старше `PIPELINER_STALE_AFTER_SECONDS`. Система только показывает `stale`, но не снимает резервирование автоматически.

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
php bin/pipeliner.php status getsite.job
php bin/pipeliner.php run-status <run-id>
```

Обе команды печатают JSON. `status` показывает джобу и её активный запуск, а `run-status` позволяет проверить конкретный запуск, в том числе уже завершённый.

Если имя джобы, формат `run_id` или сам запуск некорректны, PHP API выбрасывает `Pipeliner\Exception\PipelinerException`. Ошибки соединения с Redis также выбрасываются как исключения и должны обрабатываться HTTP-слоем сайта.

### Заблокированные и stale-запуски

При ошибке или потере heartbeat джоба остаётся зарезервированной. Решение принимается вручную:

```bash
php bin/pipeliner.php blocked:retry <run-id>
php bin/pipeliner.php blocked:skip <run-id>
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

## Тесты

```bash
php -d zend.assertions=1 -d assert.exception=1 tests/run.php
```
