#!/usr/bin/env bash
set -euo pipefail

usage() {
    printf '%s\n' 'Użycie: ./dev-start.sh [--dry-run]   (development)' \
        '        ./prod-start.sh [--dry-run]  (produkcja)' \
        'Uruchamiaj z głównego katalogu repozytorium.' \
        'Wymaga ścieżki do docker-compose wyszukiwarki: SEARCH_COMPOSE_FILE_DEV (dev) lub SEARCH_COMPOSE_FILE_PROD (prod) (ew. SEARCH_COMPOSE_FILE).'
}

mode=''
dry_run=false
for argument in "$@"; do
    case "$argument" in
        dev|prod)
            if [[ -n "$mode" ]]; then usage >&2; exit 2; fi
            mode="$argument"
            ;;
        --dry-run) dry_run=true ;;
        --help|-h) usage; exit 0 ;;
        *) usage >&2; exit 2 ;;
    esac
done
# Development by default, regardless of APP_ENV in the calling shell; prod-start.sh passes prod.
if [[ -z "$mode" ]]; then
    mode=dev
fi
for file in docker-compose.yml docker-compose.prod.yml; do
    if [[ ! -f "$file" ]]; then
        printf 'Brak pliku %s. Uruchom skrypt z głównego katalogu repozytorium.\n' "$file" >&2
        exit 1
    fi
done

env_file="${DEV_START_ENV_FILE:-.env}"

read_env_key() {
    local key="$1"
    if [[ ! -f "$env_file" ]]; then
        return 0
    fi
    local line
    line="$(grep -E "^[[:space:]]*${key}=" "$env_file" | tail -n 1 || true)"
    if [[ -z "$line" ]]; then
        return 0
    fi
    local value="${line#*=}"
    value="${value%$'\r'}"
    value="${value#\"}"
    value="${value%\"}"
    value="${value#\'}"
    value="${value%\'}"
    printf '%s' "$value"
}

save_env_key() {
    local key="$1"
    local value="$2"
    if [[ -f "$env_file" ]] && grep -qE "^[[:space:]]*${key}=" "$env_file"; then
        local tmp_file
        tmp_file="$(mktemp "${env_file}.XXXXXX")"
        awk -v k="$key" -v v="$value" '
            BEGIN { replaced = 0 }
            $0 ~ "^[[:space:]]*" k "=" {
                print k "=" v
                replaced = 1
                next
            }
            { print }
            END {
                if (!replaced) print k "=" v
            }
        ' "$env_file" > "$tmp_file"
        mv "$tmp_file" "$env_file"
    else
        printf '\n%s=%s\n' "$key" "$value" >> "$env_file"
    fi
}

if [[ "$mode" == prod ]]; then
    search_var='SEARCH_COMPOSE_FILE_PROD'
    search_compose_file="${SEARCH_COMPOSE_FILE_PROD:-}"
else
    search_var='SEARCH_COMPOSE_FILE_DEV'
    search_compose_file="${SEARCH_COMPOSE_FILE_DEV:-}"
fi

if [[ -z "$search_compose_file" ]]; then
    search_compose_file="$(read_env_key "$search_var")"
fi
if [[ -z "$search_compose_file" ]]; then
    search_compose_file="${COMPOSE_FILE_PATH:-}"
fi
if [[ -z "$search_compose_file" ]]; then
    search_compose_file="$(read_env_key 'COMPOSE_FILE_PATH')"
fi
if [[ -z "$search_compose_file" ]]; then
    search_compose_file="${SEARCH_COMPOSE_FILE:-}"
fi
if [[ -z "$search_compose_file" ]]; then
    search_compose_file="$(read_env_key 'SEARCH_COMPOSE_FILE')"
fi

resolve_compose_file() {
    local raw="$1"
    if [[ -d "$raw" || "$raw" == */ ]]; then
        printf '%s/docker-compose.yml' "${raw%/}"
        return 0
    fi
    printf '%s' "$raw"
}

if [[ -n "$search_compose_file" ]]; then
    search_compose_file="$(resolve_compose_file "$search_compose_file")"
fi

