# NetFlow / IPFIX

## Automatic setup

Device setup now reads the native Cacti device address and assigned poller hostname/name. Destination address and UDP port are prefilled from the native collector/existing listener, then editable per device. Explicit saved destinations persist; exporter identity remains native Cacti. Newly provisioned listeners start on UDP 2055. UDP uses nfcapd; TCP uses the bundled Python IPFIX stream receiver. TCP supports IPFIX only, while NetFlow v5/v7/v9 remain UDP. The version dropdown defaults to Auto-detect; an explicit version validates imported records. TCP plus a legacy NetFlow version is rejected. The NetFlow version dropdown displays the observed format without a duplicate detected-format field. TCP selection restricts the version to IPFIX. There are no exporter-IP, timeout, sampling or prefix overrides. Router export configuration remains a router-side prerequisite. A Cacti hostname must resolve to one IPv4 address or be a numeric IPv4/IPv6 address; unresolved or ambiguous identities block collection rather than selecting another address.

Flow version and sampling displays use actual exporter observations. No manually supplied sampling factor is multiplied into counters. Unreported sampling remains labelled unreported. Freshness uses the native data-source interval and capture rotation allowance rather than editable exporter timeouts.

Interface networks are detected automatically from fresh Cacti port observations. Only discovered physical network ports appear; software loopbacks, VLANs, tunnels, hardware-only connectors and placeholder rows are excluded using the same classification as Port Config. Explicit LAN/WAN/Internet interface labels take precedence; otherwise exclusively private interface addresses infer a likely LAN. Conflicting labels, mixed/private-public addresses, public addresses alone, and absent/stale evidence remain Unclassified. The UI displays the reason, with no role overrides. SNMP IPv4 address/index/mask tables and available Linux interface addresses supply the evidence. A private-address WAN requires an identifying device interface label; private addressing is an inference, not proof of a network boundary. Previously saved manual roles are ignored. NetFlow shows the existing Port Config monitoring and shared port-alarm state, with links to configuration and history; no duplicate alarm rules are created. Down-state alarms require an enabled saved port rule, and stale or changed identities remain unknown. New flows use current evidence; saving refreshes historical scope without changing counters.

The VM migration preserves capture ports, flow counts and byte totals; its local helper uses its actual loopback source address instead of a manually overridden source. Native Cacti graphs and shared alarms remain in use. NetFlow's Save button is scoped to its form so unrelated protocol validation does not block it.

NetFlow follows the native Cacti data input → data source → graph → shared graph-alarm path. Saving a device or onboarding it through device type/network automation provisions ten graph templates sharing one multi-output data source. The native device template is **ICCT NMS - NetFlow Monitoring**; it can coexist with an existing device template.

The UDP receiver (nfcapd) and importer remain necessary: routers send flow records asynchronously. Cacti polls `metrics.php <host_id>` to measure imported records. Bandwidth and packet rates use the trailing five-minute window, in Mbps and packets/second. Flow, destination, port and SMB destination counts use the same window. Other outputs are SYN rates, collector availability and last-flow age. Sampling is applied by the decoder once.

Current Readings and device readings use the completed RRD AVERAGE interval, with its timestamp; consolidated counts can be fractional. Missing traffic is unknown, not an invented zero. Samples expire after twice the native data source step plus 30 seconds. Receiver waiting status allows at least 240 seconds for capture rotation. No separate stale setting is required. Disabled devices and requests from the wrong poller do not collect.

The optional **ICCT NMS - NetFlow Traffic Summary** graph uses the existing shared RRD. It shows bandwidth over the selected graph range, latest, average, and peak interval Mbps, average packets per second, and the latest archived flow count. Select it in the NetFlow graph templates for a protocol or Device Type preset, or add it to an existing device in Cacti. The graph comes with no automatic alarm rule.

Configure aggregate thresholds in Alarms → NetFlow / IPFIX — Graph data sources. Existing conversation-filtered rules and per-source anomaly detection remain because their scope cannot be represented by an aggregate RRD. Their events, acknowledgements and history are preserved. Traffic Breakdown and Traffic Records retain filtered analytics; the duplicate live SVG graph and version-specific preset switching are retired. Wire format is detected from received exports.

