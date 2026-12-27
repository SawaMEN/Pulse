#!/usr/bin/env bash
# ==============================================================================
#  ПУЛЬС (Pulse Social Network) — Интерактивный установщик в стиле archinstall
#  Поддержка: Docker (Nginx + PHP-FPM 8.5 + MySQL 8.4 LTS) | Нативно (Nginx/Apache + PHP + MariaDB)
#  ОС: Ubuntu / Debian / Rocky / Alma / Fedora / Arch Linux
# ==============================================================================

# Автоперезапуск через bash, если скрипт вызвали через sh install.sh
if [ -z "${BASH_VERSION:-}" ]; then
    if command -v bash >/dev/null 2>&1; then
        exec bash "$0" "$@"
    else
        echo "Ошибка: требуется bash (установите пакет bash и запустите: bash $0)" >&2
        exit 1
    fi
fi

set -Eeuo pipefail

# --- Константы и пути ---
SCRIPT_VERSION="8.0"
SCRIPT_DIR="$(cd "$(dirname "${BASH_SOURCE[0]}")" && pwd)"
LOG_FILE="/tmp/pulse-install-$(date +%Y%m%d-%H%M%S).log"
CONFIG_FILE_DEFAULT="${SCRIPT_DIR}/install.conf"

# --- Цвета ANSI (отключаются, если вывод не в терминал) ---
if [ -t 1 ]; then
    C_RESET=$'\033[0m'
    C_BOLD=$'\033[1m'
    C_DIM=$'\033[2m'
    C_RED=$'\033[38;5;203m'
    C_GREEN=$'\033[38;5;78m'
    C_YELLOW=$'\033[38;5;221m'
    C_BLUE=$'\033[38;5;75m'
    C_CYAN=$'\033[38;5;51m'
    C_MAGENTA=$'\033[38;5;177m'
    C_WHITE=$'\033[97m'
else
    C_RESET=""; C_BOLD=""; C_DIM=""; C_RED=""; C_GREEN=""
    C_YELLOW=""; C_BLUE=""; C_CYAN=""; C_MAGENTA=""; C_WHITE=""
fi

# --- Глобальные параметры (значения по умолчанию) ---
DRY_RUN=0
AUTO_DEFAULTS=0
UNINSTALL_MODE=0
UPDATE_MODE=0
LOAD_CONFIG_PATH=""

OS_ID="unknown"
OS_PRETTY="Linux"
PKG_MGR="unknown"
WEB_USER="www-data"
SERVER_IP="127.0.0.1"
SUDO=""

# Генерация криптостойкого пароля (только безопасные алфавитно-цифровые символы)
gen_password() {
    local len="${1:-20}"
    if command -v openssl >/dev/null 2>&1; then
        openssl rand -base64 48 | tr -dc 'A-Za-z0-9' | head -c "$len"
    elif [ -r /dev/urandom ]; then
        LC_ALL=C tr -dc 'A-Za-z0-9' </dev/urandom | head -c "$len"
    else
        date +%s%N | sha256sum | head -c "$len"
    fi
}

reset_defaults() {
    INSTALL_MODE="docker"          # docker | native-nginx | native-apache
    SITE_NAME="Пульс"
    SITE_DOMAIN=""                 # пусто = по IP
    SITE_URL=""                    # вычисляется автоматически, если пусто
    APP_PORT="8080"                # порт контейнера (для docker)
    PRETTY_URLS="true"             # true | false

    DB_HOST="127.0.0.1"            # для нативного режима (в docker всегда db)
    DB_PORT="3306"
    DB_NAME="pulse_social"
    DB_USER="pulse"
    DB_PASS="$(gen_password 20)"
    DB_ROOT_PASS="$(gen_password 24)"
    DB_PASS_AUTO="true"

    SETUP_PROXY="false"            # Nginx reverse proxy на хосте (для docker с доменом)
    ENABLE_SSL="false"             # Let's Encrypt через certbot
    SSL_EMAIL=""

    MAIL_DRIVER="log"              # log | smtp | mail
    MAIL_FROM="noreply@pulse.local"
    SMTP_HOST=""
    SMTP_PORT="587"
    SMTP_SECURE="tls"              # tls | ssl | none
    SMTP_USER=""
    SMTP_PASS=""

    ENABLE_PMA="false"             # phpMyAdmin в Docker
    PMA_PORT="8081"
    ENABLE_CRON="true"             # автоочистка историй/токенов раз в час
    REMOVE_INSTALL_PHP="true"      # удалить install.php после установки
    SETUP_UFW="false"              # настроить UFW-файрвол

    CACHE_DRIVER="file"            # file | apcu | redis
    QUEUE_DRIVER="sync"            # sync | database
    REALTIME_DRIVER="sse"          # sse | centrifugo
    CENTRIFUGO_PORT="8000"
    CENTRIFUGO_API_KEY="$(gen_password 32)"
    CENTRIFUGO_SECRET="$(gen_password 40)"
    APP_KEY="$(gen_password 40)"

    INSTALL_DIR="/var/www/pulse"   # каталог установки (для нативного режима)
}

# --- Обработка ошибок ---
on_error() {
    local exit_code=$?
    local line_no="${1:-?}"
    echo ""
    echo -e "${C_RED}${C_BOLD}✖ Ошибка установки на строке ${line_no} (код ${exit_code}).${C_RESET}"
    echo -e "${C_YELLOW}  Подробный лог сохранён в: ${LOG_FILE}${C_RESET}"
    echo -e "${C_DIM}  Последние 12 строк лога:${C_RESET}"
    tail -n 12 "$LOG_FILE" 2>/dev/null | sed 's/^/    /' || true
    exit "$exit_code"
}
trap 'on_error $LINENO' ERR

# --- Вспомогательные функции вывода ---
log_msg() {
    printf '[%s] %s\n' "$(date '+%H:%M:%S')" "$*" >>"$LOG_FILE"
}

info()    { echo -e "  ${C_CYAN}ℹ${C_RESET} $*"; log_msg "INFO: $*"; }
ok()      { echo -e "  ${C_GREEN}✔${C_RESET} $*"; log_msg "OK: $*"; }
warn()    { echo -e "  ${C_YELLOW}⚠${C_RESET} $*"; log_msg "WARN: $*"; }
err()     { echo -e "  ${C_RED}✖${C_RESET} $*" >&2; log_msg "ERR: $*"; }

step_banner() {
    local idx="$1" total="$2" title="$3"
    echo ""
    echo -e "${C_BLUE}${C_BOLD}[${idx}/${total}] ${title}${C_RESET}"
    echo -e "${C_DIM}────────────────────────────────────────────────────────────────────────${C_RESET}"
    log_msg "STEP [${idx}/${total}]: ${title}"
}

run_cmd() {
    log_msg "CMD: $*"
    if [ "$DRY_RUN" -eq 1 ]; then
        echo -e "  ${C_DIM}[dry-run] $*${C_RESET}"
        return 0
    fi
    "$@" >>"$LOG_FILE" 2>&1
}

run_root() {
    if [ -n "$SUDO" ]; then
        run_cmd "$SUDO" "$@"
    else
        run_cmd "$@"
    fi
}

clear_screen() {
    if [ -t 1 ] && command -v clear >/dev/null 2>&1; then
        clear
    fi
}

pause_key() {
    echo ""
    read -r -p "  ${C_DIM}Нажмите Enter для продолжения...${C_RESET}" _
}

ask_input() {
    local prompt="$1" default_val="$2" var_name="$3" val=""
    if [ -n "$default_val" ]; then
        read -r -p "  ${C_WHITE}${prompt}${C_RESET} ${C_DIM}[${default_val}]${C_RESET}: " val
        val="${val:-$default_val}"
    else
        read -r -p "  ${C_WHITE}${prompt}${C_RESET}: " val
    fi
    printf -v "$var_name" '%s' "$val"
}

ask_secret() {
    local prompt="$1" default_val="$2" var_name="$3" val=""
    read -r -s -p "  ${C_WHITE}${prompt}${C_RESET} ${C_DIM}[Enter — оставить текущее]${C_RESET}: " val
    echo ""
    val="${val:-$default_val}"
    printf -v "$var_name" '%s' "$val"
}

ask_yn() {
    local prompt="$1" default_bool="$2" var_name="$3" hint="y/N" ans=""
    [ "$default_bool" = "true" ] && hint="Y/n"
    while true; do
        read -r -p "  ${C_WHITE}${prompt}${C_RESET} ${C_DIM}[${hint}]${C_RESET}: " ans
        ans="${ans,,}"
        if [ -z "$ans" ]; then
            printf -v "$var_name" '%s' "$default_bool"
            return 0
        fi
        case "$ans" in
            y|yes|д|да|1)  printf -v "$var_name" '%s' "true";  return 0 ;;
            n|no|н|нет|0)  printf -v "$var_name" '%s' "false"; return 0 ;;
            *) echo -e "  ${C_YELLOW}Введите y (да) или n (нет).${C_RESET}" ;;
        esac
    done
}

bool_ru() {
    if [ "$1" = "true" ]; then
        echo -e "${C_GREEN}Да${C_RESET}"
    else
        echo -e "${C_DIM}Нет${C_RESET}"
    fi
}

mode_ru() {
    case "$1" in
        docker)        echo "Docker (Nginx + PHP-FPM 8.5 + MySQL 8.4 LTS)" ;;
        native-nginx)  echo "Нативно (Nginx + PHP-FPM + MariaDB)" ;;
        native-apache) echo "Нативно (Apache + PHP + MariaDB)" ;;
        *)             echo "$1" ;;
    esac
}

