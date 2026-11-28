#!/usr/bin/env bash
set -Eeuo pipefail

# Nothing this script writes should be readable by other users,
# including plain dumps before they are encrypted.
umask 077

backed_up="${1:-}"
started_at="$(date -u +%FT%TZ)"
state_dir="/var/lib/guppi"
status_file="${state_dir}/backup-${backed_up}.json"

case "$backed_up" in
    database | files) ;;
    *)
        echo "Pass database or files." >&2
        exit 2
        ;;
esac

# Until the settings are read there is no way to send an alert,
# so a failure this early is at least recorded in the status.
record_early_failure() {
    local status=$?

    [ "$status" -eq 0 ] && return 0

    mkdir -p "$state_dir"

    printf '{"backed_up":"%s","result":"failed","started_at":"%s","finished_at":"%s","file":"","size":0,"reason":"%s","failed_destinations":[]}\n' \
        "$backed_up" "$started_at" "$(date -u +%FT%TZ)" "The backup settings could not be read. Run guppi backup:install." > "$status_file"

    chmod 644 "$status_file"
}

trap record_early_failure EXIT

# Settings and secrets written by "guppi backup:install". They
# are exported so rclone can read its remotes from them.
set -a
source /etc/guppi/backup.env
set +a

stamp="$(date -u +%Y%m%dT%H%M%SZ)"
today="$(date -u +%F)"
this_month="$(date -u +%Y-%m)"
local_dir="${BACKUP_LOCAL_DIR}/${backed_up}"
heartbeat_variable="HEARTBEAT_URL_${backed_up^^}"
heartbeat_url="${!heartbeat_variable:-}"
failed_destinations=()
failure_reason=""
file=""

exec 9> "/run/lock/guppi-backup-${backed_up}.lock"

if ! flock -n 9; then
    echo "A ${backed_up} backup is already running, so this run was skipped." >&2
    exit 0
fi

escape_for_curl() {
    local value="${1//\\/\\\\}"

    printf '%s' "${value//\"/\\\"}"
}

send_alert() {
    local subject="$1"
    local body="$2"

    [ -n "${ALERT_SMTP_URL:-}" ] && [ -n "${ALERT_RECIPIENTS:-}" ] || return 0

    local message credentials
    message="$(mktemp)"
    credentials="$(mktemp)"

    {
        echo "From: ${ALERT_FROM}"
        echo "To: ${ALERT_RECIPIENTS// /, }"
        echo "Subject: ${subject}"
        echo "Date: $(date -R)"
        echo "Content-Type: text/plain; charset=utf-8"
        echo
        echo "$body"
    } > "$message"

    # A config file keeps the SMTP password out of the process list. Its quoted
    # values treat backslashes and quotes specially, so both are escaped.
    printf 'user = "%s"\n' "$(escape_for_curl "${ALERT_SMTP_USERNAME}:${ALERT_SMTP_PASSWORD}")" > "$credentials"

    local recipients=()

    for recipient in $ALERT_RECIPIENTS; do
        recipients+=(--mail-rcpt "$recipient")
    done

    # Mail servers reject bare line feeds, so --crlf turns
    # them into the line endings SMTP expects.
    if ! curl --silent --show-error --ssl-reqd --crlf --max-time 60 --url "$ALERT_SMTP_URL" \
        --config "$credentials" --mail-from "$ALERT_FROM" "${recipients[@]}" --upload-file "$message"; then
        echo "Could not send the alert email “${subject}”." >&2
    fi

    rm -f "$message" "$credentials"
}

ping_heartbeat() {
    [ -n "$heartbeat_url" ] || return 0

    curl --silent --show-error --max-time 10 --retry 3 "${heartbeat_url}${1}" > /dev/null || true
}