Upgrade adds native objects without deleting exporter assignments, flow history or alarm history. Obsolete version presets are archived in metadata. Existing custom Cacti templates and operator-edited native templates are preserved.

## Verification

Run `tests/native_integration.php` and `tests/automation_integration.php` with explicit `--cacti-root` and `--database` arguments pointing to a marked disposable Cacti database. These exercise native provisioning, decoded traffic, graph rendering, alarm raise/unknown/recovery, freshness, and device type/network onboarding. `tests/integration.php` additionally accepts `--captures` for four-format wire captures. Never run these fixtures against production.

### Test local export on a RHEL collector

The optional local exporter measures traffic visible on a selected interface
of the collector itself. Save NetFlow v9 in the dedicated Cacti device's Protocol
Config. Collector Address must resolve to a local IPv4 address. Collector Port
sets the UDP destination. Exporter Source IP must be local and is the source
used by the local exporter. Existing remote exporter assignments remain separate.

Set these values in `/etc/sysconfig/icct-nms-local-exporter` using the installed
Cacti root, numeric device ID and interface from this server:

```ini
ICCT_NETFLOW_CACTI_ROOT=/usr/share/cacti
ICCT_NETFLOW_HOST_ID=2
ICCT_NETFLOW_INTERFACE=enp0s31f6
```

The service prepares its saved settings as the Cacti web account before entering
the restricted capture process. This avoids the Cacti log permission failure
being interpreted as an IP address. The capture process validates the prepared
configuration before using it. Restart the service after saving changes to the
address, port, source or format.

Full setup with `--no-packages` refreshes the helper and unit of an already-installed
exporter when this environment file exists, retaining its settings and backing up
changed files. It does not enable a previously disabled exporter. Legacy helpers
with hardcoded interface/destination settings need this explicit configuration
first. Application-only installation does not change OS services.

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

## Interface traffic attribution

The device NetFlow view uses a single Time range filter per tab. Flow records retain the input/output interface indexes and source/destination endpoints for investigation. The reporting service can match interface indexes for callers that supply them. Incoming matches flow `input_if`, outgoing matches `output_if`, and both counts a record matching both indexes once.

Exporters must export the monitored interface's traffic with ingress/egress indexes matching IF-MIB. Missing or zero indexes do not get assigned to an interface. With no matching flows the view explains that export coverage and indexes need checking. Historical records retain the exporter index; an interface reindex/reuse requires care when interpreting older data.

Read-only regression checks: `tests/interface_filter_test.php`, `../../shared/tests/topology_interfaces_test.php` and `../../shared/tests/netflow_refresh_test.js` (Node.js).

## BLR traffic reports and anomaly evidence

NetFlow now has separate Current Readings, Top Hosts, Protocols, Applications, Conversations, Over-utilization, Traffic Records and Alarms / Anomalies tabs. Each report tab uses its selected Time range. Ranking bars show share of all matching bytes, with packets, flows and average Mbps over the selected range. CSV reports preserve the same criteria and include the period and interface; the anomaly CSV includes the complete matching event history (the screen shows the latest 100).

Over-utilization combines top source/destination hosts, protocols, applications and conversations with an explicit largest-contributor summary. The current monitored-port peak comes from the Cacti RRD. Historical flow averages and five-minute alert thresholds are labelled separately; long flow records are still attributed to their end time, so burst timing depends on exporter timeout settings.

Cacti readings cover scan, SYN/distributed-SYN, SMB/RPC propagation, UDP and ICMP/ICMPv6 peaks and port utilization. Defaults are 10,000 UDP packets/s and 1,000 ICMP packets/s averaged over five minutes. Adjust graph-backed thresholds under device Alarms for the actual network. Administrator-provided malicious IP indicators (maximum 500 IPv4/IPv6 addresses) flag matching source/destination conversations. Empty indicators disable that check. Changes are protected by the existing rule lock and a separate indicator revision. No external feed is fetched.

Findings reuse persistent events, severity, acknowledgement/shared alarm integration and freshness-aware recovery. All anomaly findings remain device-wide. A suspicious flow pattern or indicator match is evidence for investigation, not confirmed endpoint infection or comprehensive malware detection. Application names still depend on exporter metadata; service-port inference stays explicitly labelled.