# --- Определение ОС, IP и прав ---
detect_system() {
    if [ -r /etc/os-release ]; then
        # shellcheck disable=SC1091
        . /etc/os-release
        OS_ID="${ID:-unknown}"
        OS_PRETTY="${PRETTY_NAME:-$OS_ID}"
    fi

    if command -v apt-get >/dev/null 2>&1; then
        PKG_MGR="apt"
        WEB_USER="www-data"
    elif command -v dnf >/dev/null 2>&1; then
        PKG_MGR="dnf"
        WEB_USER="nginx"
    elif command -v pacman >/dev/null 2>&1; then
        PKG_MGR="pacman"
        WEB_USER="http"
    fi

    if [ "${EUID:-$(id -u)}" -eq 0 ]; then
        SUDO=""
    elif command -v sudo >/dev/null 2>&1; then
        SUDO="sudo"
    else
        SUDO=""
    fi

    if command -v hostname >/dev/null 2>&1; then
        local ip_cand
        ip_cand="$(hostname -I 2>/dev/null | awk '{print $1}' || true)"
        [ -n "$ip_cand" ] && SERVER_IP="$ip_cand"
    fi
}

check_project_files() {
    if [ ! -f "${SCRIPT_DIR}/database.sql" ] || [ ! -f "${SCRIPT_DIR}/index.php" ]; then
        err "Запустите install.sh из корневой папки проекта «Пульс» (где лежат index.php и database.sql)."
        exit 1
    fi
}

ensure_root_access() {
    if [ "$DRY_RUN" -eq 1 ]; then
        return 0
    fi
    if [ "${EUID:-$(id -u)}" -ne 0 ]; then
        if [ -n "$SUDO" ]; then
            info "Для установки пакетов и настройки сервисов требуются права sudo."
            sudo -v
        else
            err "Запустите скрипт от root (sudo bash $0) — утилита sudo не найдена."
            exit 1
        fi
    fi
}

# --- Сохранение и загрузка профиля конфигурации (archinstall-стиль) ---
save_config() {
    local path="${1:-$CONFIG_FILE_DEFAULT}"
    cat >"$path" <<EOF
# Конфигурация установщика «Пульс» (создана $(date '+%Y-%m-%d %H:%M:%S'))
INSTALL_MODE=$(printf '%q' "$INSTALL_MODE")
SITE_NAME=$(printf '%q' "$SITE_NAME")
SITE_DOMAIN=$(printf '%q' "$SITE_DOMAIN")
SITE_URL=$(printf '%q' "$SITE_URL")
APP_PORT=$(printf '%q' "$APP_PORT")
PRETTY_URLS=$(printf '%q' "$PRETTY_URLS")

DB_HOST=$(printf '%q' "$DB_HOST")
DB_PORT=$(printf '%q' "$DB_PORT")
DB_NAME=$(printf '%q' "$DB_NAME")
DB_USER=$(printf '%q' "$DB_USER")
DB_PASS=$(printf '%q' "$DB_PASS")
DB_ROOT_PASS=$(printf '%q' "$DB_ROOT_PASS")
DB_PASS_AUTO=$(printf '%q' "$DB_PASS_AUTO")

SETUP_PROXY=$(printf '%q' "$SETUP_PROXY")
ENABLE_SSL=$(printf '%q' "$ENABLE_SSL")
SSL_EMAIL=$(printf '%q' "$SSL_EMAIL")

MAIL_DRIVER=$(printf '%q' "$MAIL_DRIVER")
MAIL_FROM=$(printf '%q' "$MAIL_FROM")
SMTP_HOST=$(printf '%q' "$SMTP_HOST")
SMTP_PORT=$(printf '%q' "$SMTP_PORT")
SMTP_SECURE=$(printf '%q' "$SMTP_SECURE")
SMTP_USER=$(printf '%q' "$SMTP_USER")
SMTP_PASS=$(printf '%q' "$SMTP_PASS")

ENABLE_PMA=$(printf '%q' "$ENABLE_PMA")
PMA_PORT=$(printf '%q' "$PMA_PORT")
ENABLE_CRON=$(printf '%q' "$ENABLE_CRON")
REMOVE_INSTALL_PHP=$(printf '%q' "$REMOVE_INSTALL_PHP")
SETUP_UFW=$(printf '%q' "$SETUP_UFW")

CACHE_DRIVER=$(printf '%q' "$CACHE_DRIVER")
QUEUE_DRIVER=$(printf '%q' "$QUEUE_DRIVER")
REALTIME_DRIVER=$(printf '%q' "$REALTIME_DRIVER")
CENTRIFUGO_PORT=$(printf '%q' "$CENTRIFUGO_PORT")
CENTRIFUGO_API_KEY=$(printf '%q' "$CENTRIFUGO_API_KEY")
CENTRIFUGO_SECRET=$(printf '%q' "$CENTRIFUGO_SECRET")

INSTALL_DIR=$(printf '%q' "$INSTALL_DIR")
EOF
    chmod 600 "$path" 2>/dev/null || true
    ok "Конфигурация сохранена в: ${path}"
}

load_config() {
    local path="$1"
    if [ ! -f "$path" ]; then
        err "Файл конфигурации не найден: ${path}"
        return 1
    fi
    # shellcheck disable=SC1090
    source "$path"
    ok "Конфигурация загружена из: ${path}"
}

compute_effective_url() {
    if [ -n "$SITE_URL" ]; then
        echo "$SITE_URL"
        return
    fi
    if [ -n "$SITE_DOMAIN" ]; then
        if [ "$ENABLE_SSL" = "true" ]; then
            echo "https://${SITE_DOMAIN}"
        else
            echo "http://${SITE_DOMAIN}"
        fi
    else
        if [ "$INSTALL_MODE" = "docker" ] && [ "$SETUP_PROXY" != "true" ]; then
            echo "http://${SERVER_IP}:${APP_PORT}"
        else
            echo "http://${SERVER_IP}"
        fi
    fi
}

# --- Шапка TUI ---
draw_header() {
    clear_screen
    echo -e "${C_CYAN}${C_BOLD}"
    echo "╔══════════════════════════════════════════════════════════════════════════╗"
    echo "║         ● ПУЛЬС (Pulse Social Network) — Мастер установки v${SCRIPT_VERSION}           ║"
    echo "║              Интерактивный установщик в стиле archinstall                ║"
    echo "╚══════════════════════════════════════════════════════════════════════════╝"
    echo -e "${C_RESET}"
    echo -e "  ${C_DIM}ОС: ${OS_PRETTY} (${PKG_MGR})  │  IP: ${SERVER_IP}  │  Каталог: ${SCRIPT_DIR}${C_RESET}"
    if [ "$DRY_RUN" -eq 1 ]; then
        echo -e "  ${C_YELLOW}${C_BOLD}⚠ РЕЖИМ DRY-RUN: система изменяться не будет (тестовый прогон)${C_RESET}"
    fi
    echo ""
}

# ==============================================================================
#  ИНТЕРАКТИВНЫЕ РАЗДЕЛЫ НАСТРОЙКИ (пункты 1–7)
# ==============================================================================

menu_1_mode() {
    draw_header
    echo -e "  ${C_BOLD}${C_BLUE}[1] Выбор режима установки${C_RESET}"
    echo -e "  ${C_DIM}────────────────────────────────────────────────────────────────────────${C_RESET}"
    echo -e "  ${C_CYAN}[1]${C_RESET} ${C_BOLD}Docker (рекомендуется)${C_RESET}"
    echo -e "      ${C_DIM}Изолированные контейнеры Nginx + PHP-FPM 8.5 + MySQL 8.4 LTS + WebP/GD.${C_RESET}"
    echo -e "      ${C_DIM}Автоустановка Docker при отсутствии, чистый сервер, лёгкое обновление.${C_RESET}"
    echo ""
    echo -e "  ${C_CYAN}[2]${C_RESET} ${C_BOLD}Нативно — Nginx + PHP-FPM + MariaDB${C_RESET}"
    echo -e "      ${C_DIM}Максимальная производительность на слабом VPS, встроенная поддержка SSE.${C_RESET}"
    echo ""
    echo -e "  ${C_CYAN}[3]${C_RESET} ${C_BOLD}Нативно — Apache + PHP + MariaDB${C_RESET}"
    echo -e "      ${C_DIM}Классический стек LAMP, готовые правила .htaccess из коробки.${C_RESET}"
    echo ""
    local ch=""
    read -r -p "  Выберите режим [1-3, Enter — оставить текущий (${INSTALL_MODE})]: " ch
    case "$ch" in
        1) INSTALL_MODE="docker" ;;
        2) INSTALL_MODE="native-nginx" ;;
        3) INSTALL_MODE="native-apache" ;;
        "") ;;
        *) warn "Неверный выбор, оставлен прежний режим." ; sleep 1 ;;
    esac
}

menu_2_site() {
    draw_header
    echo -e "  ${C_BOLD}${C_BLUE}[2] Основные настройки сайта${C_RESET}"
    echo -e "  ${C_DIM}────────────────────────────────────────────────────────────────────────${C_RESET}"
    ask_input "Название социальной сети" "$SITE_NAME" SITE_NAME
    if [ "$INSTALL_MODE" = "docker" ]; then
        ask_input "Внешний HTTP-порт Docker-контейнера" "$APP_PORT" APP_PORT
    fi
    ask_yn "Включить красивые URL (/@username, /post/123, /tag/php)?" "$PRETTY_URLS" PRETTY_URLS
}

