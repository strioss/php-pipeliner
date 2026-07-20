<?php

declare(strict_types=1);

namespace Pipeliner\Exception {
    class PipelinerException extends \RuntimeException {}

    final class RedisException extends PipelinerException {}

    final class TaskCancelledException extends PipelinerException {}

    final class JobAlreadyActiveException extends PipelinerException
    {
        /** Создаёт ошибку повторного запуска и сохраняет сведения об уже активном экземпляре. */
        public function __construct(
            public readonly string $jobName,
            public readonly string $activeRunId,
            public readonly string $activeStatus,
        ) {
            parent::__construct("Job '{$jobName}' is already active.");
        }
    }
}

namespace Pipeliner\Definition {
    use Pipeliner\Exception\PipelinerException;

    final readonly class JobDefinition
    {
        public string $tasksDirectory;

        /**
         * Создаёт проверенное описание джобы и определяет директорию её атомарных тасков.
         *
         * @param list<TaskDefinition> $tasks
         */
        public function __construct(public string $name, public string $file, public array $tasks, ?string $tasksDirectory = null)
        {
            // Разрешает имя из латинских букв, цифр, _ и -, начинающееся с буквы и оканчивающееся на .job.
            if (!preg_match('/^[a-zA-Z][a-zA-Z0-9_-]*\.job$/', $name)) {
                throw new PipelinerException("Job name must end with .job: {$name}");
            }
            if ($tasks === []) {
                throw new PipelinerException("Job {$name} must contain at least one task.");
            }
            $ids = [];
            foreach ($tasks as $task) {
                if (!$task instanceof TaskDefinition) {
                    throw new PipelinerException('Every job step must be a TaskDefinition.');
                }
                if (isset($ids[$task->id])) {
                    throw new PipelinerException("Duplicate task id: {$task->id}");
                }
                $ids[$task->id] = true;
            }

            $directory = realpath($tasksDirectory ?? dirname($file) . '/tasks');
            if ($directory === false || !is_dir($directory)) {
                throw new PipelinerException('Tasks directory not found next to job: ' . ($tasksDirectory ?? dirname($file) . '/tasks'));
            }
            $this->tasksDirectory = $directory;
        }

        /**
         * Строит определение джобы из пути *.job.php и списка её шагов.
         *
         * @param list<TaskDefinition> $tasks
         */
        public static function fromFile(string $file, array $tasks): self
        {
            $basename = basename($file);
            if (!str_ends_with($basename, '.job.php')) {
                throw new PipelinerException('Job filename must end with .job.php.');
            }
            return new self(substr($basename, 0, -4), $file, $tasks);
        }
    }

    final class DefinitionCodec
    {
        /** Сериализует проверенное определение джобы в JSON-снимок для хранения в Redis. */
        public function encode(JobDefinition $job): string
        {
            // Arrow-функция преобразует каждый объект TaskDefinition в сериализуемый массив шага.
            $tasks = array_map(fn (TaskDefinition $task): array => [
                'name' => $task->name,
                'id' => $task->id,
                'input' => $this->encodeValue($task->input),
            ], $job->tasks);

            return json_encode([
                'name' => $job->name,
                'file' => $job->file,
                'tasks_directory' => $job->tasksDirectory,
                'tasks' => $tasks,
            ], JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
        }

        /** Восстанавливает определение джобы из сохранённого JSON-снимка. */
        public function decode(string $json): JobDefinition
        {
            $data = json_decode($json, true, 512, JSON_THROW_ON_ERROR);
            if (!is_array($data) || !is_array($data['tasks'] ?? null)) {
                throw new PipelinerException('Invalid job definition snapshot.');
            }
            $tasks = [];
            foreach ($data['tasks'] as $task) {
                if (!is_array($task) || !is_array($task['input'] ?? null)) {
                    throw new PipelinerException('Invalid task definition snapshot.');
                }
                $tasks[] = new TaskDefinition(
                    (string) ($task['name'] ?? ''),
                    (string) ($task['id'] ?? ''),
                    $this->decodeValue($task['input']),
                );
            }
            return new JobDefinition(
                (string) ($data['name'] ?? ''),
                (string) ($data['file'] ?? ''),
                $tasks,
                (string) ($data['tasks_directory'] ?? ''),
            );
        }

        /** Рекурсивно преобразует ссылки result() во внутреннее JSON-представление. */
        private function encodeValue(mixed $value): mixed
        {
            if ($value instanceof OutputReference) {
                return ['$pipeliner_result' => $value->path];
            }
            if (is_array($value)) {
                // Arrow-функция рекурсивно кодирует каждый элемент вложенного массива входов.
                return array_map(fn (mixed $item): mixed => $this->encodeValue($item), $value);
            }
            if (is_object($value) || is_resource($value)) {
                throw new PipelinerException('Inputs may contain only JSON values and result() references.');
            }
            return $value;
        }

        /** Рекурсивно восстанавливает объекты OutputReference из JSON-представления. */
        private function decodeValue(mixed $value): mixed
        {
            if (is_array($value) && count($value) === 1 && isset($value['$pipeliner_result'])) {
                return new OutputReference((string) $value['$pipeliner_result']);
            }
            if (is_array($value)) {
                // Arrow-функция рекурсивно декодирует каждый элемент вложенного массива входов.
                return array_map(fn (mixed $item): mixed => $this->decodeValue($item), $value);
            }
            return $value;
        }
    }

    final readonly class JobLoader
    {
        /** Создаёт загрузчик с необязательной директорией джоб по умолчанию. */
        public function __construct(private string $directory) {}

        /** Загружает джобу с суффиксом .job из директории по умолчанию. */
        public function load(string $name): JobDefinition
        {
            // Разрешает имя из латинских букв, цифр, _ и -, начинающееся с буквы и оканчивающееся на .job.
            if (!preg_match('/^[a-zA-Z][a-zA-Z0-9_-]*\.job$/', $name)) {
                throw new PipelinerException("Job name must end with .job: {$name}");
            }
            return $this->loadFile($this->directory . '/' . $name . '.php');
        }

        /** Загружает и проверяет job-файл по произвольному явно указанному пути. */
        public function loadFile(string $file): JobDefinition
        {
            $path = realpath($file);
            if ($path === false || !is_file($path)) {
                throw new PipelinerException("Job file not found: {$file}");
            }
            if (!str_ends_with(basename($path), '.job.php')) {
                throw new PipelinerException("Job filename must end with .job.php: {$path}");
            }
            // Немедленно вызываемая arrow-функция подключает job-файл в изолированной локальной области видимости.
            $definition = (static fn (string $__path): mixed => require $__path)($path);
            if (!$definition instanceof JobDefinition) {
                throw new PipelinerException("Job file must return JobDefinition: {$path}");
            }
            return $definition;
        }
    }
}

namespace Pipeliner\Redis {
    use Pipeliner\Exception\RedisException;

    final readonly class Keyspace
    {
        private string $root;

        /** Создаёт единый Redis hash tag из настроенного префикса ключей. */
        public function __construct(string $prefix)
        {
            // Заменяет все символы, кроме латинских букв, цифр, _ и -, чтобы префикс был безопасной частью Redis-ключа.
            $safe = preg_replace('/[^a-zA-Z0-9_-]/', '_', $prefix) ?: 'pipeliner';
            $this->root = '{' . $safe . '}';
        }

        /** Возвращает корневой префикс всех ключей Pipeliner. */
        public function root(): string { return $this->root; }
        /** Возвращает ключ Redis Stream готовых запусков. */
        public function ready(): string { return $this->root . ':runs:ready'; }
        /** Возвращает ключ активного запуска указанной джобы. */
        public function active(string $job): string { return $this->root . ':job:' . $job . ':active'; }
        /** Возвращает ключ списка явно отложенных запусков джобы. */
        public function waiting(string $job): string { return $this->root . ':job:' . $job . ':waiting'; }
        /** Возвращает ключ временного индекса терминальных запусков, ожидающих удаления. */
        public function cleanup(): string { return $this->root . ':runs:cleanup'; }
        /** Возвращает очередь runtime-каталогов, удаление которых должен подтвердить файловый cleanup. */
        public function runtimeCleanup(): string { return $this->root . ':runs:runtime-cleanup'; }
        /** Возвращает ключ блокировки, запрещающей одновременный запуск двух очисток. */
        public function cleanupLock(): string { return $this->root . ':maintenance:cleanup'; }
        /** Возвращает прежний ключ истории только для одноразового удаления legacy-данных. */
        public function legacyHistory(string $job): string { return $this->root . ':job:' . $job . ':history'; }
        /** Возвращает ключ Hash с состоянием конкретного запуска. */
        public function run(string $id): string { return $this->root . ':run:' . $id; }
        /** Возвращает ключ Hash с результатами шагов запуска. */
        public function results(string $id): string { return $this->root . ':run:' . $id . ':results'; }
        /** Возвращает ключ Stream с событиями и прогрессом запуска. */
        public function events(string $id): string { return $this->root . ':run:' . $id . ':events'; }
    }

    final class RespClient
    {
        /** @var resource|null */
        private $socket = null;

        /**
         * Создаёт минимальный RESP-клиент с настройками соединения Redis.
         *
         * @param array<string, mixed> $config
         */
        public function __construct(private readonly array $config) {}

        /**
         * Кодирует, отправляет Redis-команду и возвращает разобранный RESP-ответ.
         *
         * @param list<string|int|float> $parts
         */
        public function command(array $parts, ?float $timeout = null): mixed
        {
            $this->connect();
            $this->timeout($timeout ?? (float) $this->config['read_timeout']);
            $payload = '*' . count($parts) . "\r\n";
            foreach ($parts as $part) {
                $value = (string) $part;
                $payload .= '$' . strlen($value) . "\r\n{$value}\r\n";
            }
            $offset = 0;
            while ($offset < strlen($payload)) {
                $written = fwrite($this->socket, substr($payload, $offset));
                if ($written === false || $written === 0) {
                    $this->close();
                    throw new RedisException('Failed to write to Redis.');
                }
                $offset += $written;
            }
            return $this->reply();
        }

