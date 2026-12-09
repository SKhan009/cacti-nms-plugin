#!/bin/bash
# Capture this Linux host's interface traffic with installed nfdump tools.
# Runtime-only files; no packet payloads and no historical replay after restart.
set -eu
capture_dir=/run/icct-nms-local-exporter
interface=${ICCT_NETFLOW_INTERFACE:-}
cacti_root=${ICCT_NETFLOW_CACTI_ROOT:-}
host_id=${ICCT_NETFLOW_HOST_ID:-}
if [[ ! "$interface" =~ ^[[:alnum:]_.:-]+$ || "$interface" == lo ||
        ! -d "/sys/class/net/$interface" ]]; then
    printf 'Set ICCT_NETFLOW_INTERFACE to an available non-loopback capture interface.\n' >&2
    exit 1
fi
if [[ "$cacti_root" != /* || ! "$host_id" =~ ^[1-9][0-9]{0,7}$ ]]; then
    printf 'Set ICCT_NETFLOW_CACTI_ROOT and ICCT_NETFLOW_HOST_ID to the installed Cacti root and device ID.\n' >&2
    exit 1
fi
config_script="$cacti_root/plugins/icct_nms/protocols/netflow/cli/local_exporter_config.php"
assignment_file="$capture_dir/assignment"
if [[ "${1:-}" == --prepare ]]; then
    web_user=${ICCT_NETFLOW_WEB_USER:-apache}
    [[ "$(id -u "$web_user")" != 0 ]] || { echo 'Use the unprivileged Cacti account.' >&2; exit 1; }
    assignment=$(/usr/sbin/runuser -u "$web_user" -- /usr/bin/php "$config_script" "$host_id")
elif [[ -f "$assignment_file" ]]; then
    assignment=$(cat "$assignment_file")
else
    assignment=$(/usr/bin/php "$config_script" "$host_id")
fi
address_pattern='([0-9]{1,3}\.){3}[0-9]{1,3}'
if [[ ! "$assignment" =~ ^$address_pattern$'\t'[0-9]{1,5}$'\t'$address_pattern$ ]]; then
    printf 'Cacti did not return a valid local NetFlow exporter configuration. Check the Cacti log and service permissions.\n' >&2
    exit 1
fi
IFS=$'\t' read -r destination port source <<< "$assignment"
if (( 10#$port < 1 || 10#$port > 65535 )); then
    printf 'Cacti returned an invalid local NetFlow exporter port.\n' >&2
    exit 1
fi
if [[ "${1:-}" == --prepare ]]; then
    umask 077
    tmp=$(mktemp "$capture_dir/assignment.XXXXXX")
    trap 'rm -f -- "$tmp"' EXIT
    printf '%s\n' "$assignment" > "$tmp"
    mv -f -- "$tmp" "$assignment_file"
    exit 0
fi
for address in "$destination" "$source"; do
    route=$(/usr/sbin/ip -4 route get "$address")
    if [[ "$route" != 'local '* ]]; then
        printf 'Saved NetFlow address %s is not local to this collector.\n' "$address" >&2
        exit 1
    fi
done
for binary in /usr/bin/nfpcapd /usr/bin/nfdump /usr/bin/python3; do
    if [[ ! -x "$binary" ]]; then
        printf 'Missing exporter executable: %s\n' "$binary" >&2
        exit 1
    fi
done
/usr/bin/nfpcapd -i "$interface" -w "$capture_dir" -t 15 -e 30,10 -s 128 -B 65536 -b 4 &
capture_pid=$!
trap 'kill "$capture_pid" 2>/dev/null || true; wait "$capture_pid" 2>/dev/null || true' EXIT
trap 'exit 0' TERM INT
while kill -0 "$capture_pid" 2>/dev/null; do
    for capture_file in "$capture_dir"/nfcapd.*; do
        capture_name=${capture_file##*/}
        [[ "$capture_name" =~ ^nfcapd\.[0-9]{12,14}$ ]] || continue
        /usr/bin/python3 "$cacti_root/plugins/icct_nms/protocols/netflow/cli/local_export.py" \
            --interface "$interface" --destination "$destination" --source "$source" --port "$port" "$capture_file"
        rm -- "$capture_file"
    done
    sleep 3 &
    wait $! || true
done
exit 1
