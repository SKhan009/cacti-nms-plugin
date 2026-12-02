#!/usr/bin/env bash
# Run as root on each RHEL Cacti server that needs to browse ICCT peers.
# This does not advertise the server or change firewall rules.
set -euo pipefail
[[ $EUID -eq 0 ]] || { echo 'Run this script with sudo.' >&2; exit 1; }
for binary in /usr/bin/avahi-browse /usr/bin/timeout; do
    [[ -x "$binary" ]] || { echo 'Install avahi, avahi-tools and coreutils first.' >&2; exit 1; }
done
systemctl enable --now avahi-daemon
if command -v selinuxenabled >/dev/null && selinuxenabled; then
    # -P also repairs a runtime-only setting, making it survive the next boot.
    setsebool -P httpd_dbus_avahi on
fi
systemctl is-enabled --quiet avahi-daemon
systemctl is-active --quiet avahi-daemon
echo 'Cacti can browse Avahi services. Peers must advertise _icct-nms._tcp on the same multicast network.'
