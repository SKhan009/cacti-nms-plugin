#!/usr/bin/env bash
set -u
CACTI_ROOT="${1:-/usr/share/cacti}"
PLUGIN="$CACTI_ROOT/plugins/icct_nms"
SPOOL=/var/log/icct-nms/remote.ndjson
failed=0
pass() { printf '[PASS] %s\n' "$*"; }
warn() { printf '[WARN] %s\n' "$*"; }
fail() { printf '[FAIL] %s\n' "$*"; failed=1; }

[[ $EUID -eq 0 ]] || {
    echo 'Run with sudo/root.' >&2
    exit 1
}
[[ -f "$PLUGIN/INFO" ]] && pass "Plugin found: $PLUGIN" || fail "Plugin not found under $PLUGIN"
rsyslogd -N1 > /tmp/icct-rsyslog-check.$$ 2>&1 && pass 'rsyslog configuration validates' || {
    fail 'rsyslog configuration invalid'
    cat /tmp/icct-rsyslog-check.$$
}
rm -f /tmp/icct-rsyslog-check.$$ || true
systemctl is-active --quiet rsyslog && pass 'rsyslog service active' || fail 'rsyslog service inactive'
systemctl is-active --quiet icct-nms-syslog-worker && pass 'ICCT Syslog worker active' || fail 'ICCT Syslog worker inactive'
source "$(dirname "${BASH_SOURCE[0]}")/syslog_port.sh"
port=$(icct_syslog_port "$(icct_syslog_saved_port)") || exit 2
icct_syslog_owned_listener udp "$port" && pass "UDP $port listening" || fail "UDP $port not listening"
icct_syslog_owned_listener tcp "$port" && pass "TCP $port listening" || fail "TCP $port not listening"
[[ -f "$SPOOL" ]] && pass "Spool exists: $SPOOL" || fail "Spool missing: $SPOOL"
if [[ -f "$SPOOL" ]]; then
    stat -c 'Spool owner/mode: %U:%G %a, size=%s bytes, mtime=%y' "$SPOOL"
fi

echo
printf '%s\n' "--- Listener definitions / rulesets (ICCT port $port) ---"
grep -RniE 'imudp|imtcp|UDPServerRun|InputTCPServerRun|ruleset|icct-nms' /etc/rsyslog.conf /etc/rsyslog.d 2> /dev/null | head -n 120 || true

echo
printf '%s\n' '--- Firewall (active zones and rules; read-only) ---'
if command -v firewall-cmd > /dev/null && systemctl is-active --quiet firewalld; then
    firewall-cmd --list-all-zones
else
    echo 'firewalld not active; check any external firewall or ACL.'
fi

echo
printf '%s\n' '--- Actual device bindings, received record counts and worker heartbeat ---'
worker_pid=$(systemctl show icct-nms-syslog-worker -p MainPID --value)
runuser -u apache -- php "$PLUGIN/protocols/syslog/cli/syslog_status.php" --pid="${worker_pid:-0}" || fail 'Worker health or database status check failed'
echo 'No diagnostic Syslog messages were generated. Check real device traffic and compare sender IP with the saved device address.'

echo
printf '%s\n' '--- Worker journal (last 30 lines) ---'
journalctl -u icct-nms-syslog-worker -n 30 --no-pager || true

echo
printf '%s\n' '--- SELinux denials mentioning rsyslog/icct (if audit tools are present) ---'
if command -v ausearch > /dev/null 2>&1; then
    ausearch -m AVC,USER_AVC -ts recent 2> /dev/null | grep -Ei 'rsyslog|icct-nms|remote.ndjson' | tail -n 30 || true
else
    echo 'ausearch not installed; skipped.'
fi

exit "$failed"