        /** Закрывает текущее сетевое соединение с Redis. */
        public function close(): void
        {
            if (is_resource($this->socket)) { fclose($this->socket); }
            $this->socket = null;
        }

        /** Лениво открывает соединение и выполняет AUTH/SELECT при необходимости. */
        private function connect(): void
        {
            if (is_resource($this->socket)) { return; }

            $unixSocket = $this->config['socket'] ?? null;
            // Непустой Unix socket имеет приоритет над TCP/TLS-настройками host и port.
            if (is_string($unixSocket) && $unixSocket !== '') {
                $address = str_starts_with($unixSocket, 'unix://')
                    ? $unixSocket
                    : 'unix://' . $unixSocket;
            } else {
                $scheme = ($this->config['tls'] ?? false) ? 'tls' : 'tcp';
                $address = sprintf('%s://%s:%d', $scheme, $this->config['host'], $this->config['port']);
            }
            $code = 0; $message = '';
            $socket = @stream_socket_client($address, $code, $message, (float) $this->config['connect_timeout']);
            if ($socket === false) {
                throw new RedisException("Cannot connect to Redis {$address}: {$message} ({$code})");
            }
            $this->socket = $socket;
            stream_set_blocking($socket, true);
            if (($this->config['password'] ?? null) !== null) {
                $auth = ($this->config['username'] ?? null) === null
                    ? ['AUTH', $this->config['password']]
                    : ['AUTH', $this->config['username'], $this->config['password']];
                $this->command($auth);
            }
            if ((int) ($this->config['database'] ?? 0) !== 0) {
                $this->command(['SELECT', (int) $this->config['database']]);
            }
        }

        /** Разбирает один RESP2/поддерживаемый RESP3-ответ по его префиксу. */
        private function reply(): mixed
        {
            return match ($this->bytes(1)) {
                '+' => $this->line(),
                '-' => throw new RedisException('Redis error: ' . $this->line()),
                ':' => (int) $this->line(),
                '$' => $this->bulk(),
                '*' => $this->arrayReply(),
                '_' => $this->nullReply(),
                '#' => $this->line() === 't',
                ',' => (float) $this->line(),
                default => throw new RedisException('Unsupported Redis response.'),
            };
        }

        /** Читает bulk string Redis, включая null-значение. */
        private function bulk(): ?string
        {
            $length = (int) $this->line();
            if ($length === -1) { return null; }
            $value = $this->bytes($length);
            if ($this->bytes(2) !== "\r\n") { throw new RedisException('Malformed Redis bulk response.'); }
            return $value;
        }

        /** @return list<mixed>|null Читает массив Redis и рекурсивно разбирает его элементы. */
        private function arrayReply(): ?array
        {
            $count = (int) $this->line();
            if ($count === -1) { return null; }
            $items = [];
            for ($i = 0; $i < $count; $i++) { $items[] = $this->reply(); }
            return $items;
        }

        /** Читает RESP3 null и возвращает PHP null. */
        private function nullReply(): null { $this->line(); return null; }

        /** Читает строку Redis до CRLF и удаляет завершающие байты. */
        private function line(): string
        {
            $line = fgets($this->socket);
            if ($line === false) { $this->readFailure(); }
            return substr($line, 0, -2);
        }

        /** Читает из сокета точное количество байтов. */
        private function bytes(int $length): string
        {
            $result = '';
            while (strlen($result) < $length) {
                $chunk = fread($this->socket, $length - strlen($result));
                if ($chunk === false || $chunk === '') { $this->readFailure(); }
                $result .= $chunk;
            }
            return $result;
        }

        /** Закрывает повреждённое соединение и выбрасывает понятную ошибку чтения. */
        private function readFailure(): never
        {
            $meta = is_resource($this->socket) ? stream_get_meta_data($this->socket) : [];
            $this->close();
            throw new RedisException(($meta['timed_out'] ?? false) ? 'Redis read timed out.' : 'Redis connection closed.');
        }

        /** Устанавливает тайм-аут чтения сокета в секундах и микросекундах. */
        private function timeout(float $timeout): void
        {
            $seconds = (int) floor($timeout);
            stream_set_timeout($this->socket, $seconds, (int) (($timeout - $seconds) * 1_000_000));
        }
    }

    final readonly class Scripts
    {
        /** Создаёт исполнитель атомарных Lua-переходов поверх Redis-клиента. */
        public function __construct(private RespClient $redis) {}

        /**
         * Выполняет именованный Lua-скрипт с переданными ключами и аргументами.
         *
         * @param list<string> $keys
         * @param list<string|int|float> $args
         */
        public function run(string $name, array $keys, array $args = []): mixed
        {
            return $this->redis->command(['EVAL', $this->source($name), count($keys), ...$keys, ...$args]);
        }

        /** Возвращает исходный код Lua для требуемого атомарного перехода состояния. */
        private function source(string $name): string
        {
            return match ($name) {
                'dispatch' => <<<'LUA'
local active=redis.call('GET',KEYS[1]); if active then return {0,active} end
redis.call('SET',KEYS[1],ARGV[1]); redis.call('HSET',KEYS[2],'id',ARGV[1],'job',ARGV[2],'status','queued','definition',ARGV[3],'created_at',ARGV[4],'updated_at',ARGV[4],'task_count',ARGV[5],'current_task','','current_task_id','','current_task_index','-1','task_progress','0','progress_message','','worker_id','','heartbeat_at','0','started_at','','finished_at','','error','','resolution','','cancel_requested_at','','cancel_reason','')
local m=redis.call('XADD',KEYS[3],'*','run_id',ARGV[1],'job',ARGV[2]); redis.call('HSET',KEYS[2],'queue_message_id',m); redis.call('XADD',KEYS[4],'*','type','queued','at',ARGV[4]); return {1,ARGV[1]}
LUA,
                'enqueue' => <<<'LUA'
redis.call('HSET',KEYS[3],'id',ARGV[1],'job',ARGV[2],'definition',ARGV[3],'created_at',ARGV[4],'updated_at',ARGV[4],'task_count',ARGV[5],'current_task','','current_task_id','','current_task_index','-1','task_progress','0','progress_message','','worker_id','','heartbeat_at','0','started_at','','finished_at','','error','','resolution','','cancel_requested_at','','cancel_reason',''); local active=redis.call('GET',KEYS[1])
if active then redis.call('HSET',KEYS[3],'status','waiting'); redis.call('RPUSH',KEYS[2],ARGV[1]); redis.call('XADD',KEYS[5],'*','type','waiting','at',ARGV[4]); return {1,'waiting',active} end
redis.call('SET',KEYS[1],ARGV[1]); redis.call('HSET',KEYS[3],'status','queued'); local m=redis.call('XADD',KEYS[4],'*','run_id',ARGV[1],'job',ARGV[2]); redis.call('HSET',KEYS[3],'queue_message_id',m); redis.call('XADD',KEYS[5],'*','type','queued','at',ARGV[4]); return {1,'queued',''}
LUA,
                'finish' => <<<'LUA'
local active=redis.call('GET',KEYS[1]); if active~=ARGV[2] then return {0,active or ''} end; local status=redis.call('HGET',KEYS[3],'status'); if status=='cancelling' and ARGV[5]~='cancelled' then return {0,'cancelling'} end; local old=redis.call('HGET',KEYS[3],'queue_message_id'); if old then redis.call('XACK',KEYS[4],ARGV[7],old); redis.call('XDEL',KEYS[4],old) end
local progress=redis.call('HGET',KEYS[3],'task_progress') or '0'; if ARGV[5]=='completed' then progress='100' end; redis.call('HSET',KEYS[3],'status',ARGV[5],'resolution',ARGV[6],'updated_at',ARGV[4],'finished_at',ARGV[4],'heartbeat_at',ARGV[4],'task_progress',progress); redis.call('ZADD',KEYS[6],ARGV[4],ARGV[2]); redis.call('XADD',KEYS[5],'*','type',ARGV[5],'at',ARGV[4],'resolution',ARGV[6]); local next=redis.call('LPOP',KEYS[2]); if not next then redis.call('DEL',KEYS[1]); return {1,''} end
redis.call('SET',KEYS[1],next); local h=ARGV[1]..':run:'..next; local e=h..':events'; redis.call('HSET',h,'status','queued','updated_at',ARGV[4]); local m=redis.call('XADD',KEYS[4],'*','run_id',next,'job',ARGV[3]); redis.call('HSET',h,'queue_message_id',m); redis.call('XADD',e,'*','type','queued','at',ARGV[4]); return {1,next}
LUA,
                'start' => <<<'LUA'
local active=redis.call('GET',KEYS[1]); if active~=ARGV[1] then return {0,'not-active'} end; local status=redis.call('HGET',KEYS[2],'status'); local requested=redis.call('HGET',KEYS[2],'cancel_requested_at'); if status=='cancelling' or (requested and requested~='') then return {0,'cancelling'} end; if status~='queued' then return {0,status or 'missing'} end
redis.call('HSET',KEYS[2],'status','running','worker_id',ARGV[3],'started_at',ARGV[2],'updated_at',ARGV[2],'heartbeat_at',ARGV[2]); redis.call('XADD',KEYS[3],'*','type','started','at',ARGV[2],'worker_id',ARGV[3]); return {1,'running'}
LUA,
                'block' => <<<'LUA'
local active=redis.call('GET',KEYS[1]); if active~=ARGV[1] then return {0,active or ''} end; local status=redis.call('HGET',KEYS[2],'status'); if status=='cancelling' then return {0,'cancelling'} end; redis.call('HSET',KEYS[2],'status','blocked','error',ARGV[3],'updated_at',ARGV[2],'heartbeat_at',ARGV[2]); redis.call('XADD',KEYS[3],'*','type','blocked','at',ARGV[2],'error',ARGV[3]); return {1,ARGV[1]}
LUA,
                'cancel' => <<<'LUA'
local active=redis.call('GET',KEYS[1]); if active~=ARGV[2] then return {0,'not-active'} end; local status=redis.call('HGET',KEYS[3],'status'); if status=='cancelling' then return {1,'cancelling'} end; if status=='running' then redis.call('HSET',KEYS[3],'status','cancelling','cancel_requested_at',ARGV[4],'cancel_reason',ARGV[5],'updated_at',ARGV[4]); redis.call('XADD',KEYS[5],'*','type','cancellation_requested','at',ARGV[4],'reason',ARGV[5]); return {1,'cancelling'} end; if status~='queued' then return {0,status or 'missing'} end
redis.call('HSET',KEYS[3],'status','cancelled','resolution','cancelled','cancel_requested_at',ARGV[4],'cancel_reason',ARGV[5],'updated_at',ARGV[4],'finished_at',ARGV[4],'heartbeat_at',ARGV[4]); redis.call('ZADD',KEYS[6],ARGV[4],ARGV[2]); redis.call('XADD',KEYS[5],'*','type','cancellation_requested','at',ARGV[4],'reason',ARGV[5]); redis.call('XADD',KEYS[5],'*','type','cancelled','at',ARGV[4],'resolution','cancelled'); local old=redis.call('HGET',KEYS[3],'queue_message_id'); if old then redis.pcall('XACK',KEYS[4],ARGV[6],old); redis.call('XDEL',KEYS[4],old) end; local next=redis.call('LPOP',KEYS[2]); if not next then redis.call('DEL',KEYS[1]); return {1,'cancelled'} end
redis.call('SET',KEYS[1],next); local h=ARGV[1]..':run:'..next; local e=h..':events'; redis.call('HSET',h,'status','queued','updated_at',ARGV[4]); local m=redis.call('XADD',KEYS[4],'*','run_id',next,'job',ARGV[3]); redis.call('HSET',h,'queue_message_id',m); redis.call('XADD',e,'*','type','queued','at',ARGV[4]); return {1,'cancelled'}
LUA,
                'cleanup_run' => <<<'LUA'
local score=redis.call('ZSCORE',KEYS[6],ARGV[1]); if not score then return {0,'not-indexed'} end; if tonumber(score)>tonumber(ARGV[2]) then return {0,'not-due'} end
if redis.call('EXISTS',KEYS[3])==0 then redis.call('ZADD',KEYS[9],ARGV[2],ARGV[1]); redis.call('UNLINK',KEYS[4],KEYS[5]); redis.call('ZREM',KEYS[6],ARGV[1]); return {1,'missing'} end
local job=redis.call('HGET',KEYS[3],'job'); local status=redis.call('HGET',KEYS[3],'status'); if job~=ARGV[4] then return {0,'job-changed'} end; if status~='completed' and status~='cancelled' and status~='failed' then redis.call('ZREM',KEYS[6],ARGV[1]); return {0,'non-terminal'} end
if redis.call('GET',KEYS[1])==ARGV[1] or redis.call('LPOS',KEYS[2],ARGV[1]) then return {0,'reserved'} end; local old=redis.call('HGET',KEYS[3],'queue_message_id'); if old then redis.pcall('XACK',KEYS[7],ARGV[3],old); redis.call('XDEL',KEYS[7],old) end
redis.call('ZADD',KEYS[9],ARGV[2],ARGV[1]); redis.call('UNLINK',KEYS[3],KEYS[4],KEYS[5]); redis.call('ZREM',KEYS[6],ARGV[1]); redis.call('ZREM',KEYS[8],ARGV[1]); return {1,'deleted'}
LUA,
                'cleanup_unlock' => <<<'LUA'
if redis.call('GET',KEYS[1])==ARGV[1] then return redis.call('DEL',KEYS[1]) end; return 0
LUA,
                'queue_delete' => <<<'LUA'
redis.pcall('XACK',KEYS[1],ARGV[1],ARGV[2]); return redis.call('XDEL',KEYS[1],ARGV[2])
LUA,
                'retry' => <<<'LUA'
local active=redis.call('GET',KEYS[1]); if active~=ARGV[1] then return {0,'not-active'} end; local status=redis.call('HGET',KEYS[2],'status'); local hb=tonumber(redis.call('HGET',KEYS[2],'heartbeat_at') or '0'); local up=tonumber(redis.call('HGET',KEYS[2],'updated_at') or '0'); local seen=hb>0 and hb or up; if status~='blocked' and not ((status=='running' or status=='queued' or status=='cancelling') and seen<=tonumber(ARGV[3])) then return {0,status or 'missing'} end
local old=redis.call('HGET',KEYS[2],'queue_message_id'); if old then redis.call('XACK',KEYS[4],ARGV[4],old); redis.call('XDEL',KEYS[4],old) end; redis.call('DEL',KEYS[3]); redis.call('HSET',KEYS[2],'status','queued','updated_at',ARGV[2],'started_at','','finished_at','','current_task','','current_task_id','','current_task_index','-1','task_progress','0','progress_message','','worker_id','','heartbeat_at','0','error','','resolution','retry','cancel_requested_at','','cancel_reason',''); local m=redis.call('XADD',KEYS[4],'*','run_id',ARGV[1],'job',ARGV[5]); redis.call('HSET',KEYS[2],'queue_message_id',m); redis.call('XADD',KEYS[5],'*','type','retried','at',ARGV[2]); return {1,ARGV[1]}
LUA,
                default => throw new RedisException("Unknown script: {$name}"),
            };
        }
    }