menu_3_db() {
    draw_header
    echo -e "  ${C_BOLD}${C_BLUE}[3] Настройки базы данных (MySQL / MariaDB)${C_RESET}"
    echo -e "  ${C_DIM}────────────────────────────────────────────────────────────────────────${C_RESET}"
    ask_input "Имя базы данных" "$DB_NAME" DB_NAME
    ask_input "Пользователь базы данных" "$DB_USER" DB_USER

    local custom_pass="false"
    ask_yn "Задать свои пароли БД вручную? (Нет — использовать сгенерированные)" "false" custom_pass
    if [ "$custom_pass" = "true" ]; then
        ask_secret "Пароль пользователя БД (${DB_USER})" "$DB_PASS" DB_PASS
        if [ "$INSTALL_MODE" = "docker" ]; then
            ask_secret "Пароль root MySQL (для Docker)" "$DB_ROOT_PASS" DB_ROOT_PASS
        fi
        DB_PASS_AUTO="false"
    fi

    if [ "$INSTALL_MODE" != "docker" ]; then
        ask_input "Хост MySQL/MariaDB" "$DB_HOST" DB_HOST
        ask_input "Порт MySQL/MariaDB" "$DB_PORT" DB_PORT
    fi
}

menu_4_domain_ssl() {
    draw_header
    echo -e "  ${C_BOLD}${C_BLUE}[4] Домен, Reverse Proxy и SSL (HTTPS)${C_RESET}"
    echo -e "  ${C_DIM}────────────────────────────────────────────────────────────────────────${C_RESET}"
    echo -e "  ${C_DIM}Оставьте домен пустым, если хотите запускать сайт просто по IP-адресу.${C_RESET}"
    echo ""
    ask_input "Доменное имя (например, social.example.com, пусто — без домена)" "$SITE_DOMAIN" SITE_DOMAIN
    SITE_DOMAIN="$(echo "$SITE_DOMAIN" | sed -E 's#^https?://##; s#/.*$##; s/ //g')"

    if [ -n "$SITE_DOMAIN" ]; then
        if [ "$INSTALL_MODE" = "docker" ]; then
            ask_yn "Настроить Nginx Reverse Proxy на хосте (порт 80/443 → :${APP_PORT})?" "true" SETUP_PROXY
        else
            SETUP_PROXY="false"
        fi
        if [ "$INSTALL_MODE" != "docker" ] || [ "$SETUP_PROXY" = "true" ]; then
            ask_yn "Выпустить бесплатный SSL-сертификат Let's Encrypt (Certbot)?" "$ENABLE_SSL" ENABLE_SSL
            if [ "$ENABLE_SSL" = "true" ]; then
                ask_input "Email для уведомлений Let's Encrypt" "${SSL_EMAIL:-admin@${SITE_DOMAIN}}" SSL_EMAIL
            fi
        else
            ENABLE_SSL="false"
        fi
    else
        SETUP_PROXY="false"
        ENABLE_SSL="false"
    fi
}

menu_5_mail() {
    draw_header
    echo -e "  ${C_BOLD}${C_BLUE}[5] Настройка почты (подтверждение Email и сброс пароля)${C_RESET}"
    echo -e "  ${C_DIM}────────────────────────────────────────────────────────────────────────${C_RESET}"
    echo -e "  ${C_CYAN}[1]${C_RESET} ${C_BOLD}log${C_RESET}  — записывать письма в ${C_DIM}storage/mail.log${C_RESET} (удобно без SMTP)"
    echo -e "  ${C_CYAN}[2]${C_RESET} ${C_BOLD}smtp${C_RESET} — реальная отправка через SMTP-сервер (STARTTLS / SSL)"
    echo -e "  ${C_CYAN}[3]${C_RESET} ${C_BOLD}mail${C_RESET} — системная функция PHP mail()"
    echo ""
    local ch=""
    read -r -p "  Выберите драйвер почты [1-3, Enter — ${MAIL_DRIVER}]: " ch
    case "$ch" in
        1) MAIL_DRIVER="log" ;;
        2) MAIL_DRIVER="smtp" ;;
        3) MAIL_DRIVER="mail" ;;
        "") ;;
    esac

    if [ "$MAIL_DRIVER" = "smtp" ]; then
        ask_input "SMTP хост (например, smtp.yandex.ru или smtp.gmail.com)" "$SMTP_HOST" SMTP_HOST
        ask_input "SMTP порт (587 для TLS, 465 для SSL)" "$SMTP_PORT" SMTP_PORT
        ask_input "Шифрование (tls / ssl / none)" "$SMTP_SECURE" SMTP_SECURE
        [ "$SMTP_SECURE" = "none" ] && SMTP_SECURE=""
        ask_input "SMTP логин" "$SMTP_USER" SMTP_USER
        ask_secret "SMTP пароль" "$SMTP_PASS" SMTP_PASS
        ask_input "Адрес отправителя (From)" "${SMTP_USER:-$MAIL_FROM}" MAIL_FROM
    elif [ "$MAIL_DRIVER" = "mail" ]; then
        ask_input "Адрес отправителя (From)" "$MAIL_FROM" MAIL_FROM
    fi
}

menu_6_scaling() {
    draw_header
    echo -e "  ${C_BOLD}${C_BLUE}[6] Кэш, фоновая очередь и Realtime${C_RESET}"
    echo -e "  ${C_DIM}────────────────────────────────────────────────────────────────────────${C_RESET}"
    echo -e "  ${C_DIM}Для небольших проектов (до 50 онлайн) достаточно file + sync + sse.${C_RESET}"
    echo -e "  ${C_DIM}Для высоких нагрузок в Docker выберите redis + database + centrifugo.${C_RESET}"
    echo ""
    echo -e "  ${C_CYAN}Кэш:${C_RESET} [1] file  [2] redis  [3] apcu"
    local c1=""
    read -r -p "  Драйвер кэша [1-3, Enter — ${CACHE_DRIVER}]: " c1
    case "$c1" in
        1) CACHE_DRIVER="file" ;;
        2) CACHE_DRIVER="redis" ;;
        3) CACHE_DRIVER="apcu" ;;
    esac

    echo ""
    echo -e "  ${C_CYAN}Очередь почты/пушей:${C_RESET} [1] sync (сразу)  [2] database (фоновый worker в Cron)"
    local c2=""
    read -r -p "  Драйвер очереди [1-2, Enter — ${QUEUE_DRIVER}]: " c2
    case "$c2" in
        1) QUEUE_DRIVER="sync" ;;
        2) QUEUE_DRIVER="database" ;;
    esac

    echo ""
    echo -e "  ${C_CYAN}Realtime (чаты и уведомления):${C_RESET} [1] sse (встроенный)  [2] centrifugo (WebSocket + Redis)"
    local c3=""
    read -r -p "  Realtime-движок [1-2, Enter — ${REALTIME_DRIVER}]: " c3
    case "$c3" in
        1) REALTIME_DRIVER="sse" ;;
        2)
            REALTIME_DRIVER="centrifugo"
            CACHE_DRIVER="redis"
            ask_input "Порт Centrifugo WebSocket" "$CENTRIFUGO_PORT" CENTRIFUGO_PORT
            ;;
    esac
}

menu_7_extras() {
    draw_header
    echo -e "  ${C_BOLD}${C_BLUE}[7] Дополнительные компоненты и безопасность${C_RESET}"
    echo -e "  ${C_DIM}────────────────────────────────────────────────────────────────────────${C_RESET}"
    if [ "$INSTALL_MODE" = "docker" ]; then
        ask_yn "Запустить phpMyAdmin в Docker?" "$ENABLE_PMA" ENABLE_PMA
        if [ "$ENABLE_PMA" = "true" ]; then
            ask_input "Порт phpMyAdmin" "$PMA_PORT" PMA_PORT
        fi
    fi
    ask_yn "Настроить Cron-задачу (очистка истёкших историй и токенов каждый час)?" "$ENABLE_CRON" ENABLE_CRON
    ask_yn "Удалить веб-установщик install.php после завершения (безопасность)?" "$REMOVE_INSTALL_PHP" REMOVE_INSTALL_PHP
    ask_yn "Настроить файрвол UFW (открыть SSH + веб-порты)?" "$SETUP_UFW" SETUP_UFW
}

menu_8_dir() {
    draw_header
    echo -e "  ${C_BOLD}${C_BLUE}[8] Каталог установки (для нативного режима)${C_RESET}"
    echo -e "  ${C_DIM}────────────────────────────────────────────────────────────────────────${C_RESET}"
    echo -e "  ${C_DIM}В Docker-режиме проект запускается прямо из текущей папки (${SCRIPT_DIR}).${C_RESET}"
    echo -e "  ${C_DIM}В нативном режиме файлы будут скопированы в указанный каталог.${C_RESET}"
    echo ""
    ask_input "Каталог установки" "$INSTALL_DIR" INSTALL_DIR
}

run_step_by_step_wizard() {
    menu_1_mode
    menu_2_site
    menu_3_db
    menu_4_domain_ssl
    menu_5_mail
    menu_6_scaling
    menu_7_extras
    if [ "$INSTALL_MODE" != "docker" ]; then
        menu_8_dir
    fi
}

# ==============================================================================
#  ГЛАВНОЕ МЕНЮ (ARCHINSTALL DASHBOARD)
# ==============================================================================

