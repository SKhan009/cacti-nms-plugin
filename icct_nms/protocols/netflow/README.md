# NetFlow / IPFIX

NetFlow follows the native Cacti data input → data source → graph → shared graph-alarm path. Saving an exporter manually or through a device type/network automation provisions ten graph templates sharing one multi-output data source. The native device template is **ICCT NMS - NetFlow Monitoring**; it can coexist with an existing device template.

The UDP receiver (nfcapd) and importer remain necessary: routers send flow records asynchronously. Cacti polls `metrics.php <host_id>` to measure imported records. Bandwidth and packet rates use the trailing five-minute window, in Mbps and packets/second. Flow, destination, port and SMB destination counts use the same window. Other outputs are SYN rates, collector availability and last-flow age. Sampling is applied by the decoder once.

Current Readings and device readings use the same saved sample returned to Cacti, with the report timestamp. Missing traffic is unknown, not an invented zero. Samples expire after twice the native data source step plus 30 seconds. Receiver waiting status also allows for exporter active timeout and capture rotation. No separate stale setting is required. Disabled devices and requests from the wrong poller do not collect.

Configure aggregate thresholds in Alarms → NetFlow / IPFIX — Graph data sources. Existing conversation-filtered rules and per-source anomaly detection remain because their scope cannot be represented by an aggregate RRD. Their events, acknowledgements and history are preserved. Traffic Breakdown and Traffic Records retain filtered analytics; the duplicate live SVG graph and version-specific preset switching are retired. Changing the wire format does not overwrite collector, port, sampling or interface settings.

Upgrade adds native objects without deleting exporter assignments, flow history or alarm history. Obsolete version presets are archived in metadata. Existing custom Cacti templates and operator-edited native templates are preserved.

## Verification

Run `tests/native_integration.php` and `tests/automation_integration.php` with explicit `--cacti-root` and `--database` arguments pointing to a marked disposable Cacti database. These exercise native provisioning, decoded traffic, graph rendering, alarm raise/unknown/recovery, freshness, and device type/network onboarding. `tests/integration.php` additionally accepts `--captures` for four-format wire captures. Never run these fixtures against production.

### Test local export on a RHEL collector

The optional local exporter measures traffic visible on a selected interface
of the collector itself. Save NetFlow v9 in the dedicated Cacti device's Protocol
Config. Collector Address must resolve to a local IPv4 address. Collector Port
sets the UDP destination. Exporter Source IP must be local and is the source
used by the replay tool. Existing remote exporter assignments remain separate.

Set these values in `/etc/sysconfig/icct-nms-local-exporter` using the installed
Cacti root, numeric device ID and interface from this server:

```ini
ICCT_NETFLOW_CACTI_ROOT=/usr/share/cacti
ICCT_NETFLOW_HOST_ID=2
ICCT_NETFLOW_INTERFACE=enp0s31f6
```

The service reads the saved NetFlow settings when it starts. Restart it
after saving changes to the address, port, source or format.

Run from the installed plugin's `protocols/netflow/rhel` directory:

```sh
sudo install -D -m 0755 local_exporter.sh /usr/local/libexec/icct-nms-local-exporter.sh
sudo install -m 0644 icct-nms-local-exporter.service /etc/systemd/system/
sudo systemctl daemon-reload
sudo systemctl restart icct-nms-local-exporter.service
```

Generate normal traffic on the chosen interface and check the test device
after a capture rotation and a Cacti poll. For a remote device, configure its
actual NetFlow exporter to send to the collector's reachable address. Local
export does not measure traffic on the remote device.