    /**
     * Преобразует плоский RESP-массив Redis вида key, value в ассоциативный PHP-массив.
     *
     * @param list<mixed>|null $flat
     * @return array<string, string>
     */
    function map(?array $flat): array
    {
        $result = [];
        if ($flat === null) { return $result; }
        for ($i = 0; $i + 1 < count($flat); $i += 2) { $result[(string) $flat[$i]] = (string) $flat[$i + 1]; }
        return $result;
    }

    /**
     * Собирает аргументы команды HSET из ассоциативного массива полей.
     *
     * @param array<string, string|int|float> $fields
     * @return list<string|int|float>
     */
    function hset(string $key, array $fields): array
    {
        $command = ['HSET', $key];
        foreach ($fields as $name => $value) { $command[] = $name; $command[] = $value; }
        return $command;
    }
}

namespace Pipeliner\Dispatch {
    use Pipeliner\Definition\DefinitionCodec;
    use Pipeliner\Definition\JobDefinition;
    use Pipeliner\Definition\JobLoader;
    use Pipeliner\Exception\JobAlreadyActiveException;
    use Pipeliner\Exception\PipelinerException;
    use Pipeliner\Redis\Keyspace;
    use Pipeliner\Redis\RespClient;
    use Pipeliner\Redis\Scripts;

    final readonly class Dispatcher
    {
        /** Создаёт сервис постановки джоб с атомарными Redis-переходами. */
        public function __construct(private JobLoader $loader, private DefinitionCodec $codec, private RespClient $redis, private Scripts $scripts, private Keyspace $keys) {}

        /** Загружает джобу из директории по умолчанию и ставит её в очередь без разрешения дубля. */
        public function dispatch(string $job): string { return $this->dispatchDefinition($this->loader->load($job)); }

        /** Загружает job-файл по явному пути и ставит его в очередь без разрешения дубля. */
        public function dispatchFile(string $file): string { return $this->dispatchDefinition($this->loader->loadFile($file)); }

        /** Атомарно резервирует имя джобы, создаёт запуск и возвращает новый run_id. */
        public function dispatchDefinition(JobDefinition $job): string
        {
            $id = bin2hex(random_bytes(16)); $now = (int) floor(microtime(true) * 1000);
            $reply = $this->scripts->run('dispatch', [$this->keys->active($job->name), $this->keys->run($id), $this->keys->ready(), $this->keys->events($id)], [$id, $job->name, $this->codec->encode($job), $now, count($job->tasks)]);
            if (!is_array($reply) || count($reply) < 2) { throw new PipelinerException('Invalid dispatch response.'); }
            if ((int) $reply[0] !== 1) {
                $active = (string) $reply[1];
                $status = (string) ($this->redis->command(['HGET', $this->keys->run($active), 'status']) ?? 'unknown');
                throw new JobAlreadyActiveException($job->name, $active, $status);
            }
            return $id;
        }

        /** Явно ставит повтор джобы из директории по умолчанию после активного запуска. */
        public function enqueueAfterCurrent(string $job): string { return $this->enqueueDefinitionAfterCurrent($this->loader->load($job)); }

        /** Явно ставит повтор job-файла по указанному пути после активного запуска. */
        public function enqueueFileAfterCurrent(string $file): string { return $this->enqueueDefinitionAfterCurrent($this->loader->loadFile($file)); }

        /** Создаёт ожидающий запуск либо сразу активирует его, если джоба свободна. */
        public function enqueueDefinitionAfterCurrent(JobDefinition $job): string
        {
            $id = bin2hex(random_bytes(16)); $now = (int) floor(microtime(true) * 1000);
            $this->scripts->run('enqueue', [$this->keys->active($job->name), $this->keys->waiting($job->name), $this->keys->run($id), $this->keys->ready(), $this->keys->events($id)], [$id, $job->name, $this->codec->encode($job), $now, count($job->tasks)]);
            return $id;
        }
    }
}

namespace Pipeliner\Monitor {
    use Pipeliner\Exception\PipelinerException;
    use Pipeliner\Redis\Keyspace;
    use Pipeliner\Redis\RespClient;
    use function Pipeliner\Redis\map;

    final readonly class RunStatus
    {
        /**
         * Хранит исходные поля запуска и его вычисленное состояние, включая stale.
         *
         * @param array<string, string> $data
         */
        public function __construct(public array $data, public string $effectiveStatus) {}
        /** @return array<string, string> Возвращает поля запуска вместе с effective_status. */
        public function toArray(): array { return ['effective_status' => $this->effectiveStatus] + $this->data; }
    }