show_summary_block() {
    local eff_url
    eff_url="$(compute_effective_url)"
    local db_pass_label="свой"
    [ "$DB_PASS_AUTO" = "true" ] && db_pass_label="автогенерация"

    local domain_label="Без домена (${eff_url})"
    if [ -n "$SITE_DOMAIN" ]; then
        domain_label="${SITE_DOMAIN}"
        [ "$SETUP_PROXY" = "true" ] && domain_label+=" + Nginx Proxy"
        [ "$ENABLE_SSL" = "true" ] && domain_label+=" + SSL (HTTPS)"
    fi

    local mail_label="${MAIL_DRIVER}"
    [ "$MAIL_DRIVER" = "log" ] && mail_label="log (storage/mail.log)"
    [ "$MAIL_DRIVER" = "smtp" ] && mail_label="smtp (${SMTP_HOST:-не указан}:${SMTP_PORT})"

    local extras_label=""
    if [ "$INSTALL_MODE" = "docker" ]; then
        extras_label="phpMyAdmin: $(bool_ru "$ENABLE_PMA") │ "
    fi
    extras_label+="Cron: $(bool_ru "$ENABLE_CRON") │ UFW: $(bool_ru "$SETUP_UFW") │ Удалить install.php: $(bool_ru "$REMOVE_INSTALL_PHP")"

    local site_extra="ЧПУ: $(bool_ru "$PRETTY_URLS")"
    [ "$INSTALL_MODE" = "docker" ] && site_extra="порт ${APP_PORT} │ ${site_extra}"

    echo -e "  ${C_CYAN}[1]${C_RESET} ${C_BOLD}Режим установки     ${C_RESET}: ${C_GREEN}$(mode_ru "$INSTALL_MODE")${C_RESET}"
    echo -e "  ${C_CYAN}[2]${C_RESET} ${C_BOLD}Настройки сайта     ${C_RESET}: «${SITE_NAME}» │ ${site_extra}"
    echo -e "  ${C_CYAN}[3]${C_RESET} ${C_BOLD}База данных         ${C_RESET}: ${DB_NAME} (юзер: ${DB_USER} │ пароль: ${db_pass_label})"
    echo -e "  ${C_CYAN}[4]${C_RESET} ${C_BOLD}Домен, Proxy и SSL  ${C_RESET}: ${domain_label}"
    echo -e "  ${C_CYAN}[5]${C_RESET} ${C_BOLD}Почта (SMTP / Log)  ${C_RESET}: ${mail_label}"
    echo -e "  ${C_CYAN}[6]${C_RESET} ${C_BOLD}Кэш / Очередь / RT  ${C_RESET}: cache=${CACHE_DRIVER} │ queue=${QUEUE_DRIVER} │ realtime=${REALTIME_DRIVER}"
    echo -e "  ${C_CYAN}[7]${C_RESET} ${C_BOLD}Доп. компоненты     ${C_RESET}: ${extras_label}"
    if [ "$INSTALL_MODE" != "docker" ]; then
        echo -e "  ${C_CYAN}[8]${C_RESET} ${C_BOLD}Каталог установки   ${C_RESET}: ${INSTALL_DIR}"
    else
        echo -e "  ${C_DIM}[8] Каталог установки   : ${SCRIPT_DIR} (Docker из текущей папки)${C_RESET}"
    fi
}

main_menu() {
    while true; do
        draw_header
        show_summary_block
        echo -e "  ${C_DIM}────────────────────────────────────────────────────────────────────────${C_RESET}"
        echo -e "  ${C_MAGENTA}[W]${C_RESET} Пошаговый мастер (пройти все настройки подряд)"
        echo -e "  ${C_YELLOW}[D]${C_RESET} Сбросить всё по умолчанию      ${C_DIM}│${C_RESET}  ${C_BLUE}[S]${C_RESET} Сохранить  ${C_BLUE}[L]${C_RESET} Загрузить профиль"
        echo -e "  ${C_GREEN}${C_BOLD}[I] ▶ НАЧАТЬ УСТАНОВКУ${C_RESET}             ${C_DIM}│${C_RESET}  ${C_RED}[Q]${C_RESET} Выход"
        echo ""

        local choice=""
        read -r -p "  ${C_WHITE}Выберите пункт [1-8, W, I, S, L, D, Q]${C_RESET} ${C_DIM}(Enter = I)${C_RESET}: " choice
        choice="${choice^^}"
        [ -z "$choice" ] && choice="I"

        case "$choice" in
            1) menu_1_mode ;;
            2) menu_2_site ;;
            3) menu_3_db ;;
            4) menu_4_domain_ssl ;;
            5) menu_5_mail ;;
            6) menu_6_scaling ;;
            7) menu_7_extras ;;
            8) menu_8_dir ;;
            W) run_step_by_step_wizard ;;
            D) reset_defaults; ok "Параметры сброшены к значениям по умолчанию."; sleep 1 ;;
            S)
                local sp="$CONFIG_FILE_DEFAULT"
                ask_input "Путь для сохранения профиля" "$sp" sp
                save_config "$sp"
                pause_key
                ;;
            L)
                local lp="$CONFIG_FILE_DEFAULT"
                ask_input "Путь к файлу конфигурации" "$lp" lp
                load_config "$lp" || true
                pause_key
                ;;
            I)
                confirm_and_install
                return 0
                ;;
            Q)
                echo ""
                info "Установка отменена пользователем."
                exit 0
                ;;
            *)
                warn "Неизвестная команда: ${choice}"
                sleep 0.8
                ;;
        esac
    done
}

confirm_and_install() {
    draw_header
    echo -e "  ${C_BOLD}${C_GREEN}Сводка перед установкой${C_RESET}"
    echo -e "  ${C_DIM}────────────────────────────────────────────────────────────────────────${C_RESET}"
    show_summary_block
    echo -e "  ${C_DIM}────────────────────────────────────────────────────────────────────────${C_RESET}"
    echo -e "  ${C_WHITE}Итоговый адрес сайта:${C_RESET} ${C_CYAN}${C_BOLD}$(compute_effective_url)${C_RESET}"
    echo ""

    if [ "$AUTO_DEFAULTS" -eq 0 ]; then
        local go="true"
        ask_yn "Запустить установку с этими параметрами?" "true" go
        if [ "$go" != "true" ]; then
            return 0
        fi
    fi

    execute_installation
}

# ==============================================================================
#  УСТАНОВКА ПАКЕТОВ И ВСПОМОГАТЕЛЬНЫЕ ПРОЦЕДУРЫ
# ==============================================================================

pkg_update() {
    case "$PKG_MGR" in
        apt)    run_root env DEBIAN_FRONTEND=noninteractive apt-get update -y ;;
        dnf)    run_root dnf makecache -y ;;
        pacman) run_root pacman -Sy --noconfirm ;;
    esac
}

pkg_install() {
    case "$PKG_MGR" in
        apt)    run_root env DEBIAN_FRONTEND=noninteractive apt-get install -y "$@" ;;
        dnf)    run_root dnf install -y "$@" ;;
        pacman) run_root pacman -S --noconfirm --needed "$@" ;;
        *)      err "Неподдерживаемый пакетный менеджер (${PKG_MGR}). Установите пакеты вручную: $*"; exit 1 ;;
    esac
}

php_escape() {
    printf "%s" "$1" | sed "s/\\\\/\\\\\\\\/g; s/'/\\\\'/g"
}

write_file_root() {
    local target="$1"
    if [ "$DRY_RUN" -eq 1 ]; then
        echo -e "  ${C_DIM}[dry-run] запись файла: ${target}${C_RESET}"
        cat >/dev/null
        return 0
    fi
    if [ -n "$SUDO" ]; then
        "$SUDO" tee "$target" >/dev/null
    else
        cat >"$target"
    fi
}

setup_ufw_firewall() {
    if [ "$SETUP_UFW" != "true" ]; then
        return 0
    fi
    if ! command -v ufw >/dev/null 2>&1; then
        info "Устанавливаем UFW..."
        pkg_install ufw
    fi
    run_root ufw allow 22/tcp
    if [ "$INSTALL_MODE" = "docker" ] && [ "$SETUP_PROXY" != "true" ]; then
        run_root ufw allow "${APP_PORT}/tcp"
    else
        run_root ufw allow 80/tcp
        run_root ufw allow 443/tcp
    fi
    if [ "$INSTALL_MODE" = "docker" ] && [ "$ENABLE_PMA" = "true" ]; then
        run_root ufw allow "${PMA_PORT}/tcp"
    fi
    if [ "$INSTALL_MODE" = "docker" ] && [ "$REALTIME_DRIVER" = "centrifugo" ]; then
        run_root ufw allow "${CENTRIFUGO_PORT}/tcp"
    fi
    run_root ufw --force enable
    ok "Файрвол UFW настроен (SSH + веб-порты открыты)."
}

setup_cron_job() {
    if [ "$ENABLE_CRON" != "true" ]; then
        return 0
    fi
    local cron_cleanup="" cron_backup="" cron_worker=""
    if [ "$INSTALL_MODE" = "docker" ]; then
        cron_cleanup="0 * * * * root docker exec pulse_app php /var/www/html/cron/cleanup.php >> /var/log/pulse-cleanup.log 2>&1"
        cron_backup="30 3 * * * root docker exec pulse_app php /var/www/html/cron/backup.php 14 >> /var/log/pulse-backup.log 2>&1"
        cron_worker="* * * * * root docker exec pulse_app php /var/www/html/cron/worker.php --once >> /var/log/pulse-worker.log 2>&1"
    else
        cron_cleanup="0 * * * * ${WEB_USER} /usr/bin/php ${INSTALL_DIR}/cron/cleanup.php >> /var/log/pulse-cleanup.log 2>&1"
        cron_backup="30 3 * * * ${WEB_USER} /usr/bin/php ${INSTALL_DIR}/cron/backup.php 14 >> /var/log/pulse-backup.log 2>&1"
        cron_worker="* * * * * ${WEB_USER} /usr/bin/php ${INSTALL_DIR}/cron/worker.php --once >> /var/log/pulse-worker.log 2>&1"
    fi

    if [ -d /etc/cron.d ] || [ "$DRY_RUN" -eq 1 ]; then
        printf '# Pulse Social Network — очистка (1ч), бэкапы (03:30) и воркер очереди (1м)\n%s\n%s\n%s\n' "$cron_cleanup" "$cron_backup" "$cron_worker" \
            | write_file_root /etc/cron.d/pulse-cleanup
        run_root chmod 644 /etc/cron.d/pulse-cleanup
        ok "Cron-задача создана: /etc/cron.d/pulse-cleanup"
    else
        warn "Директория /etc/cron.d не найдена — добавьте задачу в crontab вручную: ${cron_cmd}"
    fi
}

