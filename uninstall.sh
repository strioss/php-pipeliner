#!/usr/bin/env bash

set -Eeuo pipefail
umask 027

# Значения совпадают с install.sh и могут быть переопределены теми же переменными окружения.
INSTALL_DIR="${PIPELINER_INSTALL_DIR:-/opt/php-pipeliner}"
SERVICE_USER="${PIPELINER_SERVICE_USER:-pipeliner}"
SERVICE_GROUP="${PIPELINER_SERVICE_GROUP:-pipeliner}"
ENV_DIR="${PIPELINER_ENV_DIR:-/etc/php-pipeliner}"
ENV_FILE="${ENV_DIR}/worker.env"
SERVICE_FILE="/etc/systemd/system/php-pipeliner.service"
CRON_FILE="/etc/cron.d/php-pipeliner-cleanup"
SERVICE_NAME="php-pipeliner.service"
INSTALL_MARKER="${INSTALL_DIR}/.php-pipeliner-installation"

DRY_RUN=0
KEEP_REDIS=0
ACCOUNT_MODE='auto'
FORCE=0
TEMP_FILE=''

log() { printf '[php-pipeliner uninstall] %s\n' "$*"; }
warn() { printf '[php-pipeliner uninstall] ПРЕДУПРЕЖДЕНИЕ: %s\n' "$*" >&2; }
fail() { printf '[php-pipeliner uninstall] ОШИБКА: %s\n' "$*" >&2; exit 1; }

usage() {
    cat <<'EOF'
Использование: sudo ./uninstall.sh [опции]

Опции:
  --dry-run                 Показать план без удаления и остановки процессов.
  --keep-redis              Не удалять Redis-ключи текущего Pipeliner prefix/database.
  --keep-service-account    Сохранить сервисного пользователя и группу.
  --remove-service-account  Удалить пользователя и группу даже без marker их создания.
  --force                   Разрешить удаление INSTALL_DIR без marker/сигнатуры Pipeliner.
  -h, --help                Показать эту справку.

По умолчанию удаляются service, cron, Redis-ключи Pipeliner, конфигурация и INSTALL_DIR.
Сервисная учётная запись удаляется автоматически только тогда, когда install.sh отметил,
что создал её сам.
EOF
}

run() {
    if (( DRY_RUN )); then
        printf '[php-pipeliner uninstall] [dry-run]'
        printf ' %q' "$@"
        printf '\n'
        return 0
    fi

    "$@"
}

cleanup() {
    if [[ -n "$TEMP_FILE" && -e "$TEMP_FILE" ]]; then
        rm -f -- "$TEMP_FILE"
    fi
}
trap cleanup EXIT

while (( $# > 0 )); do
    case "$1" in
        --dry-run) DRY_RUN=1 ;;
        --keep-redis) KEEP_REDIS=1 ;;
        --keep-service-account) ACCOUNT_MODE='keep' ;;
        --remove-service-account) ACCOUNT_MODE='remove' ;;
        --force) FORCE=1 ;;
        -h|--help) usage; exit 0 ;;
        *) fail "Неизвестная опция: $1" ;;
    esac
    shift
done

if [[ "${EUID}" -ne 0 ]]; then
    fail "Удаление должно быть запущено от root: sudo ./uninstall.sh"
fi

command -v realpath >/dev/null 2>&1 || fail "Не найдена обязательная команда: realpath"

# Нормализация убирает завершающие / и компоненты .. до любых рекурсивных операций.
INSTALL_DIR="$(realpath -m -- "$INSTALL_DIR")"
ENV_DIR="$(realpath -m -- "$ENV_DIR")"
ENV_FILE="${ENV_DIR}/worker.env"
INSTALL_MARKER="${INSTALL_DIR}/.php-pipeliner-installation"