    final readonly class JobStatus
    {
        /** Создаёт снимок доступности джобы, активного запуска и длины явной очереди. */
        public function __construct(public string $jobName, public string $state, public ?string $activeRunId, public int $waitingRuns, public ?RunStatus $activeRun) {}
        /** @return array<string, mixed> Возвращает состояние джобы в форме для JSON-ответа. */
        public function toArray(): array { return ['job' => $this->jobName, 'state' => $this->state, 'active_run_id' => $this->activeRunId, 'waiting_runs' => $this->waitingRuns, 'active_run' => $this->activeRun?->toArray()]; }
    }

    final readonly class Monitor
    {
        /** Создаёт сервис чтения состояния с настроенным порогом stale. */
        public function __construct(private RespClient $redis, private Keyspace $keys, private int $staleAfterSeconds) {}

        /** Возвращает свободное или активное состояние джобы вместе с текущим запуском. */
        public function job(string $name): JobStatus
        {
            // Разрешает имя из латинских букв, цифр, _ и -, начинающееся с буквы и оканчивающееся на .job.
            if (!preg_match('/^[a-zA-Z][a-zA-Z0-9_-]*\.job$/', $name)) { throw new PipelinerException("Job name must end with .job: {$name}"); }
            $active = $this->redis->command(['GET', $this->keys->active($name)]);
            $waiting = (int) $this->redis->command(['LLEN', $this->keys->waiting($name)]);
            if ($active === null) { return new JobStatus($name, 'free', null, $waiting, null); }
            $run = $this->run((string) $active);
            return new JobStatus($name, $run->effectiveStatus, (string) $active, $waiting, $run);
        }

        /** Возвращает состояние запуска и вычисляет stale по heartbeat/updated_at. */
        public function run(string $id): RunStatus
        {
            // Разрешает ровно 32 строчные шестнадцатеричные цифры — формат run_id из random_bytes(16).
            if (!preg_match('/^[a-f0-9]{32}$/', $id)) { throw new PipelinerException("Invalid run id: {$id}"); }
            $data = map($this->redis->command(['HGETALL', $this->keys->run($id)]));
            if ($data === []) { throw new PipelinerException("Run not found: {$id}"); }
            $status = $data['status'] ?? 'unknown';
            if ($status === 'running' || $status === 'queued' || $status === 'cancelling') {
                $seen = max((int) ($data['heartbeat_at'] ?? 0), (int) ($data['updated_at'] ?? 0));
                if ($seen > 0 && $seen <= ((int) floor(microtime(true) * 1000) - $this->staleAfterSeconds * 1000)) { $status = 'stale'; }
            }
            return new RunStatus($data, $status);
        }
    }
}

namespace Pipeliner\Cancellation {
    use Pipeliner\Exception\PipelinerException;
    use Pipeliner\Monitor\Monitor;
    use Pipeliner\Redis\Keyspace;
    use Pipeliner\Redis\Scripts;

    final readonly class CancellationResult
    {
        /** Создаёт результат запроса отмены с идентификатором запуска и достигнутым состоянием. */
        public function __construct(public string $runId, public string $status) {}

        /** @return array{run_id:string,status:string} Возвращает результат отмены в форме для JSON-ответа. */
        public function toArray(): array { return ['run_id' => $this->runId, 'status' => $this->status]; }
    }

    final readonly class Cancellation
    {
        /** Создаёт сервис атомарного запроса остановки активной джобы. */
        public function __construct(private Scripts $scripts, private Keyspace $keys, private Monitor $monitor, private string $group) {}

        /** Находит активный запуск джобы, запрашивает его отмену и возвращает итог запроса. */
        public function cancelJob(string $jobName, string $reason = ''): CancellationResult
        {
            $job = $this->monitor->job($jobName);
            if ($job->activeRunId === null) { throw new PipelinerException("Job is not active: {$jobName}"); }

            return $this->cancelRun($job->activeRunId, $reason);
        }

        /** Атомарно отменяет queued-запуск либо переводит выполняющийся запуск в cancelling. */
        public function cancelRun(string $runId, string $reason = ''): CancellationResult
        {
            if (strlen($reason) > 1000) { throw new PipelinerException('Cancellation reason must not exceed 1000 bytes.'); }
            $run = $this->monitor->run($runId);
            if ($run->effectiveStatus === 'stale') { throw new PipelinerException('Stale runs require an explicit retry or skip decision.'); }
            $jobName = $run->data['job'];
            $now = (int) floor(microtime(true) * 1000);
            $reply = $this->scripts->run('cancel', [
                $this->keys->active($jobName),
                $this->keys->waiting($jobName),
                $this->keys->run($runId),
                $this->keys->ready(),
                $this->keys->events($runId),
                $this->keys->cleanup(),
            ], [$this->keys->root(), $runId, $jobName, $now, $reason, $this->group]);
            if (!is_array($reply) || (int) ($reply[0] ?? 0) !== 1) {
                throw new PipelinerException('Run cannot be cancelled: ' . (string) ($reply[1] ?? 'unknown'));
            }

            return new CancellationResult($runId, (string) $reply[1]);
        }
    }
}

namespace Pipeliner\Task {
    use Pipeliner\Definition\DefinitionCodec;
    use Pipeliner\Definition\OutputReference;
    use Pipeliner\Exception\PipelinerException;
    use Pipeliner\Exception\TaskCancelledException;
    use Pipeliner\Redis\Keyspace;
    use Pipeliner\Redis\RespClient;
    use function Pipeliner\Redis\hset;
    use function Pipeliner\Redis\map;

    /**
     * Передаёт выполняемому таску сведения о текущей попытке и служебные операции Pipeliner.
     *
     * Контекст создаётся TaskExecutor перед вызовом *.task.php. Его не следует создавать вручную
     * или сохранять между запусками: объект связан с Redis-состоянием конкретного запуска.
     */
    final readonly class TaskContext
    {
        /**
         * Создаёт контекст конкретной попытки таска с Redis и рабочей директорией запуска.
         *
         * @param string $runId Идентификатор запуска джобы; одинаков для всех её тасков и повторных попыток.
         * @param string $taskRunId Уникальный идентификатор текущей попытки таска.
         * @param string $directory Общая рабочая директория всех тасков этого запуска.
         */
        public function __construct(private RespClient $redis, private Keyspace $keys, public string $runId, public string $taskRunId, private string $directory) {}
        /**
         * Возвращает рабочую директорию текущего запуска для временных и результирующих файлов.
         *
         * Директория общая для последовательных тасков одной джобы и сохраняется при retry.
         * После retention-периода она удаляется командой cleanup, поэтому не является постоянным хранилищем.
         */
        public function workDirectory(): string { return $this->directory; }
        /**
         * Возвращает true, если для текущего запуска запрошена отмена.
         *
         * Каждый вызов читает Redis. Долгому таску следует проверять отмену между порциями работы,
         * самостоятельно закрывая файлы, транзакции и созданные им дочерние процессы.
         */
        public function cancellationRequested(): bool
        {
            $requestedAt = $this->redis->command(['HGET', $this->keys->run($this->runId), 'cancel_requested_at']);

            return $requestedAt !== null && $requestedAt !== '';
        }
        /**
         * Выбрасывает TaskCancelledException, если для текущего запуска запрошена отмена.
         *
         * Исключение не следует подавлять: для освобождения локальных ресурсов используйте finally.
         */
        public function throwIfCancellationRequested(): void
        {
            if ($this->cancellationRequested()) { throw new TaskCancelledException("Run cancellation requested: {$this->runId}"); }
        }
        /**
         * Сохраняет прогресс текущего таска в Redis Hash запуска и добавляет событие progress в Redis Stream.
         *
         * Процент автоматически ограничивается диапазоном 0..100. Сообщение видно через Monitor,
         * поэтому оно должно быть коротким и не содержать паролей, токенов и других секретов.
         */
        public function progress(int $percent, string $message = ''): void
        {
            $percent = max(0, min(100, $percent)); $now = (int) floor(microtime(true) * 1000);
            $this->redis->command(hset($this->keys->run($this->runId), ['task_progress' => $percent, 'progress_message' => $message, 'updated_at' => $now]));
            $this->redis->command(['XADD', $this->keys->events($this->runId), '*', 'type', 'progress', 'task_run_id', $this->taskRunId, 'percent', $percent, 'message', $message, 'at', $now]);
        }
    }

    final readonly class TaskLoader
    {
        /** Создаёт загрузчик атомарных тасков из директории конкретной джобы. */
        public function __construct(private string $directory) {}
        /** Загружает *.task.php по безопасному имени и проверяет, что файл вернул callable. */
        public function load(string $name): callable
        {
            // Разрешает имя из латинских букв, цифр, _ и -, начинающееся с буквы и оканчивающееся на .task.
            if (!preg_match('/^[a-zA-Z][a-zA-Z0-9_-]*\.task$/', $name)) { throw new PipelinerException("Task name must end with .task: {$name}"); }
            $path = $this->directory . '/' . $name . '.php';
            if (!is_file($path)) { throw new PipelinerException("Task file not found: {$path}"); }
            // Немедленно вызываемая arrow-функция подключает task-файл в изолированной локальной области видимости.
            $task = (static fn (string $__path): mixed => require $__path)($path);
            if (!is_callable($task)) { throw new PipelinerException("Task file must return a callable: {$path}"); }
            return $task;
        }
    }