setup_host_nginx_proxy() {
    if ! command -v nginx >/dev/null 2>&1; then
        info "Устанавливаем Nginx для Reverse Proxy..."
        pkg_update
        pkg_install nginx
    fi

    local conf_path="/etc/nginx/sites-available/pulse.conf"
    local link_path="/etc/nginx/sites-enabled/pulse.conf"
    if [ ! -d /etc/nginx/sites-available ]; then
        conf_path="/etc/nginx/conf.d/pulse.conf"
        link_path=""
    fi

    write_file_root "$conf_path" <<EOF
server {
    listen 80;
    server_name ${SITE_DOMAIN};

    client_max_body_size 36M;

    location = /api/sse.php {
        proxy_pass http://127.0.0.1:${APP_PORT};
        proxy_set_header Host \$host;
        proxy_set_header X-Real-IP \$remote_addr;
        proxy_set_header X-Forwarded-For \$proxy_add_x_forwarded_for;
        proxy_set_header X-Forwarded-Proto \$scheme;
        proxy_buffering off;
        proxy_cache off;
        proxy_read_timeout 60s;
    }

    location / {
        proxy_pass http://127.0.0.1:${APP_PORT};
        proxy_set_header Host \$host;
        proxy_set_header X-Real-IP \$remote_addr;
        proxy_set_header X-Forwarded-For \$proxy_add_x_forwarded_for;
        proxy_set_header X-Forwarded-Proto \$scheme;
    }
}
EOF

    if [ -n "$link_path" ]; then
        run_root ln -sf "$conf_path" "$link_path"
        [ -f /etc/nginx/sites-enabled/default ] && run_root rm -f /etc/nginx/sites-enabled/default || true
    fi
    run_root nginx -t
    run_root systemctl enable --now nginx
    run_root systemctl reload nginx
    ok "Nginx Reverse Proxy настроен для ${SITE_DOMAIN} → 127.0.0.1:${APP_PORT}"
}

issue_ssl_cert() {
    local web_plugin="$1" # nginx | apache
    if [ "$ENABLE_SSL" != "true" ] || [ -z "$SITE_DOMAIN" ]; then
        return 0
    fi
    info "Устанавливаем Certbot и выпускаем SSL-сертификат Let's Encrypt для ${SITE_DOMAIN}..."
    if [ "$PKG_MGR" = "apt" ]; then
        pkg_install certbot "python3-certbot-${web_plugin}"
    elif [ "$PKG_MGR" = "dnf" ]; then
        pkg_install certbot "python3-certbot-${web_plugin}"
    elif [ "$PKG_MGR" = "pacman" ]; then
        pkg_install certbot "certbot-${web_plugin}"
    fi

    if run_root certbot --"${web_plugin}" -d "$SITE_DOMAIN" --non-interactive --agree-tos --email "${SSL_EMAIL:-admin@${SITE_DOMAIN}}" --redirect; then
        ok "SSL-сертификат успешно выпущен и привязан к https://${SITE_DOMAIN}"
    else
        warn "Certbot не смог выпустить сертификат (проверьте DNS A-запись для ${SITE_DOMAIN} и открытый порт 80). Сайт доступен по HTTP."
    fi
}

# ==============================================================================
#  ПОТОК 1: УСТАНОВКА В DOCKER
# ==============================================================================

install_docker_engine() {
    if command -v docker >/dev/null 2>&1 && docker compose version >/dev/null 2>&1; then
        ok "Docker и Docker Compose уже установлены."
        return 0
    fi
    info "Устанавливаем Docker Engine и плагин Docker Compose..."
    if [ "$PKG_MGR" = "pacman" ]; then
        pkg_update
        pkg_install docker docker-compose
    else
        if ! command -v curl >/dev/null 2>&1; then
            pkg_update
            pkg_install curl ca-certificates
        fi
        if [ "$DRY_RUN" -eq 1 ]; then
            echo -e "  ${C_DIM}[dry-run] curl -fsSL https://get.docker.com | sh${C_RESET}"
        else
            curl -fsSL https://get.docker.com | ${SUDO:+$SUDO }sh >>"$LOG_FILE" 2>&1
        fi
    fi
    run_root systemctl enable --now docker
    ok "Docker Engine установлен и запущен."
}

install_via_docker() {
    if [ -f "${SCRIPT_DIR}/.env" ] && [ "$DRY_RUN" -eq 0 ]; then
        err "Файл .env уже существует. Используйте bin/start-docker.sh для сохранения ключей."
        return 1
    fi
    local total_steps=6

    step_banner 1 "$total_steps" "Проверка и установка Docker Engine"
    install_docker_engine

    step_banner 2 "$total_steps" "Генерация файла конфигурации .env"
    local eff_url
    eff_url="$(compute_effective_url)"

    local env_content
    env_content="$(cat <<EOF
# Сгенерировано установщиком Пульс v${SCRIPT_VERSION} ($(date '+%Y-%m-%d %H:%M:%S'))
SITE_NAME=${SITE_NAME}
SITE_URL=${eff_url}
PRETTY_URLS=${PRETTY_URLS}
APP_KEY=${APP_KEY}
METRICS_TOKEN=
APP_PORT=${APP_PORT}
PMA_PORT=${PMA_PORT}

MYSQL_DATABASE=${DB_NAME}
MYSQL_USER=${DB_USER}
MYSQL_PASSWORD=${DB_PASS}
MYSQL_ROOT_PASSWORD=${DB_ROOT_PASS}

MAIL_DRIVER=${MAIL_DRIVER}
MAIL_FROM=${MAIL_FROM}
SMTP_HOST=${SMTP_HOST}
SMTP_PORT=${SMTP_PORT}
SMTP_SECURE=${SMTP_SECURE}
SMTP_USER=${SMTP_USER}
SMTP_PASS=${SMTP_PASS}
QUEUE_DRIVER=${QUEUE_DRIVER}

CACHE_DRIVER=${CACHE_DRIVER}
STORAGE_DRIVER=local
MEDIA_SEND_MODE=x-accel

REALTIME_DRIVER=${REALTIME_DRIVER}
CENTRIFUGO_PORT=${CENTRIFUGO_PORT}
CENTRIFUGO_WS_URL=$( [ "$REALTIME_DRIVER" = "centrifugo" ] && echo "ws://${SITE_DOMAIN:-$SERVER_IP}:${CENTRIFUGO_PORT}/connection/websocket" || echo "" )
CENTRIFUGO_API_KEY=${CENTRIFUGO_API_KEY}
CENTRIFUGO_SECRET=${CENTRIFUGO_SECRET}
EOF
)"
    if [ "$REALTIME_DRIVER" = "centrifugo" ] && [ "$DRY_RUN" -eq 0 ]; then
        mkdir -p "${SCRIPT_DIR}/docker/centrifugo"
        cat >"${SCRIPT_DIR}/docker/centrifugo/config.json" <<CEOF
{
  "client": {
    "token": {
      "hmac_secret_key": "${CENTRIFUGO_SECRET}"
    },
    "allowed_origins": ["*"]
  },
  "http_api": {
    "key": "${CENTRIFUGO_API_KEY}"
  },
  "engine": {
    "type": "redis",
    "redis": {
      "address": "redis:6379"
    }
  },
  "channel": {
    "namespaces": [
      { "name": "user", "presence": true },
      { "name": "gchat", "presence": true }
    ]
  }
}
CEOF
        ok "Сгенерирован docker/centrifugo/config.json с уникальными ключами."
    fi
    if [ "$DRY_RUN" -eq 1 ]; then
        echo -e "  ${C_DIM}[dry-run] запись ${SCRIPT_DIR}/.env${C_RESET}"
    else
        printf '%s\n' "$env_content" >"${SCRIPT_DIR}/.env"
        chmod 600 "${SCRIPT_DIR}/.env"
        mkdir -p "${SCRIPT_DIR}/uploads/avatars" "${SCRIPT_DIR}/uploads/posts" "${SCRIPT_DIR}/uploads/stories" "${SCRIPT_DIR}/uploads/chat" "${SCRIPT_DIR}/uploads/videos" "${SCRIPT_DIR}/uploads/voice" "${SCRIPT_DIR}/uploads/groups" "${SCRIPT_DIR}/storage/cache" "${SCRIPT_DIR}/storage/backups"
        chmod -R 775 "${SCRIPT_DIR}/uploads" "${SCRIPT_DIR}/storage" 2>/dev/null || true
    fi
    ok "Файл .env создан и защищён (chmod 600)."

    step_banner 3 "$total_steps" "Сборка и запуск контейнеров Docker Compose"
    if [ "$REMOVE_INSTALL_PHP" = "true" ] && [ -f "${SCRIPT_DIR}/install.php" ]; then
        run_cmd rm -f "${SCRIPT_DIR}/install.php"
        ok "Веб-установщик install.php удалён."
    fi

    local compose_args=(compose -f "${SCRIPT_DIR}/docker-compose.yml")
    if [ "$ENABLE_PMA" = "true" ]; then
        compose_args+=(--profile tools)
    fi
    if [ "$REALTIME_DRIVER" = "centrifugo" ]; then
        compose_args+=(--profile realtime)
    elif [ "$CACHE_DRIVER" = "redis" ]; then
        compose_args+=(--profile cache)
    fi
    run_root docker "${compose_args[@]}" build app
    run_root docker "${compose_args[@]}" run --rm --no-deps --user root app sh -ec "chown -R www-data:www-data uploads storage"
    compose_args+=(up -d --build)

    info "Собираем PHP-образ и запускаем MySQL 8.4 (при первом запуске занимает 1–3 минуты)..."
    run_root docker "${compose_args[@]}"
    ok "Контейнеры запущены."

    step_banner 4 "$total_steps" "Ожидание готовности базы данных и веб-сервера"
    if [ "$DRY_RUN" -eq 0 ]; then
        local attempts=0
        printf "  Ожидание старта MySQL и HTTP"
        while [ "$attempts" -lt 45 ]; do
            if curl -fsS "http://127.0.0.1:${APP_PORT}/login.php" >/dev/null 2>&1; then
                echo ""
                ok "Приложение «Пульс» отвечает на порту ${APP_PORT}!"
                break
            fi
            printf "."
            sleep 2
            attempts=$((attempts + 1))
        done
        if [ "$attempts" -ge 45 ]; then
            echo ""
            warn "Превышено время ожидания ответа HTTP. Проверьте логи: docker compose logs -f"
        fi
    else
        echo -e "  ${C_DIM}[dry-run] проверка http://127.0.0.1:${APP_PORT}/login.php${C_RESET}"
    fi

    step_banner 5 "$total_steps" "Настройка Reverse Proxy и SSL (при выборе)"
    if [ "$SETUP_PROXY" = "true" ] && [ -n "$SITE_DOMAIN" ]; then
        setup_host_nginx_proxy
        issue_ssl_cert "nginx"
    else
        info "Reverse Proxy не требуется — прямой доступ по порту ${APP_PORT}."
    fi

    step_banner 6 "$total_steps" "Cron-автоочистка и файрвол UFW"
    : # Docker scheduler
    setup_ufw_firewall
}