[[ "$INSTALL_DIR" == /* ]] || fail "PIPELINER_INSTALL_DIR должен быть абсолютным путём."
[[ "$ENV_DIR" == /* ]] || fail "PIPELINER_ENV_DIR должен быть абсолютным путём."
if [[ "$INSTALL_DIR" =~ [[:space:]] || "$ENV_DIR" =~ [[:space:]] ]]; then
    fail "Системные пути Pipeliner не должны содержать пробельные символы."
fi

# Эти системные корни никогда не могут быть целью рекурсивного удаления даже с --force.
case "$INSTALL_DIR" in
    /|/bin|/boot|/dev|/etc|/home|/lib|/lib32|/lib64|/media|/mnt|/opt|/proc|/root|/run|/sbin|/srv|/sys|/tmp|/usr|/var)
        fail "Отказ от опасного значения PIPELINER_INSTALL_DIR: ${INSTALL_DIR}"
        ;;
esac
case "$ENV_DIR" in
    /|/bin|/boot|/dev|/etc|/home|/lib|/lib32|/lib64|/media|/mnt|/opt|/proc|/root|/run|/sbin|/srv|/sys|/tmp|/usr|/var)
        fail "Отказ от опасного значения PIPELINER_ENV_DIR: ${ENV_DIR}"
        ;;
esac

for command_name in systemctl pgrep tr getent rm rmdir; do
    command -v "$command_name" >/dev/null 2>&1 || fail "Не найдена обязательная команда: ${command_name}"
done
if (( ! KEEP_REDIS )); then
    for command_name in redis-cli php mktemp wc; do
        command -v "$command_name" >/dev/null 2>&1 || fail "Не найдена обязательная команда: ${command_name}"
    done
fi

# Marker читается до удаления INSTALL_DIR. Он определяет, можно ли автоматически
# удалить сервисную учётную запись, не затронув заранее существовавшего пользователя.
MARKER_USER_CREATED=0
MARKER_GROUP_CREATED=0
MARKER_SERVICE_USER=''
MARKER_SERVICE_GROUP=''
if [[ -f "$INSTALL_MARKER" ]]; then
    while IFS='=' read -r key value; do
        case "$key" in
            SERVICE_USER_CREATED) [[ "$value" =~ ^[01]$ ]] && MARKER_USER_CREATED="$value" ;;
            SERVICE_GROUP_CREATED) [[ "$value" =~ ^[01]$ ]] && MARKER_GROUP_CREATED="$value" ;;
            SERVICE_USER) MARKER_SERVICE_USER="$value" ;;
            SERVICE_GROUP) MARKER_SERVICE_GROUP="$value" ;;
        esac
    done <"$INSTALL_MARKER"
fi

log "Отключение cron-запуска cleanup"
run rm -f -- "$CRON_FILE"

log "Остановка systemd service и всех его дочерних task/avifenc-процессов"
if systemctl cat "$SERVICE_NAME" >/dev/null 2>&1 || [[ -f "$SERVICE_FILE" ]]; then
    if (( DRY_RUN )); then
        run systemctl stop "$SERVICE_NAME"
        run systemctl disable "$SERVICE_NAME"
    else
        systemctl stop "$SERVICE_NAME" || warn "systemctl stop ${SERVICE_NAME} завершился с ошибкой."
        if systemctl is-active --quiet "$SERVICE_NAME"; then
            warn "Service не остановился штатно; отправляется SIGKILL всему control group."
            systemctl kill --kill-who=all --signal=KILL "$SERVICE_NAME" || true
            systemctl stop "$SERVICE_NAME" || true
        fi
        systemctl is-active --quiet "$SERVICE_NAME" \
            && fail "Service ${SERVICE_NAME} остаётся активным; удаление остановлено."
        systemctl disable "$SERVICE_NAME" >/dev/null 2>&1 \
            || warn "Не удалось отключить автозапуск ${SERVICE_NAME}; unit может быть уже отключён."
    fi
else
    log "Systemd unit уже отсутствует."
fi

# Systemd с KillMode=control-group закрывает штатный worker и его детей. Дополнительно
# находятся worker/cleanup/task-process, запущенные вручную из INSTALL_DIR, и завершаются их деревья.
ROOT_PIDS=()
for proc_dir in /proc/[0-9]*; do
    [[ -r "${proc_dir}/cmdline" ]] || continue
    pid="${proc_dir##*/}"
    command_line="$(tr '\0' ' ' <"${proc_dir}/cmdline" 2>/dev/null || true)"
    case "$command_line" in
        *"${INSTALL_DIR}/bin/pipeliner.php worker"*|*"${INSTALL_DIR}/bin/pipeliner.php cleanup"*|*"${INSTALL_DIR}/bin/task-process.php "*)
            ROOT_PIDS+=("$pid")
            ;;
    esac
done

ALL_PIDS=()
collect_process_tree() {
    local parent_pid="$1" child_pid
    ALL_PIDS+=("$parent_pid")
    while IFS= read -r child_pid; do
        [[ -n "$child_pid" ]] && collect_process_tree "$child_pid"
    done < <(pgrep -P "$parent_pid" 2>/dev/null || true)
}
for pid in "${ROOT_PIDS[@]}"; do collect_process_tree "$pid"; done

