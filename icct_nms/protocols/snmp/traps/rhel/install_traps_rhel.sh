#!/usr/bin/env bash
set -euo pipefail
export PATH="${PATH:-/usr/bin:/bin}:/usr/local/sbin:/usr/local/bin:/usr/sbin:/sbin"
trap_binary=$(command -v snmptrapd || true)
php_binary=${PHP_BINARY:-$(command -v php || true)}

# The authorization file is supplied by the collector administrator from local configuration.
if [[ $# != 3 || $EUID != 0 ]]; then
    printf 'Usage: sudo %s CACTI_ROOT AUTHORIZATION_FILE NET_SNMP_LISTENER\n' "$0" >&2
    exit 2
fi

cacti_root=$(realpath "$1")
authorization=$(realpath "$2")
listener=$3
endpoint='udp:[0-9.]+:[0-9]+|udp6:\[[0-9a-fA-F:]+\]:[0-9]+'
if [[ ! $cacti_root =~ ^/[a-zA-Z0-9_/.-]+$ ||
    ! $listener =~ ^($endpoint)(,($endpoint))*$ ||
    ! -r "$authorization" ||
    ! -x "$trap_binary" ||
    ! -x "$php_binary" ||
    ! -r "$cacti_root/plugins/icct_nms/protocols/syslog/cli/syslog_worker.php" ]]; then
    echo 'Provide a local Cacti installation, an authorization file, Net-SNMP, PHP and an explicit UDP listener.' >&2
    exit 2
fi
if ! grep -Ei '^[[:space:]]*auth(Community|User)[[:space:]]' "$authorization" >/dev/null ||
    grep -Ei '^[[:space:]]*(disableAuthorization|include|traphandle|forward|agentAddress|logOption|format|outputOption)' "$authorization" >/dev/null; then
    echo 'Use explicit authCommunity or authUser entries in a dedicated receiver authorization file.' >&2
    exit 2
fi
web_user=${ICCT_WEB_USER:-${WEB_USER:-apache}}
web_group=${ICCT_WEB_GROUP:-$(id -gn "$web_user")}
install -d -m 0750 -o root -g "$web_group" /var/log/icct-nms
install -d -m 0700 /etc/icct-nms/traps
# The web configuration tree may be labeled httpd_sys_content_t on RHEL.
# Keep the daemon's generated file under the Net-SNMP configuration tree.
receiver_dir=/etc/snmp/icct-nms-traps
install -d -m 0700 -o root -g root "$receiver_dir"
saved_auth=/etc/icct-nms/traps/authorized-senders
if [[ "$authorization" != "$saved_auth" ]]; then
    install -m 0600 "$authorization" "$saved_auth"
fi
config_tmp=$(mktemp "$receiver_dir/.snmptrapd.XXXXXXXX")
trap 'rm -f "$config_tmp"' EXIT
{
    cat "$saved_auth"
    printf '\n'
    cat <<'FORMAT'
# Keep v1 enterprise and trap type separate from the receiver's observed network peer.
format1 ICCT-TRAP-V1 %t %b\t%N\t%w\t%q\t%a\t%V\t%v\n
format2 ICCT-TRAP %t %b\t%V\t%v\n
FORMAT
} > "$config_tmp"
mv -f "$config_tmp" "$receiver_dir/snmptrapd.conf"
if [[ ! -e /var/log/icct-nms/traps.log ]]; then
    install -m 0640 -o root -g "$web_group" /dev/null /var/log/icct-nms/traps.log
fi
cat > /etc/systemd/system/icct-nms-trap-receiver.service <<EOF
[Unit]
Description=ICCT NMS SNMP notification receiver
Wants=network-online.target
After=network-online.target

[Service]
Environment=MIBS=
Environment=SNMPCONFPATH=$receiver_dir
StateDirectory=icct-nms-traps
Environment=SNMP_PERSISTENT_DIR=/var/lib/icct-nms-traps
# ICCT NMS reads the spool directly, so the receiver does not need AgentX registration.
ExecStart=$trap_binary -X -f -n -On -Ox -Oe -Ih --hexOutputLength=0 -A -Lf /var/log/icct-nms/traps.log $listener
Restart=on-failure
UMask=0027
NoNewPrivileges=true
PrivateTmp=true
ProtectHome=true

[Install]
WantedBy=multi-user.target
EOF
cat > /etc/systemd/system/icct-nms-trap-worker.service <<EOF
[Unit]
Description=ICCT NMS SNMP notification ingestion
After=mariadb.service icct-nms-trap-receiver.service
Requires=icct-nms-trap-receiver.service

[Service]
User=$web_user
Group=$web_group
ExecStart=$php_binary $cacti_root/plugins/icct_nms/protocols/syslog/cli/syslog_worker.php --file=/var/log/icct-nms/traps.log --traps --follow
Restart=on-failure
RestartSec=2
NoNewPrivileges=true
PrivateTmp=true
ProtectHome=true

[Install]
WantedBy=multi-user.target
EOF
cat > /etc/logrotate.d/icct-nms-traps <<EOF
/var/log/icct-nms/traps.log {
    daily
    maxsize 100M
    rotate 14
    missingok
    notifempty
    compress
    delaycompress
    create 0640 root $web_group
    postrotate
        /usr/bin/systemctl kill -s HUP icct-nms-trap-receiver.service
    endscript
}
EOF
printf '%s\n' "$listener" > /etc/icct-nms/traps/listener
chmod 0600 /etc/icct-nms/traps/listener
if command -v restorecon >/dev/null 2>&1; then
    restorecon -RF "$receiver_dir" /etc/logrotate.d/icct-nms-traps /etc/icct-nms/traps /var/log/icct-nms /etc/systemd/system/icct-nms-trap-{receiver,worker}.service
fi
systemd-analyze verify /etc/systemd/system/icct-nms-trap-{receiver,worker}.service
systemctl daemon-reload
systemctl enable icct-nms-trap-{receiver,worker}.service
start_offset=$(stat -c %s /var/log/icct-nms/traps.log)
systemctl restart icct-nms-trap-receiver.service icct-nms-trap-worker.service
# snmptrapd can stay active even when it rejects every notification.
for attempt in {1..20}; do
    if tail -c "+$((start_offset + 1))" /var/log/icct-nms/traps.log | grep -F 'NET-SNMP version' | grep -v 'Stopped' >/dev/null; then
        break
    fi
    sleep 0.1
done
if tail -c "+$((start_offset + 1))" /var/log/icct-nms/traps.log | grep -i '^Warning: no access control information configured' >/dev/null; then
    echo "Trap receiver could not load sender authorization. Check $receiver_dir/snmptrapd.conf and its SELinux context." >&2
    exit 1
fi
systemctl is-active icct-nms-trap-receiver.service icct-nms-trap-worker.service