Validation: `tests/detection_test.php`, `tests/interface_filter_test.php`, `tests/worker_config_test.php`, and the shared `netflow_refresh_test.js` and `topology_interfaces_test.php` checks. Database-backed wire-format integration tests require the marked disposable Cacti database described above.


## IPFIX over TCP

`cli/ipfix_tcp.py` is supervised by the existing NetFlow worker on the selected TCP port. Listener keys and capture directories separate TCP and UDP even when the port number is identical. Only configured exporter source addresses are accepted. Templates are scoped to a connection and observation domain and discarded on reconnect. Template withdrawals, variable-length and enterprise fields, fragmented/coalesced messages and the full 65,535-byte message length are handled. Unknown enterprise fields are skipped; supported application IDs/names are retained.

The receiver supports IPv4/IPv6 endpoint records with octetDeltaCount/packetDeltaCount, ingress/egress ifIndex, protocol/ports, TCP flags and absolute seconds/milliseconds/NTP timestamps, export-time deltas or system-init/uptime timestamps. Missing required counters/timestamps are reported as errors rather than synthesized. Counters are exporter-observed values: scoped sampling metadata is retained only in session memory and no sampling expansion is applied by this TCP decoder. Sampling-derived traffic estimates and arbitrary vendor extensions are not implemented. UDP decoding remains unchanged.

Decoded TCP messages are atomically written and fsynced before import. Existing SQL transactions, payload deduplication, reporting, graphs and anomaly handling process these spool files; successfully imported files are removed. TCP acknowledgements are transport acknowledgements, not SQL commit acknowledgements. Limits: 64 simultaneous clients, one active connection per exporter, 4,096 templates/options scopes per connection, 1,024 fields per template, 256 MiB pending spool per exporter, 300-second header idle timeout and 30-second message completion timeout. Errors appear in the listener log and recent decode errors in collector state. No TLS is added by this change.

Validation: `python3 tests/ipfix_tcp_test.py` exercises wire framing, connection/template isolation, withdrawals, IPv4/IPv6, variable fields, malformed input and maximum message size.


## Interface attribution and port correlation

The local Linux capture exporter now serializes v9 records with the captured NIC's current OS/IF-MIB index. Local source/destination ownership establishes outgoing/incoming direction; forwarded or ambiguous traffic retains unknown indexes. The collector does not assign arbitrary ports to incoming remote records. Existing records with 0/0 remain unchanged.

LAN/WAN trends describe the observed interface role, not proof that both endpoints belong to the same network. A single reported LAN interface with the other index omitted is classified as observed LAN traffic. A nonzero unknown peer interface remains unclassified; a WAN role takes precedence. Coverage in the NetFlow tab reports missing indexes, unclassified records and actual exporter application identity separately from port-based estimates.

The NetFlow graph alarm presets include monitored-port utilization (default 90 percent). Enabled Port Config rules and matching interface names gate evaluation. Fresh valid SNMP directional rates and reported capacity trigger port findings; matching flow records from the same SNMP sample window provide top source IPs. Missing/reset counters never clear a port finding. Fresh below-threshold samples permit recovery even if no new flows arrived. Findings enter the common alarm journal and are linked from NetFlow's physical-port table; the selected-port report also shows link and utilization alarm state. Disabling a port stops new evaluation and does not claim recovery of a previous incident.

Application identity still requires exporter metadata. Malicious-IP and suspicious-pattern findings are not confirmed infections; no IDS/EDR source has been configured. Hardware exporter format acceptance remains a deployment task. Detailed records retain the existing 30-day retention policy.

## Native query and RRD synchronization

Saving NetFlow associates **ICCT NMS - NetFlow Measurements** in Cacti Data Queries and links the native NetFlow graphs. The query has one stable device aggregate index; it does not replace the SNMP interface query. The multi-output collection script continues to use one shared device RRD. Upgrading its data sources preserves existing archives. The NetFlow device template also includes the query association. Query XML is installed under `resource/script_queries/icct_nms/netflow.xml` through the plugin lifecycle; deploy the plugin and resource to the assigned collector.

