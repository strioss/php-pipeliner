#!/usr/bin/env bash

set -Eeuo pipefail
umask 027

# Установщик рассчитан на Ubuntu/Debian с systemd. Значения можно переопределить
# переменными окружения перед запуском, не изменяя сам файл.
SOURCE_DIR="$(cd -- "$(dirname -- "${BASH_SOURCE[0]}")" && pwd -P)"
INSTALL_DIR="${PIPELINER_INSTALL_DIR:-/opt/php-pipeliner}"
SERVICE_USER="${PIPELINER_SERVICE_USER:-pipeliner}"
SERVICE_GROUP="${PIPELINER_SERVICE_GROUP:-pipeliner}"
ENV_DIR="${PIPELINER_ENV_DIR:-/etc/php-pipeliner}"
ENV_FILE="${ENV_DIR}/worker.env"
SERVICE_FILE="/etc/systemd/system/php-pipeliner.service"
CRON_FILE="/etc/cron.d/php-pipeliner-cleanup"
SERVICE_NAME="php-pipeliner.service"
REDIS_SERVICE_NAME="redis-server.service"
INSTALL_MARKER="${INSTALL_DIR}/.php-pipeliner-installation"

# Печатает информационное сообщение установщика.
log() {
    printf '[php-pipeliner] %s\n' "$*"
}

# Печатает ошибку в stderr и завершает установку с ненулевым кодом.
fail() {
    printf '[php-pipeliner] ОШИБКА: %s\n' "$*" >&2
    exit 1
}

# Проверяет наличие обязательной системной команды.
require_command() {
    local command_name="$1"
    local package_hint="$2"

    command -v "$command_name" >/dev/null 2>&1 \
        || fail "Не найдена команда ${command_name}. Установите пакет: ${package_hint}."
}

# Проверяет, что установщик действительно запущен с правами root.
if [[ "${EUID}" -ne 0 ]]; then
    fail "Установщик должен быть запущен от root: sudo ./install.sh"
fi

# Разрешены только обычные безопасные имена Linux-пользователей: строчная буква
# или подчёркивание в начале, затем строчные буквы, цифры, _ и -, в конце возможен $.
if [[ ! "$SERVICE_USER" =~ ^[a-z_][a-z0-9_-]*[$]?$ ]]; then
    fail "Недопустимое имя сервисного пользователя: ${SERVICE_USER}"
fi

# Для имени Linux-группы применяется тот же ограниченный набор символов.
if [[ ! "$SERVICE_GROUP" =~ ^[a-z_][a-z0-9_-]*[$]?$ ]]; then
    fail "Недопустимое имя сервисной группы: ${SERVICE_GROUP}"
fi