write_status() {
    local result="$1"
    local size=0
    local written=""

    if [ -n "$file" ] && [ -f "$file" ]; then
        size="$(stat -c %s "$file")"
        written="$(basename "$file")"
    fi

    jq -n \
        --arg backed_up "$backed_up" \
        --arg result "$result" \
        --arg started_at "$started_at" \
        --arg finished_at "$(date -u +%FT%TZ)" \
        --arg file "$written" \
        --argjson size "$size" \
        --arg failed "${failed_destinations[*]:-}" \
        --arg reason "$failure_reason" \
        '{backed_up: $backed_up, result: $result, started_at: $started_at, finished_at: $finished_at, file: $file, size: $size, reason: $reason, failed_destinations: ($failed | split(" ") | map(select(. != "")))}' \
        > "${status_file}.new"

    chmod 644 "${status_file}.new"
    mv "${status_file}.new" "$status_file"
}

fail() {
    failure_reason="$1"
    exit 1
}

# Runs however the script ends, including on an unset variable
# or a failed command, so every failure is reported.
on_exit() {
    local status=$?

    rm -f "${local_dir}"/*.partial "${local_dir}"/*.partial.zst

    [ "$status" -eq 0 ] && return 0

    failure_reason="${failure_reason:-A step stopped with an error. Run journalctl -u guppi-backup-${backed_up} on the server for details.}"

    write_status failed || true
    ping_heartbeat /fail
    send_alert "Backup failed on $(hostname)" "The ${backed_up} backup that started at ${started_at} failed. ${failure_reason}"
}

trap on_exit EXIT

ensure_free_space() {
    local free_megabytes
    free_megabytes="$(df -Pm "$BACKUP_LOCAL_DIR" | awk 'NR == 2 {print $4}')"

    if [ "$free_megabytes" -lt "$BACKUP_MINIMUM_FREE_MEGABYTES" ]; then
        fail "Only ${free_megabytes} MB of disk is free, and backups need at least ${BACKUP_MINIMUM_FREE_MEGABYTES} MB."
    fi
}

dump_database() {
    local target="$1"
    local compressed="${target}.zst"

    docker exec "$MYSQL_CONTAINER" sh -c 'MYSQL_PWD="$MYSQL_ROOT_PASSWORD" exec mysqldump --user=root --single-transaction --quick --routines --triggers --events --no-tablespaces --set-gtid-purged=OFF "$MYSQL_DATABASE"' \
        | zstd -q -T0 > "$compressed"

    if ! zstd -dc "$compressed" | tail -c 200 | grep -q 'Dump completed'; then
        fail "mysqldump stopped before the end of the database."
    fi

    age --recipient "$BACKUP_PUBLIC_KEY" < "$compressed" > "$target"

    rm -f "$compressed"
}

archive_volumes() {
    local target="$1"
    local paths=()

    for volume in $BACKUP_VOLUMES; do
        local mountpoint
        mountpoint="$(docker volume inspect --format '{{ .Mountpoint }}' "$volume")"
        paths+=("${mountpoint#/}")
    done

    # GNU tar exits with 1 when a file changes while it
    # is read, which is normal for a live volume.
    { tar --create --file - --directory / --warning=no-file-changed --ignore-failed-read "${paths[@]}" || [ "$?" -eq 1 ]; } \
        | zstd -q -T0 \
        | age --recipient "$BACKUP_PUBLIC_KEY" > "$target"
}

# Each destination keeps its own markers, so while one is down the others
# still get only one daily and one monthly copy, instead of a locked
# copy every hour that nobody can delete until its lock runs out.
marker() {
    echo "${state_dir}/last-${1}-${backed_up}-${2}"
}

copies_for() {
    local destination="$1"

    if [ "$backed_up" = "database" ]; then
        echo hourly
    fi

    # Daily and monthly database copies go out with the first backup that
    # succeeds each day and month, so one failed run never loses them.
    # Files only run daily, so every files backup is a daily copy.
    if [ "$backed_up" = "files" ] || [ "$(cat "$(marker daily "$destination")" 2> /dev/null)" != "$today" ]; then
        echo daily
    fi

    if [ "$(cat "$(marker monthly "$destination")" 2> /dev/null)" != "$this_month" ]; then
        echo monthly
    fi
}

lock_period() {
    local days_variable="BACKUP_KEEP_${1^^}_DAYS"

    echo "${!days_variable}d"
}

remember_uploaded_copies() {
    local destination="$1"
    shift

    for copy in "$@"; do
        case "$copy" in
            daily) echo "$today" > "$(marker daily "$destination")" ;;
            monthly) echo "$this_month" > "$(marker monthly "$destination")" ;;
        esac
    done
}

upload() {
    local name
    name="$(basename "$file")"

    for destination in $BACKUP_DESTINATIONS; do
        local bucket_variable="BACKUP_${destination}_BUCKET"
        local uploaded=true
        local copies
        mapfile -t copies < <(copies_for "$destination")

        # Each copy is remembered as soon as it is uploaded, so one refused copy
        # never sends a fresh locked copy of the others every hour.
        for copy in "${copies[@]}"; do
            if rclone copyto "$file" "${destination}:${!bucket_variable}/${copy}/${backed_up}/${name}" \
                --s3-no-check-bucket --s3-object-lock-mode COMPLIANCE --s3-object-lock-retain-until-date "$(lock_period "$copy")" \
                --retries 5 --low-level-retries 10 --timeout 5m --contimeout 30s --quiet; then
                remember_uploaded_copies "$destination" "$copy"
            else
                uploaded=false
            fi
        done

        if [ "$uploaded" = false ]; then
            failed_destinations+=("$destination")
        fi
    done
}

warn_if_much_smaller() {
    local size="$1"

    [ -f "$status_file" ] || return 0

    local previous_size
    previous_size="$(jq -r '.size // 0' "$status_file")"

    if [ "$previous_size" -gt 0 ] && [ "$size" -lt $((previous_size / 2)) ]; then
        send_alert "Backup much smaller than usual on $(hostname)" "The ${backed_up} backup is ${size} bytes, and the last one was ${previous_size} bytes. Check that nothing is missing."
    fi
}

keep_latest_on_server() {
    find "$local_dir" -maxdepth 1 -name '*.age' -type f -printf '%T@ %p\n' \
        | sort -rn \
        | tail -n "+$((BACKUP_KEEP_ON_SERVER + 1))" \
        | cut -d' ' -f2- \
        | xargs -r -d '\n' rm -f
}

mkdir -p "$local_dir" "$state_dir"
ensure_free_space
ping_heartbeat /start

case "$backed_up" in
    database)
        file="${local_dir}/${BACKUP_NAME}-database-${stamp}.sql.zst.age"
        dump_database "${file}.partial"
        ;;
    files)
        [ -n "$BACKUP_VOLUMES" ] || { echo "No volumes to back up."; exit 0; }
        file="${local_dir}/${BACKUP_NAME}-files-${stamp}.tar.zst.age"
        archive_volumes "${file}.partial"
        ;;
    *)
        fail "Guppi doesn’t back up anything called ${backed_up}. Pass database or files."
        ;;
esac

mv "${file}.partial" "$file"

warn_if_much_smaller "$(stat -c %s "$file")"

upload

keep_latest_on_server

if [ "${#failed_destinations[@]}" -gt 0 ]; then
    trap - EXIT

    if [ "${failed_destinations[*]}" = "$(echo $BACKUP_DESTINATIONS)" ]; then
        failure_reason="It could not be uploaded anywhere. It is kept on the server at ${file}."
        write_status failed
        ping_heartbeat /fail
        send_alert "Backup failed on $(hostname)" "The ${backed_up} backup that started at ${started_at} could not be uploaded anywhere. It is kept on the server at ${file}."
    else
        write_status partial
        ping_heartbeat /fail
        send_alert "Backup only partly uploaded on $(hostname)" "The ${backed_up} backup could not be uploaded to ${failed_destinations[*]}. It is kept on the server at ${file}."
    fi

    exit 1
fi

write_status succeeded
ping_heartbeat ""

echo "Backed up ${backed_up} to ${BACKUP_DESTINATIONS}."
