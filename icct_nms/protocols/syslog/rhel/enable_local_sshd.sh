#!/usr/bin/env bash
set -euo pipefail
[[ $EUID == 0 ]] || { echo 'Run as root.' >&2; exit 1; }
base=$(dirname "${BASH_SOURCE[0]}")
source "$base/syslog_port.sh"
mapfile -t ips < <(ip -o -4 addr show scope global | awk '{split($4,a,"/"); print a[1]}')
if [[ $# == 0 && ${#ips[@]} == 1 ]]; then
    address=${ips[0]}
elif [[ $# == 1 ]] && printf '%s\n' "${ips[@]}" | grep -Fxq -- "$1" && [[ "$1" =~ ^[0-9.]+$ ]]; then
    address=$1
else
    echo "Supply one local Cacti device address from: ${ips[*]}" >&2
    exit 2
fi
port=$(icct_syslog_port "$(icct_syslog_saved_port)")
icct_syslog_owned_listener tcp "$port" || { echo "Missing rsyslog TCP listener on $port"; exit 1; }
worker=$(systemctl show icct-nms-syslog-worker -p User --value)
runuser -u "${worker:-root}" -- php -r '
foreach (net_get_interfaces() as $nic)
    foreach ($nic["unicast"] ?? [] as $a)
        if (($a["address"] ?? "") === $argv[1]) exit(0);
exit(1);' "$address"
if [[ ! -s "$ICCT_SYSLOG_LOCAL" ]]; then
    bash "$base/enable_local_syslog_rhel.sh"
else
    rsyslogd -N1
    systemctl restart rsyslog
fi
file=/etc/icct-nms-local-sshd.ip
temp=$(mktemp "$file.XXXXXX")
trap 'rm -f "$temp"' EXIT
printf '%s\n' "$address" > "$temp"
chmod 0644 "$temp"
mv -Tf "$temp" "$file"
restorecon "$file"
systemctl restart icct-nms-syslog-worker
for service in rsyslog icct-nms-syslog-worker; do systemctl is-active "$service"; done
echo "Local sshd binding: $address. Enable Syslog TCP or Both on that device."
runuser -u "${worker:-root}" -- php "$base/../../../shared/tests/local_sshd_test.php" "$address"
