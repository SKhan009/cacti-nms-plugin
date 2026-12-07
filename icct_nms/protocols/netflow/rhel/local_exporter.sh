#!/bin/bash
# Capture this Linux host's interface traffic with installed nfdump tools.
# Runtime-only files; no packet payloads and no historical replay after restart.
set -eu
capture_dir=/run/icct-nms-local-exporter
interface=${ICCT_NETFLOW_INTERFACE:-enp0s8}
port=${ICCT_NETFLOW_LOCAL_PORT:-22066}

if [[ ! "$interface" =~ ^[[:alnum:]_.:-]+$ || ! -d "/sys/class/net/$interface" ]]; then
    printf 'Capture interface %s is unavailable. Set ICCT_NETFLOW_INTERFACE in the local exporter service.\n' "$interface" >&2
    exit 1
fi
if [[ ! "$port" =~ ^[1-9][0-9]{0,4}$ ]] || (( port > 65535 )); then
    printf 'ICCT_NETFLOW_LOCAL_PORT must be between 1 and 65535.\n' >&2
    exit 1
fi
for binary in /usr/bin/nfpcapd /usr/bin/nfreplay; do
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
        /usr/bin/nfreplay -4 -H 127.0.0.1 -p "$port" -S 127.0.0.77 -v 9 -r "$capture_file"
        rm -- "$capture_file"
    done
    sleep 3 &
    wait $! || true
done
exit 1