# ==============================================================================
#  ПОТОК 2: НАТИВНАЯ УСТАНОВКА (NGINX / APACHE + PHP + MARIADB)
# ==============================================================================

detect_php_fpm_socket() {
    local sock=""
    for s in /run/php/php*-fpm.sock /var/run/php/php*-fpm.sock /run/php-fpm/www.sock /var/run/php-fpm/php-fpm.sock; do
        if [ -S "$s" ]; then
            sock="$s"
            break
        fi
    done
    if [ -z "$sock" ]; then
        if [ "$PKG_MGR" = "apt" ]; then
            local ver
            ver="$(php -r 'echo PHP_MAJOR_VERSION.".".PHP_MINOR_VERSION;' 2>/dev/null || echo '8.2')"
            sock="/run/php/php${ver}-fpm.sock"
        else
            sock="/run/php-fpm/www.sock"
        fi
    fi
    echo "$sock"
}

install_native_packages() {
    pkg_update
    if [ "$PKG_MGR" = "apt" ]; then
        local web_pkgs=(nginx php-fpm)
        if [ "$INSTALL_MODE" = "native-apache" ]; then
            web_pkgs=(apache2 libapache2-mod-php)
        fi
        pkg_install "${web_pkgs[@]}" php-cli php-mysql php-mbstring php-gd php-xml php-curl php-zip mariadb-server curl rsync
        [ "$CACHE_DRIVER" = "redis" ] && pkg_install redis-server php-redis && run_root systemctl enable --now redis-server || true
    elif [ "$PKG_MGR" = "dnf" ]; then
        local web_pkgs=(nginx php-fpm)
        if [ "$INSTALL_MODE" = "native-apache" ]; then
            web_pkgs=(httpd php)
            WEB_USER="apache"
        fi
        pkg_install "${web_pkgs[@]}" php-cli php-mysqlnd php-mbstring php-gd php-xml php-zip mariadb-server curl rsync
        [ "$CACHE_DRIVER" = "redis" ] && pkg_install redis php-pecl-redis && run_root systemctl enable --now redis || true
    elif [ "$PKG_MGR" = "pacman" ]; then
        local web_pkgs=(nginx php-fpm)
        [ "$INSTALL_MODE" = "native-apache" ] && web_pkgs=(apache php-apache)
        pkg_install "${web_pkgs[@]}" php php-gd mariadb curl rsync
    fi
    ok "Необходимые системные пакеты установлены."
}