    final readonly class TaskExecutor
    {
        /** Создаёт исполнитель одного шага сохранённого запуска. */
        public function __construct(private RespClient $redis, private Keyspace $keys, private DefinitionCodec $codec, private string $runtimeDirectory) {}

        /** Загружает входы шага, выполняет таск и сохраняет его JSON-результат либо ошибку. */
        public function execute(string $runId, int $index): void
        {
            $run = map($this->redis->command(['HGETALL', $this->keys->run($runId)]));
            if ($run === []) { throw new PipelinerException("Run not found: {$runId}"); }
            if ($this->redis->command(['GET', $this->keys->active($run['job'])]) !== $runId) { throw new PipelinerException('Run no longer owns the job reservation.'); }
            $job = $this->codec->decode($run['definition']);
            $step = $job->tasks[$index] ?? throw new PipelinerException("Task index not found: {$index}");
            $input = $this->resolve($step->input, $runId);
            $directory = $this->runtimeDirectory . '/' . $runId;
            if (!is_dir($directory) && !mkdir($directory, 0770, true) && !is_dir($directory)) { throw new PipelinerException("Cannot create runtime directory: {$directory}"); }
            $taskRunId = $runId . ':' . $index . ':' . bin2hex(random_bytes(4));
            $context = new TaskContext($this->redis, $this->keys, $runId, $taskRunId, $directory);
            try {
                $result = ((new TaskLoader($job->tasksDirectory))->load($step->name))($context, $input);
                $context->throwIfCancellationRequested();
                $json = json_encode($result, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
                $this->redis->command(['HSET', $this->keys->results($runId), $step->id, $json]);
                $this->redis->command(['XADD', $this->keys->events($runId), '*', 'type', 'task_completed', 'task', $step->name, 'task_id', $step->id, 'at', (int) floor(microtime(true) * 1000)]);
            } catch (TaskCancelledException $error) {
                $this->redis->command(['XADD', $this->keys->events($runId), '*', 'type', 'task_cancellation_observed', 'task', $step->name, 'task_id', $step->id, 'at', (int) floor(microtime(true) * 1000)]);
                throw $error;
            } catch (\Throwable $error) {
                $message = get_class($error) . ': ' . $error->getMessage();
                $this->redis->command(hset($this->keys->run($runId), ['error' => $message, 'updated_at' => (int) floor(microtime(true) * 1000)]));
                throw $error;
            }
        }

        /** Рекурсивно заменяет result()-ссылки фактическими значениями предыдущих шагов. */
        private function resolve(mixed $value, string $runId): mixed
        {
            if ($value instanceof OutputReference) {
                $parts = explode('.', $value->path); $step = array_shift($parts);
                $json = $this->redis->command(['HGET', $this->keys->results($runId), $step]);
                if ($json === null) { throw new PipelinerException("Result not found: {$step}"); }
                $result = json_decode((string) $json, true, 512, JSON_THROW_ON_ERROR);
                foreach ($parts as $part) {
                    if (!is_array($result) || !array_key_exists($part, $result)) { throw new PipelinerException("Result path not found: {$value->path}"); }
                    $result = $result[$part];
                }
                return $result;
            }
            if (is_array($value)) {
                // Arrow-функция рекурсивно разрешает ссылки в каждом элементе входного массива.
                return array_map(fn (mixed $item): mixed => $this->resolve($item, $runId), $value);
            }
            return $value;
        }
    }
}

namespace Pipeliner\Worker {
    use Pipeliner\Definition\DefinitionCodec;
    use Pipeliner\Exception\PipelinerException;
    use Pipeliner\Exception\RedisException;
    use Pipeliner\Redis\Keyspace;
    use Pipeliner\Redis\RespClient;
    use Pipeliner\Redis\Scripts;
    use function Pipeliner\Redis\hset;
    use function Pipeliner\Redis\map;

    final class RotatingTaskLog
    {
        /** @var resource|null Текущий файловый поток лога. */
        private mixed $handle = null;
        private int $size = 0;

        /** Открывает текущий лог и перед новым выводом архивирует уже заполненный файл. */
        public function __construct(private readonly string $path, private readonly int $maxBytes, private readonly int $maxArchives)
        {
            $this->open(false);
            if ($this->maxBytes > 0 && $this->size >= $this->maxBytes) { $this->rotate(); }
        }

        /** Записывает весь блок без потери байтов, переходя к новому файлу на установленной границе размера. */
        public function write(string $chunk): void
        {
            $length = strlen($chunk);
            if ($length === 0) { return; }
            if ($this->maxBytes <= 0) {
                $this->append($chunk);
                $this->flush();
                return;
            }

            $offset = 0;
            while ($offset < $length) {
                if ($this->size >= $this->maxBytes) { $this->rotate(); }
                $partLength = min($length - $offset, $this->maxBytes - $this->size);
                $this->append(substr($chunk, $offset, $partLength));
                $offset += $partLength;
            }
            $this->flush();
        }

        /** Закрывает текущий файловый поток; повторный вызов безопасен. */
        public function close(): void
        {
            if (is_resource($this->handle)) { fclose($this->handle); }
            $this->handle = null;
        }

        /** Закрывает забытый вызывающей стороной файловый поток без выбрасывания исключений. */
        public function __destruct() { $this->close(); }

        /** Открывает текущий файл для продолжения либо с очисткой и запоминает фактический размер. */
        private function open(bool $truncate): void
        {
            if (is_link($this->path)) { throw new PipelinerException("Task log cannot be a symbolic link: {$this->path}"); }
            $handle = fopen($this->path, $truncate ? 'wb' : 'ab');
            if ($handle === false) { throw new PipelinerException("Cannot open task log: {$this->path}"); }
            $stat = fstat($handle);
            $this->handle = $handle;
            $this->size = $truncate ? 0 : (int) ($stat['size'] ?? 0);
        }

        /** Сдвигает архивы, превращает текущий файл в .1 и создаёт новый пустой лог. */
        private function rotate(): void
        {
            $this->close();
            for ($archive = $this->maxArchives; $archive >= 1; $archive--) {
                $target = $this->path . '.' . $archive;
                $source = $archive === 1 ? $this->path : $this->path . '.' . ($archive - 1);
                if ((file_exists($target) || is_link($target)) && !unlink($target)) { throw new PipelinerException("Cannot remove old task log archive: {$target}"); }
                if ((file_exists($source) || is_link($source)) && !rename($source, $target)) { throw new PipelinerException("Cannot rotate task log {$source} to {$target}"); }
            }
            if ($this->maxArchives === 0 && (file_exists($this->path) || is_link($this->path)) && !unlink($this->path)) {
                throw new PipelinerException("Cannot truncate rotated task log: {$this->path}");
            }
            $this->open(true);
        }

        /** Дописывает блок с обработкой частичной записи fwrite() и обновляет текущий размер. */
        private function append(string $chunk): void
        {
            if (!is_resource($this->handle)) { throw new PipelinerException("Task log is closed: {$this->path}"); }
            $length = strlen($chunk); $offset = 0;
            while ($offset < $length) {
                $written = fwrite($this->handle, substr($chunk, $offset));
                if ($written === false || $written === 0) { throw new PipelinerException("Cannot write task log: {$this->path}"); }
                $offset += $written; $this->size += $written;
            }
        }

        /** Делает записанные байты видимыми читателям текущего лога без fsync на диск. */
        private function flush(): void
        {
            if (!is_resource($this->handle) || !fflush($this->handle)) { throw new PipelinerException("Cannot flush task log: {$this->path}"); }
        }
    }

