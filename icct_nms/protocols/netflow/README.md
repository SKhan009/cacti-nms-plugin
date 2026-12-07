# NetFlow / IPFIX

NetFlow follows the native Cacti data input → data source → graph → shared graph-alarm path. Saving an exporter manually or through a device type/network automation provisions ten graph templates sharing one multi-output data source. The native device template is **ICCT NMS - NetFlow Monitoring**; it can coexist with an existing device template.

The UDP receiver (nfcapd) and importer remain necessary: routers send flow records asynchronously. Cacti polls `metrics.php <host_id>` to measure imported records. Bandwidth and packet rates use the trailing five-minute window, in Mbps and packets/second. Flow, destination, port and SMB destination counts use the same window. Other outputs are SYN rates, collector availability and last-flow age. Sampling is applied by the decoder once.

Current Readings and device readings use the same saved sample returned to Cacti, with the report timestamp. Missing traffic is unknown, not an invented zero. Samples expire after twice the native data source step plus 30 seconds. Receiver waiting status also allows for exporter active timeout and capture rotation. No separate stale setting is required. Disabled devices and requests from the wrong poller do not collect.

Configure aggregate thresholds in Alarms → NetFlow / IPFIX — Graph data sources. Existing conversation-filtered rules and per-source anomaly detection remain because their scope cannot be represented by an aggregate RRD. Their events, acknowledgements and history are preserved. Traffic Breakdown and Traffic Records retain filtered analytics; the duplicate live SVG graph and version-specific preset switching are retired. Changing the wire format does not overwrite collector, port, sampling or interface settings.

Upgrade adds native objects without deleting exporter assignments, flow history or alarm history. Obsolete version presets are archived in metadata. Existing custom Cacti templates and operator-edited native templates are preserved.

## Verification

Run `tests/native_integration.php` and `tests/automation_integration.php` with explicit `--cacti-root` and `--database` arguments pointing to a marked disposable Cacti database. These exercise native provisioning, decoded traffic, graph rendering, alarm raise/unknown/recovery, freshness, and device type/network onboarding. `tests/integration.php` additionally accepts `--captures` for four-format wire captures. Never run these fixtures against production.

### Test local export on a RHEL collector

The optional local exporter measures traffic visible on one interface of the
collector itself. Use a dedicated Cacti test device with NetFlow v9, collector
address `127.0.0.1`, collector port `22066` and exporter address `127.0.0.77`.
Leave the remote exporter's assignment on its existing port.

Set `ICCT_NETFLOW_INTERFACE` in `/etc/sysconfig/icct-nms-local-exporter` to the
interface being tested. The VM default is `enp0s8`. The exporter sends to
loopback, and `ICCT_NETFLOW_LOCAL_PORT` defaults to `22066`.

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