Latest numeric readings are read through Cacti's RRD fetch API using the same AVERAGE consolidation as the native graphs. No numeric value is substituted from the saved poller snapshot. Configuration/freshness guards still hide stale or previous-configuration readings. Graph threshold alarms already use the shared RRD reader. Flow rankings, conversations, filtered reports, and detection evidence remain in the flow database; RRD does not preserve endpoint identity. Devices that have completed graph alarm migration evaluate numeric thresholds from Cacti RRDs. Flow records remain available as investigation evidence.

Verification: `tests/rrd_sample_test.php` checks timestamp alignment, zero/unknown values and stale samples; `tests/native_sync_integration.php` requires a marked disposable Cacti database and exercises query discovery, graph associations, one script source, repeat-safe provisioning, RRD-only current readings and graph rendering.

## Selection-driven activation

Selecting a native NetFlow graph template, creating one through Cacti, or running its associated data query now uses the same validated setup path as Protocol Config when the device has no NetFlow assignment. Exporter identity and collector settings derive from the Cacti device/poller; existing settings and disabled states are preserved. The shared query hook retains SNMP observation invalidation. Re-entrant native callbacks are guarded to prevent recursive provisioning. The plugin Add Graph list includes the native NetFlow query graphs. Cacti still skips query discovery/polling for down or disabled devices. A running flow receiver and router-side export configuration remain prerequisites; this path does not configure the router.

`tests/selection_integration.php` requires a disposable Cacti installation and checks fresh graph/query selection, automatic exporter identity, one shared script source, repeat-safe provisioning and disabled-state preservation.

## Automatic alarm presets

Installation attaches default RRD alarm presets to the collector availability and last-flow-age graph templates. They are inherited automatically through graph associations: collector availability below 1 raises Major, and last-flow age above 900 seconds raises Warning. They use the existing graph alarm editor and preset override mechanism; users can edit or disable them later. No email recipients or audible notifications are enabled by default.

Activation materializes the effective anomaly thresholds once: default combined traffic 100 Mbps, monitored-port utilization 90%, source scan/SMB fan-out 100 destinations/ports, SYN 1,000 packets/s, UDP 10,000 packets/s, and ICMP 1,000 packets/s. The anomaly engine also retains its baseline-based traffic-spike check. Existing saved values are preserved; installations and repeat selections never reset device overrides. Thresholds remain editable under device Alarms once the corresponding graphs are associated. Malicious-IP matching requires real administrator-supplied indicators; no fabricated indicator list is seeded. These presets create rules, not fabricated attack events or automatic blocking.

## Compatible preset attachments

NetFlow presets select exactly one Cacti device template and multiple graph templates/data queries. The full installed catalogue remains searchable; unrelated items are disabled and rejected on save. Compatible graphs must read the native NetFlow data template. The native measurement query and SNMP Interface Statistics (for port discovery/correlation, requiring device SNMP settings) are available. A device template must contain compatible graphs and no unrelated graph/query dependencies.

The selected device template is applied when NetFlow is first assigned; graph/query attachment follows the explicit preset selections. Subsequent preset edits affect future assignments only. Custom compatible graphs are created against the same per-device RRD source. Detailed flow evidence remains in flow storage. The disposable-environment test `tests/compatible_selection_integration.php` checks compatibility rejection, single device selection, custom graph RRD bindings, query attachment and idempotence.

### Upgrade an existing NetFlow RRD

After the plugin upgrade, run the migration script from the installed plugin as
the account that owns the Cacti RRDs (typically `apache`). A dry run lists the
missing RRD fields, local definitions and unbound graph items. Omit
`--host-id` to inspect all devices with the shared NetFlow data template.

```sh
sudo -u apache php /usr/share/cacti/plugins/icct_nms/protocols/netflow/cli/migrate_graphs.php --host-id 2
```

Before applying it, back up the database and RRDs, disable polling in Cacti,
pause its scheduler, and wait for local and remote pollers to finish. Flush any
queued RRDcached writes and stop the cache and other RRD writers for the
maintenance window. Run the same command with `--apply` on the Cacti server
that owns the existing RRD and database. The release installer also accepts
`--migrate-netflow-graphs` if the maintenance window is already in effect. The script keeps an adjacent
`.icct-netflow-10-to-19-*.bak` copy of the original and can be rerun after a
partial migration. It updates only the existing shared data source and
unbound graph items. Restore the normal scheduler and verify the RRD timestamp
advances and the graphs show numeric readings after polling resumes.