configure_native_php_ini() {
    local ini_body
    ini_body="$(cat <<'EOF'
file_uploads = On
upload_max_filesize = 28M
post_max_size = 36M
max_file_uploads = 10
memory_limit = 256M
display_errors = Off
log_errors = On
EOF
)"
    local written=0
    if [ "$DRY_RUN" -eq 1 ]; then
        echo -e "  ${C_DIM}[dry-run] настройка PHP upload_max_filesize=28M, post_max_size=36M${C_RESET}"
        return 0
    fi
    for d in /etc/php/*/fpm/conf.d /etc/php/*/apache2/conf.d /etc/php/*/cli/conf.d /etc/php.d /etc/php/conf.d; do
        if [ -d "$d" ]; then
            printf '%s\n' "$ini_body" | write_file_root "${d}/99-pulse.ini"
            written=1
        fi
    done
    [ "$written" -eq 1 ] && ok "Лимиты PHP (28M / 36M) применены."
}

setup_native_database() {
    if [ "$PKG_MGR" = "pacman" ] && [ ! -d /var/lib/mysql/mysql ] && [ "$DRY_RUN" -eq 0 ]; then
        run_root mariadb-install-db --user=mysql --basedir=/usr --datadir=/var/lib/mysql
    fi
    run_root systemctl enable --now mariadb || run_root systemctl enable --now mysql

    local sql_cmd="mysql"
    command -v mariadb >/dev/null 2>&1 && sql_cmd="mariadb"

    local safe_db safe_user safe_pass
    safe_db="$(echo "$DB_NAME" | tr -cd 'A-Za-z0-9_')"
    safe_user="$(echo "$DB_USER" | tr -cd 'A-Za-z0-9_')"
    safe_pass="$(printf "%s" "$DB_PASS" | sed "s/'/\\\\'/g")"

    if [ "$DRY_RUN" -eq 1 ]; then
        echo -e "  ${C_DIM}[dry-run] создание БД \`${safe_db}\` и пользователя '${safe_user}'@'localhost'${C_RESET}"
        echo -e "  ${C_DIM}[dry-run] импорт ${INSTALL_DIR}/database.sql${C_RESET}"
        return 0
    fi

    ${SUDO:+$SUDO }"$sql_cmd" <<EOF >>"$LOG_FILE" 2>&1
CREATE DATABASE IF NOT EXISTS \`${safe_db}\` CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci;
CREATE USER IF NOT EXISTS '${safe_user}'@'localhost' IDENTIFIED BY '${safe_pass}';
CREATE USER IF NOT EXISTS '${safe_user}'@'127.0.0.1' IDENTIFIED BY '${safe_pass}';
ALTER USER '${safe_user}'@'localhost' IDENTIFIED BY '${safe_pass}';
ALTER USER '${safe_user}'@'127.0.0.1' IDENTIFIED BY '${safe_pass}';
GRANT ALL PRIVILEGES ON \`${safe_db}\`.* TO '${safe_user}'@'localhost';
GRANT ALL PRIVILEGES ON \`${safe_db}\`.* TO '${safe_user}'@'127.0.0.1';
FLUSH PRIVILEGES;
EOF

    local has_users
    has_users="$(${SUDO:+$SUDO }"$sql_cmd" -Nse "SHOW TABLES FROM \`${safe_db}\` LIKE 'users';" 2>/dev/null || true)"
    if [ -z "$has_users" ]; then
        ${SUDO:+$SUDO }"$sql_cmd" "$safe_db" <"${INSTALL_DIR}/database.sql" >>"$LOG_FILE" 2>&1
        ok "База данных \`${safe_db}\` создана и схема database.sql импортирована."
    else
        warn "В базе \`${safe_db}\` уже есть таблица users — импорт database.sql пропущен (данные сохранены)."
    fi
}

write_native_config_php() {
    local eff_url
    eff_url="$(compute_effective_url)"
    local pretty_php="false"
    [ "$PRETTY_URLS" = "true" ] && pretty_php="true"

    write_file_root "${INSTALL_DIR}/config/config.php" <<EOF
<?php
// Сгенерировано установщиком Пульс v${SCRIPT_VERSION} ($(date '+%Y-%m-%d %H:%M:%S'))
return [
    'db_host'     => '$(php_escape "$DB_HOST")',
    'db_port'     => '$(php_escape "$DB_PORT")',
    'db_name'     => '$(php_escape "$DB_NAME")',
    'db_user'     => '$(php_escape "$DB_USER")',
    'db_pass'     => '$(php_escape "$DB_PASS")',
    'site_name'   => '$(php_escape "$SITE_NAME")',
    'site_url'    => '$(php_escape "$eff_url")',
    'pretty_urls' => ${pretty_php},
    'app_key'     => '$(php_escape "$APP_KEY")',
    'metrics_token' => '',
    'mail_driver' => '$(php_escape "$MAIL_DRIVER")',
    'smtp_host'   => '$(php_escape "$SMTP_HOST")',
    'smtp_port'   => $(printf '%d' "${SMTP_PORT:-587}"),
    'smtp_secure' => '$(php_escape "$SMTP_SECURE")',
    'smtp_user'   => '$(php_escape "$SMTP_USER")',
    'smtp_pass'   => '$(php_escape "$SMTP_PASS")',
    'mail_from'          => '$(php_escape "$MAIL_FROM")',
    'queue_driver'       => '$(php_escape "$QUEUE_DRIVER")',
    'cache_driver'       => '$(php_escape "$CACHE_DRIVER")',
    'redis_host'         => '127.0.0.1',
    'redis_port'         => 6379,
    'redis_pass'         => '',
    'storage_driver'     => 'local',
    'media_send_mode'    => '$( [ "$INSTALL_MODE" = "native-nginx" ] && echo x-accel || echo php )',
    's3_endpoint'        => '',
    's3_region'          => 'us-east-1',
    's3_bucket'          => '',
    's3_key'             => '',
    's3_secret'          => '',
    's3_public_url'      => '',
    'realtime_driver'    => '$(php_escape "$REALTIME_DRIVER")',
    'centrifugo_api_url' => 'http://127.0.0.1:${CENTRIFUGO_PORT}/api',
    'centrifugo_ws_url'  => '',
    'centrifugo_api_key' => '$(php_escape "$CENTRIFUGO_API_KEY")',
    'centrifugo_secret'  => '$(php_escape "$CENTRIFUGO_SECRET")',
    'vapid_public_key'   => '',
    'vapid_private_key'  => '',
    'vapid_subject'      => 'mailto:admin@pulse.local',
    'installed'          => true,
];
EOF
    run_root chown "${WEB_USER}:${WEB_USER}" "${INSTALL_DIR}/config/config.php"
    run_root chmod 640 "${INSTALL_DIR}/config/config.php"
    ok "Файл ${INSTALL_DIR}/config/config.php создан (права 640)."
}

configure_native_nginx() {
    local fpm_sock server_name conf_path link_path=""
    fpm_sock="$(detect_php_fpm_socket)"
    server_name="${SITE_DOMAIN:-_}"

    if [ -d /etc/nginx/sites-available ]; then
        conf_path="/etc/nginx/sites-available/pulse.conf"
        link_path="/etc/nginx/sites-enabled/pulse.conf"
    else
        conf_path="/etc/nginx/conf.d/pulse.conf"
    fi

    write_file_root "$conf_path" <<EOF
server {
    listen 80;
    server_name ${server_name};
    root ${INSTALL_DIR};
    index index.php;

    client_max_body_size 36M;

    # HTTP-заголовки безопасности
    add_header X-Frame-Options "DENY" always;
    add_header X-Content-Type-Options "nosniff" always;
    add_header Referrer-Policy "strict-origin-when-cross-origin" always;
    add_header Permissions-Policy "camera=(), geolocation=(), microphone=(self)" always;

    # Красивые URL (ЧПУ)
    rewrite ^/sitemap\.xml$ /sitemap.php last;
    rewrite "^/@([a-zA-Z0-9_]{3,32})/?$" /profile.php?u=\$1 last;
    rewrite ^/post/([0-9]+)/?$ /post.php?id=\$1 last;
    rewrite ^/tag/([^/]+)/?$ /explore.php?tag=\$1 last;
    rewrite "^/g/([a-zA-Z0-9_-]{3,48})/?$" /group.php?s=\$1 last;

    # Защищённая отдача приватных вложений через X-Accel-Redirect
    location ^~ /_protected_uploads/ {
        internal;
        alias ${INSTALL_DIR}/uploads/;
    }
    location ~ ^/uploads/(chat|voice)/ {
        deny all;
        return 403;
    }

    # Защита служебных директорий и файлов
    location ~ ^/(config|includes|vendor|bin|tests|migrations|cron|storage|docker|database\.sql|README\.md|Dockerfile|docker-compose\.yml|\.env|install\.sh|install\.conf) {
        deny all;
        return 403;
    }
    location ~* ^/uploads/.*\.php$ {
        deny all;
        return 403;
    }

    location / {
        try_files \$uri \$uri/ =404;
    }

    # Выделенный блок для SSE (без буферизации)
    location = /api/sse.php {
        include fastcgi_params;
        fastcgi_param SCRIPT_FILENAME \$document_root\$fastcgi_script_name;
        fastcgi_pass unix:${fpm_sock};
        fastcgi_buffering off;
        fastcgi_read_timeout 60s;
    }

    location ~ \.php$ {
        try_files \$uri =404;
        include fastcgi_params;
        fastcgi_param SCRIPT_FILENAME \$document_root\$fastcgi_script_name;
        fastcgi_pass unix:${fpm_sock};
    }

    location ~* \.(css|js|webp|jpg|jpeg|png|gif|svg|ico)$ {
        expires 14d;
        access_log off;
    }
}
EOF

    if [ -n "$link_path" ]; then
        run_root ln -sf "$conf_path" "$link_path"
        [ -f /etc/nginx/sites-enabled/default ] && run_root rm -f /etc/nginx/sites-enabled/default || true
    fi

    # Перезапускаем PHP-FPM и Nginx
    if [ "$DRY_RUN" -eq 0 ]; then
        local fpm_svc
        fpm_svc="$(systemctl list-unit-files --type=service 2>/dev/null | awk '/php.*fpm\.service/{print $1; exit}' || true)"
        [ -n "$fpm_svc" ] && run_root systemctl enable --now "$fpm_svc" && run_root systemctl reload "$fpm_svc" || true
    fi
    run_root nginx -t
    run_root systemctl enable --now nginx
    run_root systemctl reload nginx
    ok "Nginx + PHP-FPM настроены (${conf_path})."
}

configure_native_apache() {
    local server_name="${SITE_DOMAIN:-localhost}"
    if [ "$PKG_MGR" = "apt" ]; then
        run_root a2enmod rewrite headers
        write_file_root /etc/apache2/sites-available/pulse.conf <<EOF
<VirtualHost *:80>
    ServerName ${server_name}
    DocumentRoot ${INSTALL_DIR}

    <Directory ${INSTALL_DIR}>
        AllowOverride All
        Require all granted
    </Directory>

    ErrorLog \${APACHE_LOG_DIR}/pulse_error.log
    CustomLog \${APACHE_LOG_DIR}/pulse_access.log combined
</VirtualHost>
EOF
        run_root a2dissite 000-default.conf || true
        run_root a2ensite pulse.conf
        run_root systemctl enable --now apache2
        run_root systemctl reload apache2
        ok "Apache настроен (/etc/apache2/sites-available/pulse.conf)."
    else
        local conf_dir="/etc/httpd/conf.d"
        [ ! -d "$conf_dir" ] && conf_dir="/etc/httpd/conf/extra"
        write_file_root "${conf_dir}/pulse.conf" <<EOF
<VirtualHost *:80>
    ServerName ${server_name}
    DocumentRoot ${INSTALL_DIR}
    <Directory ${INSTALL_DIR}>
        AllowOverride All
        Require all granted
    </Directory>
</VirtualHost>
EOF
        run_root systemctl enable --now httpd
        run_root systemctl reload httpd
        ok "Apache (httpd) настроен (${conf_dir}/pulse.conf)."
    fi
}

install_natively() {
    local total_steps=7

    step_banner 1 "$total_steps" "Установка системных пакетов (PHP, MariaDB, веб-сервер)"
    install_native_packages
    configure_native_php_ini

    step_banner 2 "$total_steps" "Копирование файлов проекта в ${INSTALL_DIR}"
    run_root mkdir -p "$INSTALL_DIR"
    if [ "$SCRIPT_DIR" != "$INSTALL_DIR" ]; then
        run_root rsync -a --exclude='.git' --exclude='.env' --exclude='install.conf' --exclude='*.zip' "${SCRIPT_DIR}/" "${INSTALL_DIR}/"
    fi
    run_root mkdir -p "${INSTALL_DIR}/uploads/avatars" "${INSTALL_DIR}/uploads/posts" "${INSTALL_DIR}/uploads/stories" "${INSTALL_DIR}/uploads/chat" "${INSTALL_DIR}/uploads/videos" "${INSTALL_DIR}/uploads/voice" "${INSTALL_DIR}/uploads/groups" "${INSTALL_DIR}/storage/cache" "${INSTALL_DIR}/storage/backups"
    run_root chown -R "${WEB_USER}:${WEB_USER}" "${INSTALL_DIR}/uploads" "${INSTALL_DIR}/storage" "${INSTALL_DIR}/config"
    run_root chmod -R 775 "${INSTALL_DIR}/uploads" "${INSTALL_DIR}/storage"
    if [ "$REMOVE_INSTALL_PHP" = "true" ] && [ -f "${INSTALL_DIR}/install.php" ]; then
        run_root rm -f "${INSTALL_DIR}/install.php"
    fi
    ok "Файлы развёрнуты в ${INSTALL_DIR} с корректными правами доступа."

    step_banner 3 "$total_steps" "Инициализация MariaDB и импорт database.sql"
    setup_native_database

    step_banner 4 "$total_steps" "Запись config/config.php"
    write_native_config_php

    step_banner 5 "$total_steps" "Настройка веб-сервера ($(mode_ru "$INSTALL_MODE"))"
    if [ "$INSTALL_MODE" = "native-nginx" ]; then
        configure_native_nginx
    else
        configure_native_apache
    fi

    step_banner 6 "$total_steps" "Выпуск SSL-сертификата Let's Encrypt (при выборе)"
    if [ "$ENABLE_SSL" = "true" ] && [ -n "$SITE_DOMAIN" ]; then
        if [ "$INSTALL_MODE" = "native-nginx" ]; then
            issue_ssl_cert "nginx"
        else
            issue_ssl_cert "apache"
        fi
    else
        info "SSL не выбран — сайт работает по HTTP."
    fi

    step_banner 7 "$total_steps" "Cron-автоочистка и файрвол UFW"
    setup_cron_job
    setup_ufw_firewall
}

# ==============================================================================
#  ЗАПУСК УСТАНОВКИ И ИТОГОВЫЙ ЭКРАН
# ==============================================================================

execute_installation() {
    ensure_root_access
    : >"$LOG_FILE"
    log_msg "=== Start Pulse installation (mode=${INSTALL_MODE}, dry_run=${DRY_RUN}) ==="

    if [ "$INSTALL_MODE" = "docker" ]; then
        install_via_docker
    else
        install_natively
    fi

    local eff_url
    eff_url="$(compute_effective_url)"

    echo ""
    echo -e "${C_GREEN}${C_BOLD}╔══════════════════════════════════════════════════════════════════════════╗${C_RESET}"
    echo -e "${C_GREEN}${C_BOLD}║                 ✔ УСТАНОВКА «ПУЛЬС» УСПЕШНО ЗАВЕРШЕНА!                   ║${C_RESET}"
    echo -e "${C_GREEN}${C_BOLD}╚══════════════════════════════════════════════════════════════════════════╝${C_RESET}"
    echo ""
    echo -e "  ${C_WHITE}${C_BOLD}Адрес сайта:${C_RESET}       ${C_CYAN}${C_BOLD}${eff_url}${C_RESET}"
    echo -e "  ${C_WHITE}${C_BOLD}Регистрация:${C_RESET}       ${C_CYAN}${eff_url}/register.php${C_RESET}"
    echo -e "  ${C_DIM}                   (Первый зарегистрированный аккаунт станет администратором!)${C_RESET}"
    if [ "$INSTALL_MODE" = "docker" ] && [ "$ENABLE_PMA" = "true" ]; then
        echo -e "  ${C_WHITE}${C_BOLD}phpMyAdmin:${C_RESET}        ${C_CYAN}http://${SERVER_IP}:${PMA_PORT}${C_RESET}"
    fi
    echo ""
    echo -e "  ${C_WHITE}${C_BOLD}Реквизиты базы данных (сохраните в надёжном месте):${C_RESET}"
    echo -e "    База данных : ${C_YELLOW}${DB_NAME}${C_RESET}"
    echo -e "    Пользователь: ${C_YELLOW}${DB_USER}${C_RESET}"
    echo -e "    Пароль БД   : ${C_YELLOW}${DB_PASS}${C_RESET}"
    if [ "$INSTALL_MODE" = "docker" ]; then
        echo -e "    Root пароль : ${C_YELLOW}${DB_ROOT_PASS}${C_RESET}"
    fi
    echo ""
    echo -e "  ${C_DIM}Лог установки: ${LOG_FILE}${C_RESET}"
    if [ "$MAIL_DRIVER" = "log" ]; then
        local mail_log_path="${SCRIPT_DIR}/storage/mail.log"
        [ "$INSTALL_MODE" != "docker" ] && mail_log_path="${INSTALL_DIR}/storage/mail.log"
        echo -e "  ${C_DIM}Почта в режиме log — ссылки сброса/подтверждения пишутся в: ${mail_log_path}${C_RESET}"
    fi
    echo ""
}

# ==============================================================================
#  РЕЖИМ БЕЗОПАСНОГО ОБНОВЛЕНИЯ (--update)
# ==============================================================================

run_update() {
    draw_header
    echo -e "  ${C_CYAN}${C_BOLD}Безопасное обновление социальной сети «Пульс»${C_RESET}"
    echo -e "  ${C_DIM}────────────────────────────────────────────────────────────────────────${C_RESET}"
    ensure_root_access
    : >"$LOG_FILE"

    if [ -f "${SCRIPT_DIR}/.env" ] && [ -f "${SCRIPT_DIR}/docker-compose.yml" ] && command -v docker >/dev/null 2>&1; then
        step_banner 1 4 "Резервная копия базы данных (перед обновлением)"
        run_root docker exec pulse_app php /var/www/html/cron/backup.php 14 || return 1

        step_banner 2 4 "Пересборка и перезапуск Docker-контейнеров"
        local compose_args=(compose -f "${SCRIPT_DIR}/docker-compose.yml")
        grep -q '^REALTIME_DRIVER=centrifugo' "${SCRIPT_DIR}/.env" 2>/dev/null && compose_args+=(--profile realtime)
        grep -q '^CACHE_DRIVER=redis' "${SCRIPT_DIR}/.env" 2>/dev/null && compose_args+=(--profile cache)
        run_root docker "${compose_args[@]}" up -d --build

        step_banner 3 4 "Применение миграций базы данных (bin/migrate.php)"
        run_root docker exec pulse_app php /var/www/html/bin/migrate.php

        step_banner 4 4 "Пересборка минифицированной статики и проверка /health.php"
        run_root docker exec pulse_app php /var/www/html/cron/build_assets.php
        ok "Обновление Docker-стека успешно завершено (uploads/ и .env сохранены)!"
    else
        local target_dir="${INSTALL_DIR}"
        if [ -f "${SCRIPT_DIR}/config/config.php" ] && grep -q "'installed'.*true" "${SCRIPT_DIR}/config/config.php" 2>/dev/null; then
            target_dir="${SCRIPT_DIR}"
        fi
        step_banner 1 4 "Резервная копия базы данных"
        run_root php "${target_dir}/cron/backup.php" 14 || return 1

        step_banner 2 4 "Обновление файлов проекта (без перезаписи uploads/ и config.php)"
        if [ "$SCRIPT_DIR" != "$target_dir" ]; then
            run_root rsync -a --exclude='.git' --exclude='.env' --exclude='config/config.php' --exclude='uploads/' --exclude='storage/' --exclude='install.conf' --exclude='*.zip' "${SCRIPT_DIR}/" "${target_dir}/"
        fi

        step_banner 3 4 "Применение миграций базы данных (bin/migrate.php)"
        run_root php "${target_dir}/bin/migrate.php"

        step_banner 4 4 "Пересборка статики и перезапуск веб-сервера"
        run_root php "${target_dir}/cron/build_assets.php"
        systemctl is-active --quiet nginx 2>/dev/null && run_root systemctl reload nginx || true
        systemctl is-active --quiet apache2 2>/dev/null && run_root systemctl reload apache2 || true
        ok "Нативное обновление в ${target_dir} успешно завершено!"
    fi
}

# ==============================================================================
#  РЕЖИМ УДАЛЕНИЯ (--uninstall)
# ==============================================================================

run_uninstall() {
    draw_header
    echo -e "  ${C_RED}${C_BOLD}Удаление социальной сети «Пульс»${C_RESET}"
    echo -e "  ${C_DIM}────────────────────────────────────────────────────────────────────────${C_RESET}"
    ensure_root_access

    local confirm="false"
    ask_yn "Остановить сервисы и удалить конфиги веб-сервера / cron?" "false" confirm
    if [ "$confirm" != "true" ]; then
        info "Удаление отменено."
        exit 0
    fi

    if [ -f "${SCRIPT_DIR}/docker-compose.yml" ] && command -v docker >/dev/null 2>&1; then
        local wipe_db="false"
        ask_yn "Удалить также Docker-том с базой данных MySQL (ВСЕ ДАННЫЕ БУДУТ СТЁРТЫ)?" "false" wipe_db
        if [ "$wipe_db" = "true" ]; then
            run_root docker compose -f "${SCRIPT_DIR}/docker-compose.yml" --profile tools --profile realtime --profile cache down -v || true
        else
            run_root docker compose -f "${SCRIPT_DIR}/docker-compose.yml" --profile tools --profile realtime --profile cache down || true
        fi
        ok "Docker-контейнеры остановлены."
    fi

    [ -f /etc/cron.d/pulse-cleanup ] && run_root rm -f /etc/cron.d/pulse-cleanup && ok "Cron-задача удалена."
    [ -f /etc/nginx/sites-enabled/pulse.conf ] && run_root rm -f /etc/nginx/sites-enabled/pulse.conf /etc/nginx/sites-available/pulse.conf && run_root systemctl reload nginx || true
    [ -f /etc/nginx/conf.d/pulse.conf ] && run_root rm -f /etc/nginx/conf.d/pulse.conf && run_root systemctl reload nginx || true
    [ -f /etc/apache2/sites-enabled/pulse.conf ] && run_root a2dissite pulse.conf && run_root rm -f /etc/apache2/sites-available/pulse.conf && run_root systemctl reload apache2 || true

    ok "Очистка сервисов завершена. Файлы проекта в каталоге не удалены."
}

# ==============================================================================
#  СПРАВКА И ПАРСИНГ АРГУМЕНТОВ CLI
# ==============================================================================

show_help() {
    cat <<EOF
ПУЛЬС (Pulse Social Network) — интерактивный установщик v${SCRIPT_VERSION}

Использование:
  ./install.sh                    Запустить интерактивное меню (стиль archinstall)
  ./install.sh --defaults         Быстрая установка в Docker со всеми параметрами по умолчанию
  ./install.sh --config FILE      Автоустановка по сохранённому файлу профиля (install.conf)
  ./install.sh --dry-run          Тестовый прогон без изменения системы (можно совмещать с флагами выше)
  ./install.sh --update           Безопасное обновление (бэкап БД + миграции + статика + перезапуск)
  ./install.sh --uninstall        Остановить контейнеры и удалить конфиги Nginx/Apache/Cron
  ./install.sh --help             Показать эту справку

Примеры:
  sudo bash install.sh
  sudo bash install.sh --defaults
  sudo bash install.sh --config install.conf
  bash install.sh --defaults --dry-run
EOF
}

parse_args() {
    while [ $# -gt 0 ]; do
        case "$1" in
            --defaults)
                AUTO_DEFAULTS=1
                ;;
            --config)
                shift
                [ $# -gt 0 ] || { err "Укажите путь после --config"; exit 1; }
                LOAD_CONFIG_PATH="$1"
                AUTO_DEFAULTS=1
                ;;
            --dry-run)
                DRY_RUN=1
                ;;
            --update)
                UPDATE_MODE=1
                ;;
            --uninstall)
                UNINSTALL_MODE=1
                ;;
            -h|--help)
                show_help
                exit 0
                ;;
            *)
                err "Неизвестный аргумент: $1 (используйте --help)"
                exit 1
                ;;
        esac
        shift
    done
}

# --- Точка входа ---
main() {
    detect_system
    reset_defaults
    parse_args "$@"

    if [ "$UNINSTALL_MODE" -eq 1 ]; then
        run_uninstall
        exit 0
    fi

    if [ "$UPDATE_MODE" -eq 1 ]; then
        check_project_files
        run_update
        exit 0
    fi

    check_project_files

    if [ -n "$LOAD_CONFIG_PATH" ]; then
        load_config "$LOAD_CONFIG_PATH"
        confirm_and_install
        exit 0
    fi

    if [ "$AUTO_DEFAULTS" -eq 1 ]; then
        confirm_and_install
        exit 0
    fi

    main_menu
}

main "$@"