[[ "$INSTALL_DIR" == /* ]] || fail "PIPELINER_INSTALL_DIR должен быть абсолютным путём."
[[ "$ENV_DIR" == /* ]] || fail "PIPELINER_ENV_DIR должен быть абсолютным путём."
# Пробельные символы в системных путях запрещены, потому что эти пути без кавычек
# записываются в systemd EnvironmentFile и системную cron-строку.
if [[ "$INSTALL_DIR" =~ [[:space:]] ]]; then
    fail "PIPELINER_INSTALL_DIR не должен содержать пробельные символы."
fi
if [[ "$ENV_DIR" =~ [[:space:]] ]]; then
    fail "PIPELINER_ENV_DIR не должен содержать пробельные символы."
fi

require_command php 'php8.3-cli или более новую совместимую версию PHP CLI'

# PHP_VERSION_ID должен содержать только цифры, чтобы сравнение версии не могло
# интерпретировать неожиданный вывод PHP как арифметическое выражение shell.
PHP_VERSION_ID="$(php -r 'echo PHP_VERSION_ID;' 2>/dev/null)" \
    || fail "Не удалось запустить PHP CLI."
if [[ ! "$PHP_VERSION_ID" =~ ^[0-9]+$ ]]; then
    fail "PHP вернул некорректный идентификатор версии: ${PHP_VERSION_ID}"
fi
if (( PHP_VERSION_ID < 80300 )); then
    PHP_VERSION="$(php -r 'echo PHP_VERSION;' 2>/dev/null || printf 'неизвестна')"
    fail "Обнаружен PHP ${PHP_VERSION}. Требуется PHP 8.3 или новее. Установите php8.3-cli либо более новую совместимую версию."
fi

PHP_VERSION="$(php -r 'echo PHP_VERSION;')"
PHP_BINARY="$(command -v php)"
php -r 'exit(function_exists("proc_open") ? 0 : 1);' \
    || fail "В PHP ${PHP_VERSION} недоступна функция proc_open(), необходимая для запуска тасков."
php -r 'exit(extension_loaded("zlib") ? 0 : 1);' \
    || fail "В PHP ${PHP_VERSION} недоступно ext-zlib, необходимое для распаковки gzip-ответов sitemap."
log "PHP ${PHP_VERSION}: ${PHP_BINARY}"

require_command redis-server 'redis-server'
require_command redis-cli 'redis-tools'
require_command systemctl 'systemd'
require_command systemd-analyze 'systemd'
require_command getent 'libc-bin'
require_command useradd 'passwd'
require_command groupadd 'passwd'
require_command install 'coreutils'
require_command find 'findutils'
require_command tar 'tar'
require_command runuser 'util-linux'
require_command avifenc 'libavif-bin'

log "Redis: $(redis-server --version)"

if ! systemctl cat "${REDIS_SERVICE_NAME}" >/dev/null 2>&1; then
    fail "Redis установлен, но unit ${REDIS_SERVICE_NAME} не найден. Установите пакет redis-server для systemd."
fi
if ! systemctl cat cron.service >/dev/null 2>&1; then
    fail "Не найден cron.service. Установите пакет cron."
fi

# Повторная установка не должна незаметно прерывать выполняющуюся многочасовую джобу.
if systemctl is-active --quiet "${SERVICE_NAME}" 2>/dev/null; then
    fail "Сервис ${SERVICE_NAME} уже работает. Проверьте активные джобы и остановите сервис перед обновлением."
fi

log "Запуск и включение Redis"
systemctl enable --now "${REDIS_SERVICE_NAME}"
systemctl is-active --quiet "${REDIS_SERVICE_NAME}" \
    || fail "Сервис ${REDIS_SERVICE_NAME} установлен, но не запустился."

SERVICE_GROUP_CREATED=0
SERVICE_USER_CREATED=0
if ! getent group "$SERVICE_GROUP" >/dev/null; then
    log "Создание системной группы ${SERVICE_GROUP}"
    groupadd --system "$SERVICE_GROUP"
    SERVICE_GROUP_CREATED=1
fi

if ! getent passwd "$SERVICE_USER" >/dev/null; then
    log "Создание системного пользователя ${SERVICE_USER}"
    useradd \
        --system \
        --gid "$SERVICE_GROUP" \
        --home-dir "$INSTALL_DIR" \
        --shell /usr/sbin/nologin \
        "$SERVICE_USER"
    SERVICE_USER_CREATED=1
fi

if [[ -e "$INSTALL_DIR" && ! -d "$INSTALL_DIR" ]]; then
    fail "Путь установки существует и не является каталогом: ${INSTALL_DIR}"
fi
install -d -o root -g "$SERVICE_GROUP" -m 0750 "$INSTALL_DIR"

# При запуске не из целевого каталога копируется код проекта без .git и var.
# Существующие файлы обновляются, а рабочие каталоги запущенных ранее джоб сохраняются.
if [[ "$SOURCE_DIR" != "$(cd -- "$INSTALL_DIR" && pwd -P)" ]]; then
    log "Копирование проекта из ${SOURCE_DIR} в ${INSTALL_DIR}"
    tar \
        --exclude='./.git' \
        --exclude='./var' \
        -C "$SOURCE_DIR" \
        -cf - . \
        | tar -C "$INSTALL_DIR" -xf -
fi

[[ -f "$INSTALL_DIR/bootstrap.php" ]] || fail "В каталоге установки отсутствует bootstrap.php."
[[ -f "$INSTALL_DIR/bin/pipeliner.php" ]] || fail "В каталоге установки отсутствует bin/pipeliner.php."
[[ -f "$INSTALL_DIR/uninstall.sh" ]] || fail "В каталоге установки отсутствует uninstall.sh."

# Marker не перезаписывается при обновлении: он хранит, были ли пользователь и группа
# созданы именно первой установкой Pipeliner или существовали в системе заранее.
if [[ ! -f "$INSTALL_MARKER" ]]; then
    cat >"$INSTALL_MARKER" <<EOF
FORMAT=1
SERVICE_USER=${SERVICE_USER}
SERVICE_GROUP=${SERVICE_GROUP}
SERVICE_USER_CREATED=${SERVICE_USER_CREATED}
SERVICE_GROUP_CREATED=${SERVICE_GROUP_CREATED}
EOF
fi

log "Настройка владельцев и прав"
# var/ сохраняется между установками. Нельзя рекурсивно делать его содержимое
# собственностью root: worker должен сохранить доступ к старым логам, временным
# файлам и каталогам запусков, которые могут ожидать retry или cleanup.
find "$INSTALL_DIR" \
    -path "$INSTALL_DIR/var" -prune -o \
    -exec chown -h root:"$SERVICE_GROUP" {} +
find "$INSTALL_DIR" \
    -path "$INSTALL_DIR/var" -prune -o \
    -type d -exec chmod 0750 {} +
find "$INSTALL_DIR" \
    -path "$INSTALL_DIR/var" -prune -o \
    -type f -exec chmod 0640 {} +
chmod 0750 "$INSTALL_DIR/install.sh" "$INSTALL_DIR/uninstall.sh" "$INSTALL_DIR/bin/pipeliner.php"
if [[ -d "$INSTALL_DIR/jobs" ]]; then
    find "$INSTALL_DIR/jobs" -type f -name '*.job.php' -exec chmod 0750 {} +
fi
install -d -o "$SERVICE_USER" -g "$SERVICE_GROUP" -m 0770 "$INSTALL_DIR/var"
install -d -o "$SERVICE_USER" -g "$SERVICE_GROUP" -m 0770 "$INSTALL_DIR/var/runs"

log "Проверка синтаксиса всех PHP-файлов проекта"
# Проверяются в том числе job- и task-файлы. Runtime-каталог исключён: он сохраняется
# между установками и может содержать временные данные уже запущенных ранее джоб.
while IFS= read -r -d '' php_file; do
    php -l "$php_file" >/dev/null \
        || fail "Ошибка синтаксиса PHP-файла: ${php_file}"
done < <(find "$INSTALL_DIR" \
    -path "$INSTALL_DIR/var" -prune -o \
    -type f -name '*.php' -print0)

log "Проверка синтаксиса shell-скриптов"
bash -n "$INSTALL_DIR/install.sh" "$INSTALL_DIR/uninstall.sh"

install -d -o root -g "$SERVICE_GROUP" -m 0750 "$ENV_DIR"
if [[ ! -e "$ENV_FILE" ]]; then
    log "Создание ${ENV_FILE}"
    install -o root -g "$SERVICE_GROUP" -m 0640 /dev/null "$ENV_FILE"
    cat >"$ENV_FILE" <<EOF
PIPELINER_REDIS_SOCKET=
PIPELINER_REDIS_HOST=127.0.0.1
PIPELINER_REDIS_PORT=6379
PIPELINER_REDIS_DATABASE=0
PIPELINER_REDIS_PREFIX=pipeliner
PIPELINER_JOBS_DIRECTORY=${INSTALL_DIR}/jobs
PIPELINER_HEARTBEAT_SECONDS=10
PIPELINER_STALE_AFTER_SECONDS=60
PIPELINER_CANCEL_POLL_MS=500
PIPELINER_CANCEL_GRACE_SECONDS=3
PIPELINER_TASK_LOG_MAX_BYTES=10485760
PIPELINER_TASK_LOG_MAX_ARCHIVES=5
PIPELINER_CLEANUP_DELAY_HOURS=24
PIPELINER_CLEANUP_BATCH_SIZE=200
PIPELINER_CLEANUP_MAX_RUNS=2000
PIPELINER_CLEANUP_LOCK_SECONDS=3600
EOF
else
    log "Существующий ${ENV_FILE} сохранён без изменений"
    chown root:"$SERVICE_GROUP" "$ENV_FILE"
    chmod 0640 "$ENV_FILE"
fi

log "Проверка доступа сервисного пользователя к Redis"
if ! runuser -u "$SERVICE_USER" -g "$SERVICE_GROUP" -- \
    bash -c 'set -a; . "$1"; set +a; exec "$2" ping' \
    bash "$ENV_FILE" "$INSTALL_DIR/bin/pipeliner.php"; then
    fail "Pipeliner не может подключиться к Redis с настройками ${ENV_FILE}. Проверьте TCP/socket, ACL, пароль и права пользователя ${SERVICE_USER}."
fi

log "Создание systemd-сервиса ${SERVICE_NAME}"
cat >"$SERVICE_FILE" <<EOF
[Unit]
Description=PHP Pipeliner Worker
Documentation=file:${INSTALL_DIR}/README.md
Wants=network-online.target
After=network-online.target ${REDIS_SERVICE_NAME}
StartLimitIntervalSec=300
StartLimitBurst=20

[Service]
Type=simple
User=${SERVICE_USER}
Group=${SERVICE_GROUP}
WorkingDirectory=${INSTALL_DIR}
EnvironmentFile=${ENV_FILE}
ExecStart=${INSTALL_DIR}/bin/pipeliner.php worker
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
EOF
chown root:root "$SERVICE_FILE"
chmod 0644 "$SERVICE_FILE"

log "Создание ежедневной cron-очистки"
cat >"$CRON_FILE" <<EOF
SHELL=/bin/bash
PATH=/usr/local/sbin:/usr/local/bin:/usr/sbin:/usr/bin:/sbin:/bin

17 3 * * * ${SERVICE_USER} set -a; . ${ENV_FILE}; set +a; ${INSTALL_DIR}/bin/pipeliner.php cleanup >> ${INSTALL_DIR}/var/cleanup.log 2>&1
EOF
chown root:root "$CRON_FILE"
chmod 0644 "$CRON_FILE"

systemd-analyze verify "$SERVICE_FILE"
systemctl daemon-reload
systemctl enable --now cron.service
systemctl enable --now "$SERVICE_NAME"

if ! systemctl is-active --quiet "$SERVICE_NAME"; then
    systemctl status "$SERVICE_NAME" --no-pager || true
    fail "Сервис ${SERVICE_NAME} не запустился. Проверьте journalctl -u ${SERVICE_NAME}."
fi

log "Установка завершена"
log "Проект: ${INSTALL_DIR}"
log "Конфигурация: ${ENV_FILE}"
log "Сервис: systemctl status ${SERVICE_NAME}"
log "Логи: journalctl -u ${SERVICE_NAME} -f"

log "Документация: https://github.com/strioss/php-pipeliner"