    final readonly class Worker
    {
        /** Создаёт worker с Redis, кодеком определений и настройками дочерних процессов. */
        public function __construct(private RespClient $redis, private Scripts $scripts, private Keyspace $keys, private DefinitionCodec $codec, private array $config, private string $root, private string $runtimeDirectory) {}

        /** Читает готовые запуски из consumer group и обрабатывает их постоянно либо один раз. */
        public function run(bool $once = false): void
        {
            $group = (string) $this->config['group'];
            try { $this->redis->command(['XGROUP', 'CREATE', $this->keys->ready(), $group, '0', 'MKSTREAM']); }
            catch (RedisException $error) { if (!str_contains($error->getMessage(), 'BUSYGROUP')) { throw $error; } }
            $consumer = (gethostname() ?: 'host') . '-' . getmypid() . '-' . bin2hex(random_bytes(3));
            do {
                $reply = $this->redis->command(['XREADGROUP', 'GROUP', $group, $consumer, 'COUNT', 1, 'BLOCK', (int) $this->config['block_milliseconds'], 'STREAMS', $this->keys->ready(), '>'], ((int) $this->config['block_milliseconds'] / 1000) + 2);
                $message = $this->message($reply);
                if ($message !== null) { $this->process($message[0], $message[1], $group, $consumer); }
            } while (!$once);
        }

        /** @return array{string,array<string,string>}|null Извлекает id и поля первого сообщения из ответа XREADGROUP. */
        private function message(mixed $reply): ?array
        {
            if (!is_array($reply) || !isset($reply[0][1][0][0], $reply[0][1][0][1]) || !is_array($reply[0][1][0][1])) { return null; }
            return [(string) $reply[0][1][0][0], map($reply[0][1][0][1])];
        }

        /**
         * Выполняет все шаги одного запуска, обновляя состояние и освобождая либо блокируя джобу.
         *
         * @param array<string,string> $message
         */
        private function process(string $messageId, array $message, string $group, string $consumer): void
        {
            $runId = $message['run_id'] ?? ''; $jobName = $message['job'] ?? '';
            try {
                $run = map($this->redis->command(['HGETALL', $this->keys->run($runId)]));
                if ($run === [] || $this->redis->command(['GET', $this->keys->active($jobName)]) !== $runId) {
                    $this->acknowledge($group, $messageId); return;
                }
                $job = $this->codec->decode($run['definition']); $now = (int) floor(microtime(true) * 1000);
                $started = $this->scripts->run('start', [$this->keys->active($jobName), $this->keys->run($runId), $this->keys->events($runId)], [$runId, $run['started_at'] !== '' ? $run['started_at'] : $now, $consumer]);
                if (!is_array($started) || (int) ($started[0] ?? 0) !== 1) {
                    if (($started[1] ?? '') === 'cancelling') { $this->finishCancellation($runId, $jobName, $group); }
                    else { $this->acknowledge($group, $messageId); }
                    return;
                }
                foreach ($job->tasks as $index => $task) {
                    if ($this->cancellationRequested($runId)) { $this->finishCancellation($runId, $jobName, $group); return; }
                    $now = (int) floor(microtime(true) * 1000);
                    $this->redis->command(hset($this->keys->run($runId), ['current_task' => $task->name, 'current_task_id' => $task->id, 'current_task_index' => $index, 'task_progress' => 0, 'progress_message' => '', 'updated_at' => $now, 'heartbeat_at' => $now]));
                    $execution = $this->subprocess($runId, $index);
                    if ($execution['cancelled'] || $this->cancellationRequested($runId)) { $this->finishCancellation($runId, $jobName, $group); return; }
                    if ($execution['exit'] !== 0) {
                        $error = (string) ($this->redis->command(['HGET', $this->keys->run($runId), 'error']) ?? "Task process exited with code {$execution['exit']}");
                        $blocked = $this->scripts->run('block', [$this->keys->active($jobName), $this->keys->run($runId), $this->keys->events($runId)], [$runId, (int) floor(microtime(true) * 1000), $error]);
                        if (is_array($blocked) && ($blocked[1] ?? '') === 'cancelling') { $this->finishCancellation($runId, $jobName, $group); return; }
                        $this->acknowledge($group, $messageId); return;
                    }
                }
                $finished = $this->scripts->run('finish', [$this->keys->active($jobName), $this->keys->waiting($jobName), $this->keys->run($runId), $this->keys->ready(), $this->keys->events($runId), $this->keys->cleanup()], [$this->keys->root(), $runId, $jobName, (int) floor(microtime(true) * 1000), 'completed', 'completed', $group]);
                if (is_array($finished) && ($finished[1] ?? '') === 'cancelling') { $this->finishCancellation($runId, $jobName, $group); }
            } catch (\Throwable $error) {
                if ($runId !== '' && $jobName !== '') {
                    if ($this->cancellationRequested($runId)) { $this->finishCancellation($runId, $jobName, $group); }
                    else {
                        $this->scripts->run('block', [$this->keys->active($jobName), $this->keys->run($runId), $this->keys->events($runId)], [$runId, (int) floor(microtime(true) * 1000), get_class($error) . ': ' . $error->getMessage()]);
                        $this->acknowledge($group, $messageId);
                    }
                }
            }
        }

        /** Подтверждает обработанное сообщение consumer group и физически удаляет его из очереди. */
        private function acknowledge(string $group, string $messageId): void
        {
            $this->redis->command(['XACK', $this->keys->ready(), $group, $messageId]);
            $this->redis->command(['XDEL', $this->keys->ready(), $messageId]);
        }

        /** Проверяет в Redis, был ли запрошен останов текущего запуска. */
        private function cancellationRequested(string $runId): bool
        {
            $requestedAt = $this->redis->command(['HGET', $this->keys->run($runId), 'cancel_requested_at']);

            return $requestedAt !== null && $requestedAt !== '';
        }

        /** Завершает отменённый запуск, подтверждает сообщение и активирует ожидающий повтор либо освобождает джобу. */
        private function finishCancellation(string $runId, string $jobName, string $group): void
        {
            $reply = $this->scripts->run('finish', [$this->keys->active($jobName), $this->keys->waiting($jobName), $this->keys->run($runId), $this->keys->ready(), $this->keys->events($runId), $this->keys->cleanup()], [$this->keys->root(), $runId, $jobName, (int) floor(microtime(true) * 1000), 'cancelled', 'cancelled', $group]);
            if (!is_array($reply) || (int) ($reply[0] ?? 0) !== 1) { throw new PipelinerException('Cancelled run no longer owns the job reservation.'); }
        }

        /**
         * Запускает один таск, поддерживает heartbeat и завершает дочерний процесс после запроса отмены.
         *
         * @return array{exit:int,cancelled:bool}
         */
        private function subprocess(string $runId, int $index): array
        {
            $directory = $this->runtimeDirectory . '/' . $runId;
            if (!is_dir($directory) && !mkdir($directory, 0770, true) && !is_dir($directory)) { throw new PipelinerException("Cannot create runtime directory: {$directory}"); }
            $null = PHP_OS_FAMILY === 'Windows' ? 'NUL' : '/dev/null';
            $maxLogBytes = max(0, (int) ($this->config['task_log_max_bytes'] ?? 10 * 1024 * 1024));
            $maxLogArchives = max(0, (int) ($this->config['task_log_max_archives'] ?? 5));
            $liveRotation = PHP_OS_FAMILY !== 'Windows';
            $logs = $liveRotation ? [
                1 => new RotatingTaskLog($directory . "/task-{$index}.out.log", $maxLogBytes, $maxLogArchives),
                2 => new RotatingTaskLog($directory . "/task-{$index}.err.log", $maxLogBytes, $maxLogArchives),
            ] : [];
            $spec = $liveRotation
                ? [0 => ['file', $null, 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']]
                : [0 => ['file', $null, 'r'], 1 => ['file', $directory . "/task-{$index}.out.log", 'a'], 2 => ['file', $directory . "/task-{$index}.err.log", 'a']];
            $process = proc_open([PHP_BINARY, $this->root . '/bin/task-process.php', $runId, (string) $index], $spec, $pipes, $this->root);
            if (!is_resource($process)) {
                foreach ($logs as $log) { $log->close(); }
                throw new PipelinerException('Cannot start task process.');
            }
            $lastHeartbeat = 0; $lastCancellationPoll = 0.0; $cancelObservedAt = null; $terminationSentAt = null; $forceSent = false; $exit = -1;
            $closed = -1;
            try {
                if ($liveRotation) {
                    foreach ([1, 2] as $descriptor) {
                        if (!isset($pipes[$descriptor]) || !is_resource($pipes[$descriptor]) || !stream_set_blocking($pipes[$descriptor], false)) {
                            throw new PipelinerException("Cannot configure task output pipe: {$descriptor}");
                        }
                    }
                }
                do {
                    if ($liveRotation) { $this->drainTaskOutput($pipes, $logs, 4 * 1024 * 1024); }
                    $status = proc_get_status($process);
                    if (!$status['running']) { $exit = (int) $status['exitcode']; break; }
                    $now = time();
                    if ($now - $lastHeartbeat >= (int) $this->config['heartbeat_seconds']) {
                        $ms = (int) floor(microtime(true) * 1000);
                        $this->redis->command(hset($this->keys->run($runId), ['heartbeat_at' => $ms, 'updated_at' => $ms])); $lastHeartbeat = $now;
                    }
                    $preciseNow = microtime(true);
                    if (($preciseNow - $lastCancellationPoll) * 1000 >= max(50, (int) ($this->config['cancel_poll_milliseconds'] ?? 500))) {
                        if ($this->cancellationRequested($runId) && $cancelObservedAt === null) { $cancelObservedAt = $preciseNow; }
                        $lastCancellationPoll = $preciseNow;
                    }
                    if ($cancelObservedAt !== null && $preciseNow - $cancelObservedAt >= max(0, (int) ($this->config['cancel_grace_seconds'] ?? 3))) {
                        if ($terminationSentAt === null) { proc_terminate($process); $terminationSentAt = $preciseNow; }
                        elseif (!$forceSent && $preciseNow - $terminationSentAt >= 1.0) { proc_terminate($process, 9); $forceSent = true; }
                    }
                    usleep(100000);
                } while (true);
                if ($liveRotation) { $this->drainTaskOutput($pipes, $logs, PHP_INT_MAX); }
            } catch (\Throwable $error) {
                $status = proc_get_status($process);
                if ($status['running']) { proc_terminate($process, 9); }
                throw $error;
            } finally {
                foreach ($pipes as $pipe) { if (is_resource($pipe)) { fclose($pipe); } }
                foreach ($logs as $log) { $log->close(); }
                $closed = proc_close($process);
            }
            return ['exit' => $exit >= 0 ? $exit : $closed, 'cancelled' => $cancelObservedAt !== null];
        }

        /**
         * Переносит доступный вывод неблокирующих stdout/stderr pipe в независимые ротируемые логи.
         *
         * @param array<int,mixed> $pipes
         * @param array<int,RotatingTaskLog> $logs
         */
        private function drainTaskOutput(array $pipes, array $logs, int $maxBytesPerStream): void
        {
            foreach ([1, 2] as $descriptor) {
                $pipe = $pipes[$descriptor] ?? null; $remaining = $maxBytesPerStream;
                if (!is_resource($pipe) || !isset($logs[$descriptor])) { continue; }
                while ($remaining > 0) {
                    $chunk = fread($pipe, min(65536, $remaining));
                    if ($chunk === false) { throw new PipelinerException("Cannot read task output pipe: {$descriptor}"); }
                    if ($chunk === '') { break; }
                    $logs[$descriptor]->write($chunk);
                    $remaining -= strlen($chunk);
                }
            }
        }
    }
}

namespace Pipeliner\Recovery {
    use Pipeliner\Exception\PipelinerException;
    use Pipeliner\Monitor\Monitor;
    use Pipeliner\Redis\Keyspace;
    use Pipeliner\Redis\Scripts;

    final readonly class Recovery
    {
        /** Создаёт сервис ручного разрешения blocked и stale-запусков. */
        public function __construct(private Scripts $scripts, private Keyspace $keys, private Monitor $monitor, private string $group, private int $staleAfterSeconds) {}

        /** Полностью повторяет активный blocked/stale-запуск, сохраняя резервирование джобы. */
        public function retry(string $runId): void
        {
            $run = $this->monitor->run($runId); $data = $run->data;
            if (!in_array($run->effectiveStatus, ['blocked', 'stale'], true)) { throw new PipelinerException('Only blocked or stale runs can be retried.'); }
            $reply = $this->scripts->run('retry', [$this->keys->active($data['job']), $this->keys->run($runId), $this->keys->results($runId), $this->keys->ready(), $this->keys->events($runId)], [$runId, (int) floor(microtime(true) * 1000), (int) floor(microtime(true) * 1000) - $this->staleAfterSeconds * 1000, $this->group, $data['job']]);
            if (!is_array($reply) || (int) $reply[0] !== 1) { throw new PipelinerException('Run cannot be retried: ' . (string) ($reply[1] ?? 'unknown')); }
        }

        /** Помечает blocked/stale-запуск пропущенным и активирует следующий либо освобождает джобу. */
        public function skip(string $runId): void
        {
            $run = $this->monitor->run($runId); $data = $run->data;
            if (!in_array($run->effectiveStatus, ['blocked', 'stale'], true)) { throw new PipelinerException('Only blocked or stale runs can be skipped.'); }
            $reply = $this->scripts->run('finish', [$this->keys->active($data['job']), $this->keys->waiting($data['job']), $this->keys->run($runId), $this->keys->ready(), $this->keys->events($runId), $this->keys->cleanup()], [$this->keys->root(), $runId, $data['job'], (int) floor(microtime(true) * 1000), 'failed', 'skipped', $this->group]);
            if (!is_array($reply) || (int) $reply[0] !== 1) { throw new PipelinerException('Run no longer owns the job reservation.'); }
        }
    }
}

namespace Pipeliner\Maintenance {
    use Pipeliner\Exception\PipelinerException;
    use Pipeliner\Redis\Keyspace;
    use Pipeliner\Redis\RespClient;
    use Pipeliner\Redis\Scripts;
    use function Pipeliner\Redis\map;

    final readonly class CleanupReport
    {
        /** Создаёт итоговый отчёт cron-очистки Redis. */
        public function __construct(
            public string $status,
            public int $cutoffAt,
            public int $dueRuns,
            public int $examinedRuns,
            public int $deletedRuns,
            public int $skippedRuns,
            public int $legacyIndexedRuns,
            public int $legacyHistoryKeys,
            public int $legacyQueueEntries,
            public int $runtimeDirectoriesDeleted,
            public int $runtimeDirectoriesMissing,
            public int $runtimeDirectoriesFailed,
            public int $runtimePending,
            public string $runtimeLastError,
            public int $durationMilliseconds,
        ) {}

        /** @return array<string,int|string> Возвращает отчёт в форме для JSON и cron-лога. */
        public function toArray(): array
        {
            return [
                'status' => $this->status,
                'cutoff_at' => $this->cutoffAt > 0 ? date(DATE_ATOM, intdiv($this->cutoffAt, 1000)) : '',
                'due_runs' => $this->dueRuns,
                'examined_runs' => $this->examinedRuns,
                'deleted_runs' => $this->deletedRuns,
                'skipped_runs' => $this->skippedRuns,
                'legacy_indexed_runs' => $this->legacyIndexedRuns,
                'legacy_history_keys' => $this->legacyHistoryKeys,
                'legacy_queue_entries' => $this->legacyQueueEntries,
                'runtime_directories_deleted' => $this->runtimeDirectoriesDeleted,
                'runtime_directories_missing' => $this->runtimeDirectoriesMissing,
                'runtime_directories_failed' => $this->runtimeDirectoriesFailed,
                'runtime_pending' => $this->runtimePending,
                'runtime_last_error' => $this->runtimeLastError,
                'duration_ms' => $this->durationMilliseconds,
            ];
        }
    }

    final readonly class Cleanup
    {
        /** @param array<string,mixed> $config Создаёт сервис ограниченной очистки Redis и runtime-каталогов. */
        public function __construct(private RespClient $redis, private Scripts $scripts, private Keyspace $keys, private array $config, private string $group, private string $runtimeDirectory) {}

        /** Выполняет dry-run или удаляет терминальные запуски, срок технического хранения которых истёк. */
        public function run(bool $dryRun = false, bool $legacy = false, ?int $delayHours = null, ?int $batchSize = null, ?int $maxRuns = null): CleanupReport
        {
            $startedAt = microtime(true);
            $delayHours ??= (int) $this->config['delay_hours'];
            $batchSize ??= (int) $this->config['batch_size'];
            $maxRuns ??= (int) $this->config['max_runs'];
            if ($delayHours < 0) { throw new PipelinerException('Cleanup delay must not be negative.'); }
            if ($batchSize < 1 || $maxRuns < 1) { throw new PipelinerException('Cleanup batch and max runs must be positive.'); }

            $token = bin2hex(random_bytes(16));
            $lock = $this->redis->command(['SET', $this->keys->cleanupLock(), $token, 'NX', 'EX', max(60, (int) $this->config['lock_seconds'])]);
            if ($lock !== 'OK') {
                return new CleanupReport('skipped_locked', 0, 0, 0, 0, 0, 0, 0, 0, 0, 0, 0, (int) $this->redis->command(['ZCARD', $this->keys->runtimeCleanup()]), '', (int) round((microtime(true) - $startedAt) * 1000));
            }

            try {
                $legacyStats = $legacy ? $this->legacy($dryRun, $batchSize) : ['indexed' => 0, 'history' => 0, 'queue' => 0];
                $runtimeStats = $this->cleanupPendingRuntime($dryRun, $maxRuns);
                $cutoff = (int) floor(microtime(true) * 1000) - $delayHours * 3_600_000;
                $dueRuns = (int) $this->redis->command(['ZCOUNT', $this->keys->cleanup(), '-inf', $cutoff]);
                $candidates = $this->redis->command(['ZRANGE', $this->keys->cleanup(), '-inf', $cutoff, 'BYSCORE', 'LIMIT', 0, $maxRuns]);
                if (!is_array($candidates)) { throw new PipelinerException('Invalid cleanup index response.'); }
                if ($dryRun) {
                    return new CleanupReport('dry_run', $cutoff, $dueRuns, count($candidates), 0, 0, $legacyStats['indexed'], $legacyStats['history'], $legacyStats['queue'], 0, 0, 0, $runtimeStats['pending'], '', (int) round((microtime(true) - $startedAt) * 1000));
                }

                $deleted = 0; $skipped = 0; $examined = 0;
                foreach (array_chunk($candidates, $batchSize) as $batch) {
                    foreach ($batch as $candidate) {
                        $runId = (string) $candidate; $examined++;
                        $jobName = $this->redis->command(['HGET', $this->keys->run($runId), 'job']);
                        $jobName = is_string($jobName) && $jobName !== '' ? $jobName : '__missing.job';
                        $reply = $this->scripts->run('cleanup_run', [
                            $this->keys->active($jobName),
                            $this->keys->waiting($jobName),
                            $this->keys->run($runId),
                            $this->keys->results($runId),
                            $this->keys->events($runId),
                            $this->keys->cleanup(),
                            $this->keys->ready(),
                            $this->keys->legacyHistory($jobName),
                            $this->keys->runtimeCleanup(),
                        ], [$runId, $cutoff, $this->group, $jobName]);
                        if (is_array($reply) && (int) ($reply[0] ?? 0) === 1) {
                            $deleted++;
                            $this->cleanupRuntimeEntry($runId, $runtimeStats);
                        }
                        else { $skipped++; }
                    }
                }

                $runtimeStats['pending'] = (int) $this->redis->command(['ZCARD', $this->keys->runtimeCleanup()]);
                $status = $runtimeStats['failed'] > 0 ? 'completed_with_errors' : 'completed';

                return new CleanupReport($status, $cutoff, $dueRuns, $examined, $deleted, $skipped, $legacyStats['indexed'], $legacyStats['history'], $legacyStats['queue'], $runtimeStats['deleted'], $runtimeStats['missing'], $runtimeStats['failed'], $runtimeStats['pending'], $runtimeStats['last_error'], (int) round((microtime(true) - $startedAt) * 1000));
            } finally {
                $this->scripts->run('cleanup_unlock', [$this->keys->cleanupLock()], [$token]);
            }
        }

        /** @return array{deleted:int,missing:int,failed:int,pending:int,last_error:string} Повторяет незавершённые попытки файловой очистки прошлых cron-запусков. */
        private function cleanupPendingRuntime(bool $dryRun, int $limit): array
        {
            $pending = (int) $this->redis->command(['ZCARD', $this->keys->runtimeCleanup()]);
            $stats = ['deleted' => 0, 'missing' => 0, 'failed' => 0, 'pending' => $pending, 'last_error' => ''];
            if ($dryRun || $pending === 0) { return $stats; }
            $runIds = $this->redis->command(['ZRANGE', $this->keys->runtimeCleanup(), 0, $limit - 1]);
            if (!is_array($runIds)) { throw new PipelinerException('Invalid runtime cleanup queue response.'); }
            foreach ($runIds as $runId) { $this->cleanupRuntimeEntry((string) $runId, $stats); }
            $stats['pending'] = (int) $this->redis->command(['ZCARD', $this->keys->runtimeCleanup()]);

            return $stats;
        }

        /** @param array{deleted:int,missing:int,failed:int,pending:int,last_error:string} $stats Удаляет один runtime-каталог и подтверждает успех в Redis. */
        private function cleanupRuntimeEntry(string $runId, array &$stats): void
        {
            try {
                $result = $this->deleteRuntimeDirectory($runId);
                $stats[$result]++;
                $this->redis->command(['ZREM', $this->keys->runtimeCleanup(), $runId]);
            } catch (\Throwable $error) {
                $stats['failed']++;
                $stats['last_error'] = get_class($error) . ': ' . $error->getMessage();
            }
        }

        /** Удаляет строго var/runs/<run-id> без перехода по символическим ссылкам и сообщает deleted либо missing. */
        private function deleteRuntimeDirectory(string $runId): string
        {
            // Разрешает только внутренний run_id из 32 строчных hex-символов, исключая сегменты пути и traversal.
            if (!preg_match('/^[a-f0-9]{32}$/', $runId)) { throw new PipelinerException("Invalid runtime cleanup run id: {$runId}"); }
            $base = realpath($this->runtimeDirectory);
            if ($base === false || !is_dir($base)) { throw new PipelinerException("Runtime root is unavailable: {$this->runtimeDirectory}"); }
            $target = $base . DIRECTORY_SEPARATOR . $runId;
            if (is_link($target)) {
                if (!@unlink($target)) { throw new PipelinerException("Cannot remove runtime symlink: {$target}"); }

                return 'deleted';
            }
            if (!file_exists($target)) { return 'missing'; }
            if (!is_dir($target)) {
                if (!@unlink($target)) { throw new PipelinerException("Cannot remove runtime file: {$target}"); }

                return 'deleted';
            }
            $resolved = realpath($target);
            if ($resolved === false || !$this->samePath(dirname($resolved), $base)) { throw new PipelinerException("Unsafe runtime cleanup path: {$target}"); }

            $iterator = new \RecursiveIteratorIterator(
                new \RecursiveDirectoryIterator($resolved, \FilesystemIterator::SKIP_DOTS),
                \RecursiveIteratorIterator::CHILD_FIRST,
            );
            foreach ($iterator as $item) {
                $path = $item->getPathname();
                if ($item->isLink() || !$item->isDir()) {
                    if (!@unlink($path)) { throw new PipelinerException("Cannot remove runtime entry: {$path}"); }
                } elseif (!@rmdir($path)) {
                    throw new PipelinerException("Cannot remove runtime directory: {$path}");
                }
            }
            if (!@rmdir($resolved)) { throw new PipelinerException("Cannot remove runtime directory: {$resolved}"); }

            return 'deleted';
        }

        /** Сравнивает канонические пути с учётом нечувствительности Windows к регистру. */
        private function samePath(string $left, string $right): bool
        {
            return PHP_OS_FAMILY === 'Windows' ? strcasecmp($left, $right) === 0 : strcmp($left, $right) === 0;
        }

        /** @return array{indexed:int,history:int,queue:int} Индексирует старые terminal-запуски и удаляет прежние history/queue-записи. */
        private function legacy(bool $dryRun, int $scanCount): array
        {
            $indexed = 0; $history = 0; $queue = 0;
            foreach ($this->scanKeys($this->keys->root() . ':job:*:history', $scanCount) as $key) {
                $history++;
                if (!$dryRun) { $this->redis->command(['UNLINK', $key]); }
            }

            // Совпадает только с базовым Hash запуска из 32 hex-символов, исключая суффиксы :results и :events.
            $runPattern = '/^' . preg_quote($this->keys->root(), '/') . ':run:([a-f0-9]{32})$/';
            foreach ($this->scanKeys($this->keys->root() . ':run:*', $scanCount) as $key) {
                if (!preg_match($runPattern, $key, $matches)) { continue; }
                $fields = $this->redis->command(['HMGET', $key, 'status', 'finished_at', 'updated_at']);
                if (!is_array($fields) || !in_array((string) ($fields[0] ?? ''), ['completed', 'cancelled', 'failed'], true)) { continue; }
                if ($dryRun) { $indexed++; }
                else {
                    $finishedAt = max(0, (int) ($fields[1] ?? 0), (int) ($fields[2] ?? 0));
                    $indexed += (int) $this->redis->command(['ZADD', $this->keys->cleanup(), 'NX', $finishedAt, (string) $matches[1]]);
                }
            }

            $start = '-';
            do {
                $entries = $this->redis->command(['XRANGE', $this->keys->ready(), $start, '+', 'COUNT', $scanCount]);
                if (!is_array($entries) || $entries === []) { break; }
                foreach ($entries as $entry) {
                    if (!is_array($entry) || !isset($entry[0], $entry[1]) || !is_array($entry[1])) { continue; }
                    $messageId = (string) $entry[0]; $start = '(' . $messageId;
                    $message = map($entry[1]); $runId = $message['run_id'] ?? '';
                    $status = $runId === '' ? null : $this->redis->command(['HGET', $this->keys->run($runId), 'status']);
                    if ($status !== null && !in_array((string) $status, ['completed', 'cancelled', 'failed'], true)) { continue; }
                    $queue++;
                    if (!$dryRun) { $this->scripts->run('queue_delete', [$this->keys->ready()], [$this->group, $messageId]); }
                }
            } while (count($entries) === $scanCount);

            return ['indexed' => $indexed, 'history' => $history, 'queue' => $queue];
        }

        /** @return \Generator<int,string> Итерирует ключи Redis через неблокирующий SCAN с заданным шаблоном. */
        private function scanKeys(string $pattern, int $count): \Generator
        {
            $cursor = '0';
            do {
                $reply = $this->redis->command(['SCAN', $cursor, 'MATCH', $pattern, 'COUNT', $count]);
                if (!is_array($reply) || !isset($reply[0], $reply[1]) || !is_array($reply[1])) { throw new PipelinerException('Invalid SCAN response.'); }
                $cursor = (string) $reply[0];
                foreach ($reply[1] as $key) { yield (string) $key; }
            } while ($cursor !== '0');
        }
    }
}

namespace Pipeliner {
    use Pipeliner\Maintenance\Cleanup;
    use Pipeliner\Cancellation\Cancellation;
    use Pipeliner\Definition\DefinitionCodec;
    use Pipeliner\Definition\JobDefinition;
    use Pipeliner\Definition\JobLoader;
    use Pipeliner\Definition\OutputReference;
    use Pipeliner\Definition\TaskDefinition;
    use Pipeliner\Dispatch\Dispatcher;
    use Pipeliner\Exception\JobAlreadyActiveException;
    use Pipeliner\Monitor\Monitor;
    use Pipeliner\Recovery\Recovery;
    use Pipeliner\Redis\Keyspace;
    use Pipeliner\Redis\RespClient;
    use Pipeliner\Redis\Scripts;
    use Pipeliner\Task\TaskExecutor;
    use Pipeliner\Task\TaskLoader;
    use Pipeliner\Worker\Worker;

    final class Application
    {
        private Keyspace $keys;
        /**
         * Собирает корневой объект приложения из проверенной конфигурации.
         *
         * @param array<string,mixed> $config
         */
        private function __construct(private readonly array $config) { $this->keys = new Keyspace((string) $config['redis']['prefix']); }
        /** @param array<string,mixed> $config Создаёт отдельный экземпляр Pipeliner с указанной конфигурацией. */
        public static function fromConfig(array $config): self { return new self($config); }
        /** Создаёт новое независимое соединение с Redis. */
        public function redis(): RespClient { return new RespClient($this->config['redis']); }
        /** Создаёт сервис постановки и явного отложенного запуска джоб. */
        public function dispatcher(): Dispatcher { $r = $this->redis(); return new Dispatcher(new JobLoader($this->config['paths']['jobs']), new DefinitionCodec(), $r, new Scripts($r), $this->keys); }
        /** Создаёт сервис чтения состояния джоб и запусков. */
        public function monitor(): Monitor { return new Monitor($this->redis(), $this->keys, (int) $this->config['worker']['stale_after_seconds']); }
        /** Создаёт сервис остановки queued/running-запусков с подтверждением со стороны worker. */
        public function cancellation(): Cancellation { $r = $this->redis(); return new Cancellation(new Scripts($r), $this->keys, new Monitor($r, $this->keys, (int) $this->config['worker']['stale_after_seconds']), (string) $this->config['worker']['group']); }
        /** Создаёт worker для чтения Redis Stream и управления тасками. */
        public function worker(): Worker { $r = $this->redis(); return new Worker($r, new Scripts($r), $this->keys, new DefinitionCodec(), $this->config['worker'], PIPELINER_ROOT, $this->config['paths']['runtime']); }
        /** Создаёт исполнитель одного таска для внутреннего дочернего процесса. */
        public function taskExecutor(): TaskExecutor { return new TaskExecutor($this->redis(), $this->keys, new DefinitionCodec(), $this->config['paths']['runtime']); }
        /** Создаёт сервис явного retry/skip для blocked и stale-запусков. */
        public function recovery(): Recovery { $r = $this->redis(); return new Recovery(new Scripts($r), $this->keys, new Monitor($r, $this->keys, (int) $this->config['worker']['stale_after_seconds']), (string) $this->config['worker']['group'], (int) $this->config['worker']['stale_after_seconds']); }
        /** Создаёт сервис cron-очистки терминальных запусков без постоянного хранения истории. */
        public function cleanup(): Cleanup
        {
            $defaults = ['delay_hours' => 24, 'batch_size' => 200, 'max_runs' => 2000, 'lock_seconds' => 3600];
            $cleanupConfig = array_replace($defaults, is_array($this->config['cleanup'] ?? null) ? $this->config['cleanup'] : []);
            $r = $this->redis();

            return new Cleanup($r, new Scripts($r), $this->keys, $cleanupConfig, (string) $this->config['worker']['group'], (string) $this->config['paths']['runtime']);
        }
    }

    /** Возвращает единый лениво созданный экземпляр Pipeliner для текущего PHP-процесса. */
    function pipeliner(): Application
    {
        static $instance;
        return $instance ??= Application::fromConfig(require PIPELINER_ROOT . '/config/pipeliner.php');
    }

    /**
     * Создаёт описание job-файла, а при прямом CLI-запуске сразу ставит его в Redis.
     *
     * @param list<TaskDefinition> $tasks
     */
    function job(string $file, array $tasks): JobDefinition
    {
        $job = JobDefinition::fromFile($file, $tasks);
        $script = $_SERVER['SCRIPT_FILENAME'] ?? '';
        if ($script === '' || realpath($script) !== realpath($file)) { return $job; }
        try { fwrite(STDOUT, pipeliner()->dispatcher()->dispatchDefinition($job) . PHP_EOL); exit(0); }
        catch (JobAlreadyActiveException $error) { fwrite(STDERR, "Job '{$error->jobName}' is already active (run {$error->activeRunId}, status {$error->activeStatus})." . PHP_EOL); exit(2); }
        catch (\Throwable $error) { fwrite(STDERR, $error->getMessage() . PHP_EOL); exit(1); }
    }

    /**
     * Создаёт декларативный шаг джобы с именем *.task и входными параметрами.
     *
     * @param array<string,mixed> $input
     */
    function task(string $name, array $input = [], ?string $id = null): TaskDefinition { return new TaskDefinition($name, $id ?? substr($name, 0, -5), $input); }
    /** Создаёт ссылку на результат предыдущего шага для последующего разрешения worker'ом. */
    function result(string $path): OutputReference { return new OutputReference($path); }
}
