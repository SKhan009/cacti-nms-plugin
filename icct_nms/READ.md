# RHEL administrator commands for ICCT NMS

## Choose the host and Cacti path

Run collector commands on the RHEL host that runs Cacti. The RPM installation commonly uses `/usr/share/cacti`. Our RHEL VM uses `/var/www/html/cacti`. Set these variables once in the shell where you will run the commands.

```bash
CACTI_ROOT=/usr/share/cacti
PLUGIN="$CACTI_ROOT/plugins/icct_nms"
WEB_USER=apache
SYSLOG_DIR="$PLUGIN/protocols/syslog/rhel"
cat /etc/redhat-release
uname -m
sudo test -f "$CACTI_ROOT/include/cli_check.php" && echo "Cacti root found"
```

## Verify polling after installation or an interval change

```bash
sudo -u "$WEB_USER" php "$PLUGIN/installation/cli/check_polling.php"
sudo -u "$WEB_USER" php "$PLUGIN/protocols/netflow/cli/migrate_graphs.php"
```

Both commands are read-only without `--apply`. Check the operating-system schedule
against Cacti's **Cron/Daemon Interval**, and verify that **Poller Interval** divides
that interval. Check user crontabs and systemd/cactid as well as `/etc/cron.d`; do not
add a second scheduler. For example, a one-minute cron setting requires a one-minute
scheduler, even if an older package installed a five-minute cron entry.

SNMP, interface and neighbor observations follow the native poller. SSH and serial
workers reread the current poller interval while running. NTP and NetFlow graph
freshness uses the effective cadence: the first base poll at or beyond the native
data-source step. Existing RRD resolution and history remain intact; changing the
base poller interval alone does not change a five-minute RRD into a one-minute RRD.
Verify data-source profiles, poller-cache steps and RRD heartbeats when changing
stored resolution. A heartbeat shorter than the actual collection interval creates
unknown values regardless of the display freshness window.

Port, hardware, identity, parameter and fault observations allow two current polling
cycles before becoming unavailable for live status. Collector and installation-service
heartbeats allow three cycles. These windows have no fixed 60/120/600-second floor.
Map, topology and FCAPS graph readings use each native data source's effective cadence;
a missing latest sample never falls back to an older healthy map value. Historical
views retain their recorded timestamps, and missing samples never clear an active alarm.

Release deployment protects existing code directories as well as new files. Code is
root-owned on privileged installation; runtime MIB storage, generated queries and
uploads retain worker ownership. Local credentials are excluded from release copying.
Use the installation readiness checks to verify access and SELinux on each collector.

NetFlow/IPFIX, Syslog and trap receivers listen continuously. Capture rotation,
service heartbeat and NetFlow's five-minute analysis window are separate from
graph polling and must not be mistaken for hardcoded polling intervals.