if (( ${#ALL_PIDS[@]} > 0 )); then
    log "Найдены вручную запущенные процессы Pipeliner: ${ALL_PIDS[*]}"
    for (( index=${#ALL_PIDS[@]}-1; index>=0; index-- )); do
        pid="${ALL_PIDS[$index]}"
        if kill -0 "$pid" 2>/dev/null; then
            run kill -TERM "$pid" || true
        fi
    done
    if (( ! DRY_RUN )); then
        sleep 3
        for (( index=${#ALL_PIDS[@]}-1; index>=0; index-- )); do
            pid="${ALL_PIDS[$index]}"
            kill -0 "$pid" 2>/dev/null && kill -KILL "$pid" 2>/dev/null || true
        done
    fi
fi

if (( ! KEEP_REDIS )); then
    log "Удаление Redis-ключей Pipeliner"

    # Значения по умолчанию совпадают с config/pipeliner.php; существующий worker.env
    # переопределяет их до удаления конфигурации.
    PIPELINER_REDIS_SOCKET=''
    PIPELINER_REDIS_HOST='127.0.0.1'
    PIPELINER_REDIS_PORT='6379'
    PIPELINER_REDIS_DATABASE='0'
    PIPELINER_REDIS_PREFIX='pipeliner'
    PIPELINER_REDIS_USERNAME=''
    PIPELINER_REDIS_PASSWORD=''
    PIPELINER_REDIS_TLS='0'
    if [[ -f "$ENV_FILE" ]]; then
        set -a
        # shellcheck disable=SC1090
        . "$ENV_FILE"
        set +a
    else
        warn "${ENV_FILE} отсутствует; используются Redis-настройки по умолчанию."
    fi

    [[ "$PIPELINER_REDIS_PORT" =~ ^[0-9]+$ ]] || fail "Некорректный PIPELINER_REDIS_PORT."
    [[ "$PIPELINER_REDIS_DATABASE" =~ ^[0-9]+$ ]] || fail "Некорректный PIPELINER_REDIS_DATABASE."
    SAFE_PREFIX="$(php -r '$p = preg_replace("/[^a-zA-Z0-9_-]/", "_", $argv[1]); echo $p ?: "pipeliner";' -- "$PIPELINER_REDIS_PREFIX")"
    REDIS_PATTERN="{${SAFE_PREFIX}}:*"
    REDIS_ARGS=(--raw -n "$PIPELINER_REDIS_DATABASE")
    if [[ -n "$PIPELINER_REDIS_SOCKET" ]]; then
        REDIS_ARGS+=(-s "$PIPELINER_REDIS_SOCKET")
    else
        REDIS_ARGS+=(-h "$PIPELINER_REDIS_HOST" -p "$PIPELINER_REDIS_PORT")
        case "${PIPELINER_REDIS_TLS,,}" in 1|true|yes|on) REDIS_ARGS+=(--tls) ;; esac
    fi
    [[ -n "$PIPELINER_REDIS_USERNAME" ]] && REDIS_ARGS+=(--user "$PIPELINER_REDIS_USERNAME")
    if [[ -n "$PIPELINER_REDIS_PASSWORD" ]]; then
        export REDISCLI_AUTH="$PIPELINER_REDIS_PASSWORD"
    fi

    redis-cli "${REDIS_ARGS[@]}" PING >/dev/null \
        || fail "Redis недоступен. Исправьте подключение или повторите с --keep-redis."
    TEMP_FILE="$(mktemp)"
    redis-cli "${REDIS_ARGS[@]}" --scan --pattern "$REDIS_PATTERN" >"$TEMP_FILE" \
        || fail "Не удалось получить список Redis-ключей ${REDIS_PATTERN}."
    REDIS_KEY_COUNT="$(wc -l <"$TEMP_FILE")"

    if (( DRY_RUN )); then
        log "[dry-run] Будет удалено Redis-ключей: ${REDIS_KEY_COUNT}; pattern: ${REDIS_PATTERN}"
    else
        while IFS= read -r redis_key; do
            [[ -z "$redis_key" ]] && continue
            redis-cli "${REDIS_ARGS[@]}" UNLINK "$redis_key" >/dev/null \
                || fail "Не удалось удалить Redis-ключ: ${redis_key}"
        done <"$TEMP_FILE"
        log "Удалено Redis-ключей: ${REDIS_KEY_COUNT}"
    fi
    unset REDISCLI_AUTH || true
else
    log "Redis-данные сохранены по опции --keep-redis."
fi

log "Удаление systemd unit"
run rm -f -- "$SERVICE_FILE"
run systemctl daemon-reload
if (( ! DRY_RUN )); then systemctl reset-failed "$SERVICE_NAME" >/dev/null 2>&1 || true; fi

if [[ -d "$INSTALL_DIR" ]]; then
    if [[ ! -f "$INSTALL_MARKER"
        && !( -f "$INSTALL_DIR/bootstrap.php" && -f "$INSTALL_DIR/bin/pipeliner.php" )
        && "$FORCE" -ne 1 ]]; then
        fail "${INSTALL_DIR} не имеет marker/сигнатуры Pipeliner; для осознанного удаления используйте --force."
    fi
    log "Удаление кода, runtime и логов: ${INSTALL_DIR}"
    run rm -rf -- "$INSTALL_DIR"
else
    log "Каталог установки уже отсутствует: ${INSTALL_DIR}"
fi

log "Удаление конфигурации"
run rm -f -- "$ENV_FILE"
if [[ -d "$ENV_DIR" ]]; then
    if (( DRY_RUN )); then
        log "[dry-run] Пустой каталог будет удалён: ${ENV_DIR}"
    else
        rmdir -- "$ENV_DIR" 2>/dev/null \
            || warn "${ENV_DIR} не пуст; посторонние файлы сохранены."
    fi
fi

REMOVE_USER=0
REMOVE_GROUP=0
case "$ACCOUNT_MODE" in
    keep) ;;
    remove) REMOVE_USER=1; REMOVE_GROUP=1 ;;
    auto)
        if [[ "$MARKER_SERVICE_USER" == "$SERVICE_USER" ]]; then REMOVE_USER="$MARKER_USER_CREATED"; fi
        if [[ "$MARKER_SERVICE_GROUP" == "$SERVICE_GROUP" ]]; then REMOVE_GROUP="$MARKER_GROUP_CREATED"; fi
        ;;
esac

if (( REMOVE_USER )); then
    if getent passwd "$SERVICE_USER" >/dev/null; then
        IFS=':' read -r _ _ service_uid _ _ service_home service_shell < <(getent passwd "$SERVICE_USER")
        [[ "$service_uid" != '0' ]] || fail "Отказ от удаления пользователя с UID 0: ${SERVICE_USER}"
        if [[ "$ACCOUNT_MODE" == 'auto'
            && ( "$service_home" != "$INSTALL_DIR" || "$service_shell" != '/usr/sbin/nologin' ) ]]; then
            warn "Пользователь ${SERVICE_USER} изменён после установки и сохранён; для явного удаления используйте --remove-service-account."
            REMOVE_USER=0
        fi
    fi
    if (( REMOVE_USER )) && getent passwd "$SERVICE_USER" >/dev/null; then
        command -v userdel >/dev/null 2>&1 || fail "Не найдена обязательная команда: userdel"
        log "Удаление сервисного пользователя ${SERVICE_USER}"
        run userdel -- "$SERVICE_USER"
    fi
elif getent passwd "$SERVICE_USER" >/dev/null; then
    warn "Сервисный пользователь ${SERVICE_USER} сохранён."
fi

if (( REMOVE_GROUP )); then
    if getent group "$SERVICE_GROUP" >/dev/null; then
        IFS=':' read -r _ _ service_gid service_members < <(getent group "$SERVICE_GROUP")
        [[ "$service_gid" != '0' ]] || fail "Отказ от удаления группы с GID 0: ${SERVICE_GROUP}"
        if [[ "$ACCOUNT_MODE" == 'auto' && -n "$service_members" ]]; then
            warn "Группа ${SERVICE_GROUP} содержит участников и сохранена; для явного удаления используйте --remove-service-account."
            REMOVE_GROUP=0
        fi
    fi
    if (( REMOVE_GROUP )) && getent group "$SERVICE_GROUP" >/dev/null; then
        command -v groupdel >/dev/null 2>&1 || fail "Не найдена обязательная команда: groupdel"
        log "Удаление сервисной группы ${SERVICE_GROUP}"
        if (( DRY_RUN )); then
            run groupdel -- "$SERVICE_GROUP"
        else
            groupdel -- "$SERVICE_GROUP" \
                || warn "Группа ${SERVICE_GROUP} используется другими учётными записями и сохранена."
        fi
    fi
elif getent group "$SERVICE_GROUP" >/dev/null; then
    warn "Сервисная группа ${SERVICE_GROUP} сохранена."
fi

log "Удаление завершено. Redis server и системные пакеты не останавливались и не удалялись,"
log "поскольку они могут использоваться другими приложениями."