if [[ -z "$search_compose_file" ]]; then
    if [[ -t 0 ]] && ! "$dry_run"; then
        printf 'Brak ustawionej zmiennej COMPOSE_FILE_PATH ani %s dla trybu %s.\n' "$search_var" "$mode" >&2
        printf 'Podaj ścieżkę do katalogu lub pliku docker-compose.yml wyszukiwarki (szukaj): ' >&2
        read -r entered_path
        resolved_path="$(resolve_compose_file "$entered_path")"
        if [[ -z "$entered_path" || ! -f "$resolved_path" ]]; then
            printf 'Błąd: podana ścieżka nie istnieje lub nie zawiera docker-compose.yml: %s\n' "$entered_path" >&2
            exit 1
        fi
        search_compose_file="$resolved_path"
        save_env_key 'COMPOSE_FILE_PATH' "$entered_path"
        printf 'Zapisano COMPOSE_FILE_PATH w %s.\n' "$env_file"
    else
        printf 'Błąd: brak ustawionej ścieżki wyszukiwarki (COMPOSE_FILE_PATH lub %s) dla trybu %s.\n' "$search_var" "$mode" >&2
        printf 'Ustaw COMPOSE_FILE_PATH='\''../szukaj/'\'' w .env (lub w środowisku) i uruchom ponownie.\n' >&2
        exit 1
    fi
fi

if [[ ! -f "$search_compose_file" ]]; then
    printf 'Błąd: plik %s wskazany przez %s nie istnieje.\n' "$search_compose_file" "$search_var" >&2
    exit 1
fi

# The selected mode wins over the calling shell and the environment file read by Compose.
# Mail always uses MAIL_DSN from the environment (an external SMTP, also in dev).
export APP_ENV="$mode"
# Rootless Docker maps container UID 0 to the host user; on rootful Docker UID 0 would be real root.
default_app_id=1000
default_nginx_worker=nginx
security_options="$(docker info --format '{{.SecurityOptions}}' 2>/dev/null || true)"
if [[ "$security_options" == *rootless* ]]; then
    default_app_id=0
    default_nginx_worker=root
fi
export APP_UID="${APP_UID:-$default_app_id}"
export APP_GID="${APP_GID:-$default_app_id}"
export NGINX_WORKER_USER="${NGINX_WORKER_USER:-$default_nginx_worker}"
# Rootless Docker: no sudo needed — the user daemon socket is used directly (DOCKER_HOST or rootless context).
compose=(docker compose -f docker-compose.yml)
if [[ "$mode" == prod ]]; then compose+=(-f docker-compose.prod.yml); fi
run() {
    if "$dry_run"; then
        printf '%q ' "$@"
        printf '\n'
    else
        "$@"
    fi
}

printf 'Tryb: %s\n' "$mode"
printf 'Wyszukiwarka (%s): %s\n' "$search_var" "$search_compose_file"
run docker compose -f "$search_compose_file" up -d
run "${compose[@]}" up -d app
if ! "$dry_run"; then
    # The app exits early when configuration or migrations fail; nginx would then retry a missing host.
    sleep "${DEV_START_APP_WAIT:-2}"
    if ! "${compose[@]}" ps --status running --services | grep -qx app; then
        printf '%s\n' 'Kontener app nie działa (najczęściej błąd składni pliku środowiska lub migracji).' \
            'Kod przyczyny: docker compose logs --tail=20 app' >&2
        exit 1
    fi
fi
# Do not recreate nginx or change its ports/volumes. Refresh the upstream after app starts.
run "${compose[@]}" up -d --no-deps --no-recreate nginx
if "$dry_run"; then
    run "${compose[@]}" exec -T nginx nginx -s reload
else
    reloaded=false
    for attempt in {1..10}; do
        if "${compose[@]}" exec -T nginx nginx -s reload; then
            reloaded=true
            break
        fi
        sleep 1
    done
    if ! "$reloaded"; then
        printf '%s\n' 'Nie udało się przeładować Nginxa. Kontenery nie zostały usunięte.' >&2
        exit 1
    fi
fi
app_port="${APP_PORT:-8181}"
if ! "$dry_run"; then
    # Compose may take the port from the environment file, so ask for the published one.
    published_address="$("${compose[@]}" port nginx 80 2>/dev/null || true)"
    if [[ -n "$published_address" ]]; then
        app_port="${published_address##*:}"
    fi
fi
printf 'Aplikacja: http://localhost:%s\n' "$app_port"