Older NetFlow sources may still have 10 fields while the current template has 19.
Installing PHP code alone does not extend their RRD files. Follow the maintenance
procedure in [NetFlow RRD upgrades](protocols/netflow/README.md#upgrade-an-existing-netflow-rrd),
then verify timestamps advance and graph items bind to the new fields. Never delete
historical RRDs to resolve this mismatch.

## Install or upgrade offline

**Complete installer with RPMs.** Extract the entire ZIP outside the web root and open a shell in the directory containing `install.py`. Use a release matching the target OS and architecture. The RHEL 9.8 ARM64 archive targets `aarch64`. The plan verifies the release and its local media. Review the plan before running install.

```bash
sudo find icct_nms/installation/bundles/media -name bundle.json -print
sudo /usr/bin/python3 install.py --cacti-root "$CACTI_ROOT" --web-user "$WEB_USER" --plan
sudo /usr/bin/python3 install.py --cacti-root "$CACTI_ROOT" --web-user "$WEB_USER"
```

**Source-only release with prerequisites already installed.** From the extracted ZIP use the following alternative. It provisions services, including the Syslog port runner, using the installed tools.

```bash
sudo /usr/bin/python3 install.py --cacti-root "$CACTI_ROOT" --web-user "$WEB_USER" --no-packages --plan
sudo /usr/bin/python3 install.py --cacti-root "$CACTI_ROOT" --web-user "$WEB_USER" --no-packages
```

**Plugin files already deployed.** Use one applicable setup command. The first uses installed dependencies. The second uses a verified base bundle mounted at the example path. Save the installation check after setup.

```bash
sudo /usr/bin/python3 "$PLUGIN/installation/cli/setup.py" install --cacti-root "$CACTI_ROOT" --web-user "$WEB_USER" --no-packages
# Alternative with a separate local RPM bundle
sudo /usr/bin/python3 "$PLUGIN/installation/cli/setup.py" install --cacti-root "$CACTI_ROOT" --web-user "$WEB_USER" --bundle /media/icct-packages
sudo php "$PLUGIN/installation/cli/check.php" --save
```

## Syslog receiver, port editing and local logs

**Add Device.** Enter the device's numeric IP and choose its collector in Basic Information. In Protocol Config, add and enable Syslog, select the transport, severity levels, facilities and optional keywords, then save. The read-only source IP follows the device address.

**Automation.** Enable Syslog in the Device Type assigned to the discovery network. Newly added devices inherit that type's settings. A reviewed device can opt out. Edit an existing device directly to change its filters.

**Check reception.** Configure each device to forward from its inventory IP to the assigned collector's receiver port. Send a distinct message from each device that matches its filters and check **Device View → Syslog** and the CSV export. If devices share an IP on one collector, use distinct filters. When filters overlap, the oldest eligible device receives the message.

On an existing collector, the receiver installer sets up rsyslog, the importer and the offline port runner. Use **Presets → Protocols → Syslog → Receiver port → Save** for subsequent port changes. Device senders must use the chosen port.

```bash
sudo env WEB_USER="$WEB_USER" bash "$SYSLOG_DIR/install_syslog_rhel.sh" "$CACTI_ROOT"
```

To set a port from the shell, substitute a port permitted by the host’s SELinux and firewall policies. If this host manages its firewall and both transports should be opened, add `OPEN_FIREWALL=1` to this command.

```bash
sudo env WEB_USER="$WEB_USER" SYSLOG_PORT=20514 bash "$SYSLOG_DIR/install_syslog_rhel.sh" "$CACTI_ROOT"
```

To collect the collector’s own OS messages, configure its device binding for loopback TCP, then enable local forwarding.

```bash
sudo bash "$SYSLOG_DIR/enable_local_syslog_rhel.sh"
```

**Verify reception.** The diagnostic sends a tagged UDP test message. Use the device’s Syslog history to confirm the expected sender, severity and facility.

```bash
sudo rsyslogd -N1
sudo systemctl is-active rsyslog icct-nms-syslog-worker icct-nms-package-runner.timer
sudo cat /etc/icct-nms-syslog-port
sudo ss -ltunp
sudo bash "$SYSLOG_DIR/diagnose_syslog_rhel.sh" "$CACTI_ROOT"
sudo tail -n 5 /var/log/icct-nms/remote.ndjson
sudo journalctl -u icct-nms-syslog-worker -n 30 --no-pager
```

**Repair the runner.** Choose the first command for Syslog port management using installed prerequisites. Choose the second for full package management when verified media is installed. The full runner expects a root-owned media directory with mode 0700. Check the runner journal if a Presets save stays queued.

```bash
sudo /usr/bin/python3 "$PLUGIN/installation/cli/package_runner.py" provision --cacti-root "$CACTI_ROOT" --web-user "$WEB_USER" --syslog-only
# Alternative with complete installed media
sudo /usr/bin/python3 "$PLUGIN/installation/cli/package_runner.py" provision --cacti-root "$CACTI_ROOT" --web-user "$WEB_USER" --no-packages
sudo journalctl -u icct-nms-package-runner.service -n 30 --no-pager
```

## Optional protocol services

Run the section for the feature you use. Replace example paths, addresses, accounts and origins with the values configured at your site.

**SNMP traps.** Supply the private receiver authorization file and the intended listener address. Loopback receives local tests. For remote traps use the collector’s reachable address.

```bash
sudo bash "$PLUGIN/protocols/snmp/traps/rhel/install_traps_rhel.sh" "$CACTI_ROOT" /path/to/receiver-authorizations.conf udp:127.0.0.1:162
sudo journalctl -u icct-nms-trap-worker.service -n 30 --no-pager
# Restart after changing worker settings
sudo systemctl restart icct-nms-trap-worker.service
```

**NetFlow.** Install nfdump and nfcapd from the approved offline media first. This script takes the plugin directory.

```bash
sudo bash "$PLUGIN/protocols/netflow/rhel/install_netflow_rhel.sh" "$PLUGIN"
sudo systemctl status icct-nms-netflow.service --no-pager
```

**NTP over SSH.** On the monitored RHEL device, copy the plugin’s `installation/cli/ntp_access.py` there and run the following from its directory. Use the SSH account saved for that device. The helper provisions the limited chrony read permissions.

```bash
sudo /usr/bin/python3 ntp_access.py install --user monitoring_account
```

**SSH broker.** For a complete release with the native Guacamole bundle, supply the site’s HTTPS origin during installation. To configure an already installed plugin separately, use the second command with its verified native bundle.

```bash
sudo /usr/bin/python3 install.py --cacti-root "$CACTI_ROOT" --ssh-origin https://nms.example.org
# Alternative for an existing installation
sudo /usr/bin/python3 "$PLUGIN/protocols/ssh/configure.py" --cacti-path "$CACTI_ROOT" --origin https://nms.example.org --web-user "$WEB_USER" --web-group apache --poller-id 1 --native-bundle /media/guacamole-native
```

**Discovery, location and diagnostics.** Standard setup writes units for the selected Cacti path. To enable existing discovery and location units or check collector diagnostics:

```bash
sudo systemctl daemon-reload
sudo systemctl enable --now icct-nms-discovery.service icct-nms-location.service
sudo systemctl status icct-nms-discovery.service icct-nms-location.service icct-nms-diagnostics.service --no-pager
```

**MIB simulator on a test collector.**

```bash
sudo bash "$PLUGIN/protocols/snmp/mibs/simulator/install_rhel.sh" "$WEB_USER"
sudo journalctl -u icct-nms-mib-simulator.service -n 30 --no-pager
```

## Package preparation and connected installations

Build the base RPM bundle on a connected build host matching the offline target’s release and architecture. On a connected collector, the explicit online setup command uses configured repositories. The native install command takes a previously verified native bundle.

```bash
# Connected build host
sudo /usr/bin/python3 "$PLUGIN/installation/cli/setup.py" bundle --bundle /tmp/icct-packages
# Connected collector only
sudo /usr/bin/python3 "$PLUGIN/installation/cli/setup.py" install --cacti-root "$CACTI_ROOT" --online
# Collector with a local native bundle
sudo /usr/bin/python3 "$PLUGIN/installation/cli/native.py" install --bundle /media/guacamole-native --web-group apache
```

See the [installation guide](installation/README.md) for release building, component prerequisites, and installation checks.
