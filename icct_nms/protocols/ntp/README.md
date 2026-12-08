## Direct NTP configuration

NTP settings now show a read-only **Direct NTP (UDP 123)** method and an editable IPv4/IPv6 server address. New saves reject SSH, local chrony, automatic selection and hostnames. The native Cacti input queries only that IP over UDP; it never falls back to local or SSH readings. The server must serve NTP and permit the assigned poller. An unsynchronized reply is reported as unsynchronized; a missing reply is unavailable with unknown offset/delay values.

The lifecycle upgrade converts legacy monitor/default/type methods to direct UDP, retaining each target, existing observation history, alarm policy, graph IDs and shared data-source identity. The established 17-field RRD format remains unchanged so historical files survive.

When the assigned poller monitors its own chrony server on UDP 123, the collector supplements the UDP sample with the selected upstream IP and chrony's measured offset standard deviation for that source (jitter). It checks that the source matches the UDP reply and did not change during collection. Jitter uses the existing native graph and alarm parameter. The selected source appears as text in NTP Graphs and Observation History. A remote UDP server or unavailable telemetry leaves these values unknown.

Automated devices use the same collector. Link the NTP protocol preset to a device type, select the type on the discovery network, and retain the Source jitter graph in the preset's Clock Quality selection. The poller must be monitoring its own chrony server for this additional telemetry.

### Test Direct NTP on the RHEL Cacti server

On a test host with `chronyd` running and the assigned Cacti poller on the
same machine, an administrator can temporarily serve the host's local clock.
Use the Cacti server's interface IPv4 address in place of the example
`192.0.2.10`.

```bash
cacti_ip=192.0.2.10
ip route get "$cacti_ip"
sudo chronyc local stratum 10 &&
  sudo chronyc allow "$cacti_ip/32"
sudo ss -lunp 'sport = :123'
chronyc tracking
```

Check that the route output identifies the address as local before enabling
the test. Both Chrony commands should report `200 OK`. Verify that
`chronyd` is listening on UDP 123 and that tracking reports stratum 10 and
`Leap status: Normal`. If the listener is absent, check the active Chrony
configuration for `port 0` and review `journalctl -u chronyd -b`.

Enter that same address in the plugin's **NTP server IP address** field and
check for a fresh Direct NTP reading after the next poll. The `allow` rule
matches the poller's source address. Keep the Cacti server's own address
out of Chrony's upstream sources.

This test uses the host clock without an external time reference. After the
test, restart `chronyd` to discard the runtime settings and restore the
saved configuration. Schedule the restart with anyone using the test host.

# NTP presets and native Cacti monitoring — 1.4.54

Version 1.4.54 removes Automatic from the collection selector and removes the
new-device default checkbox. Saved defaults and assignments remain intact; legacy
Automatic devices display their effective local/UDP method when edited. New drafts
use explicit methods, with legacy Automatic presets/types resolving to Direct NTP.

Version 1.4.53 removes collection timing, port, retention, alarm limits and
notification controls from all NTP forms. Saved values are retained automatically.
Use the shared graph/data-source Alarms editor for thresholds and notifications.

Version 1.4.52 restores **Collection method** in every editor, including Add/Edit
Device. Choices are Automatic, Direct NTP, Local collector chrony and Device chrony
over verified SSH. Automatic remains the new-device default; saved selections
are retained. SSH still requires its enabled profile and verified host key.

Version 1.4.51 opens NTP alarms through **Protocol: NTP → Alarm type: Data sources →
Graph template → Data source → Threshold**, using the shared SNMP graph-alarm flow.
Existing direct-reading rules remain available under Alarm type NTP and keep their
identities/history. The 17 native graph metrics can use graph alarms; additional
readings without an RRD metric continue to use their existing reading rules.

Version 1.4.50 removes graph-group checkboxes. Forms automatically select all
groups; only metrics supported by the effective method appear in Device → Graphs.

NTP settings use a fixed server IP or hostname; there is no DHCP addressing
selector. Direct NTP defaults an empty field to the Cacti server address and keeps
saved or inherited server addresses. The selected server must provide NTP on the
configured port. Local and SSH chrony methods retain their optional expected
source check; this does not reconfigure the server's clock daemon.

Add/Edit Device uses automatic NTP collection for new unassigned devices and keeps
saved collection settings for existing devices. Device Type settings can still
supply an explicit collection method. The device NTP panel retains
collection/source/graph options; named preset and method pickers, duplicate alarm
limits and the replace-alarm-policy checkbox are omitted. Manage NTP alarms using
the existing Protocol and Alarm type dropdowns in **Alarms**; the supported parameter
list and current readings load there. Protocol Presets and Device Types keep their
full settings editors. Saving a device does not overwrite its alarm rules.

Version 1.4.45 installs saved Automatic, Direct NTP, Local Chrony and SSH Chrony
presets and a default selection for new devices. Protocol Presets opens the saved
default; select **Use for new NTP devices** when saving another preset to change it.
Saving NTP on one device creates the native data-input/data-template association,
one shared data source and all 17 graph templates automatically. The NTP Server
starter includes a Cacti device rule and a snapshot of its NTP settings. The rule
matches SNMP descriptions containing `NTP` and names containing `ntp`; direct NTP
selection does not require an SNMP match. Existing catalogue choices and device
assignments are preserved; new starter links are added once.

Version 1.4.44 moves NTP graphs into **Device → Graphs**, using the same cards,
filters, time controls and actions as other device graphs. The separate NTP graph
subtab is removed; existing bookmarks redirect to Graphs. Automatic refresh keeps
the selected time preset or custom range. Selected groups and graph ACLs still apply.

Version 1.4.43 keeps collection, addressing and alarm-limit fields consistent across
Protocol Presets, Device Type and Add/Edit Device. Type inheritance carries graph
groups and retention; preset loading also updates source addressing. Saved devices
are protected from the legacy global-default loader. Simple limit edits update only
the corresponding FCAPS rules; custom/multiple rules stay in the full alarm editor.

Version 1.4.42 exposes 46 numeric reading parameters and their corresponding FCAPS
alarm choices. The 17 existing native graph fields keep their identities and RRD
history. Additional peer/statistics fields are saved in SQL and displayed in Current
Readings and the device readings table. New alarm starters are disabled until selected.
The graph tab now refreshes when a new observation arrives, including when it is
the only visible readings panel. Scheduling follows Cacti poll slots, so a few seconds
of process-start jitter cannot skip the next due sample. Upgrade preserves saved
alarm descriptions, including blank descriptions.

Expanded fields include source statistics runs/frequency/uncertainty/offset, reference
age, protocol version/leap/poll/precision, peer stratum/root delay/dispersion/offset,
response time, jitter asymmetry, NTP test results, authentication/interleaved flags,
and transmitted/received/valid/accepted/kernel/hardware packet counts. The complete
selected peer report is retained with timestamping mode and reference metadata.
Field meanings follow the [chrony command reference](https://chrony-project.org/doc/4.2/chronyc.html#_ntpdata).
Unsupported fields remain unknown; the adapters still issue only fixed read commands.

NTP collection now runs through Cacti's multi-output Script/Command data input.
The old NTP loop in `poller_bottom` and independent NTP timer in the SSH broker
have been removed. FCAPS remains the sole owner of NTP alarms.

```mermaid
flowchart TD
    P[Named NTP preset] --> A[Device assignment and preset revision snapshot]
    T[Cacti device and graph templates] --> A
    A --> I[Cacti poller: NTP data input method]
    I --> R[Read-only UDP or local / SSH chrony adapter]
    R --> DB[(Current state and observation history)]
    R --> DS[One shared data source: 17 GAUGE fields]
    DS --> RRD[RRD storage]
    RRD --> G[Native Cacti graphs]
    DB --> F[Existing FCAPS rules]
    F --> J[Alarm journal, acknowledgement and recovery]
```

## Upgrade and use

1. Deploy the updated plugin source using the normal upgrade procedure, retaining
   the database, RRD directory and private SSH configuration. Run **Upgrade** for
   ICCT NMS in Cacti Plugin Management. Version 1.4.41 performs the additive
   migration and installs the native templates.
2. For NTP devices, ensure a Cacti Data Source Profile exists with its step equal
   to the poller interval. Standard 60- and 300-second profiles work. Provisioning
   reports a missing profile without changing saved collection settings. Changing
   the global poller cadence later needs the usual Cacti RRD migration procedure.
3. Restart the existing `nms-ssh` service after deploying source if SSH NTP is used.
   The broker now accepts on-demand NTP requests. The Cacti poller account needs
   access to its existing local control socket; credentials and host-key pins stay
   in their private stores.
4. In **Presets → Protocols → NTP**, create or edit a named preset: method, server,
   timeout, interval, stale limit, retention, displayed graph groups, basic alarm
   limits, severity and notifications. Factory presets are **Automatic NTP**, **Local Chrony**,
   **Linux SSH Chrony** and **Direct NTP Server**.
5. In a device's **Protocols → NTP**, enable NTP and save. Settings load automatically. The plugin provisions
   a shared native data source and graphs without replacing its existing Cacti
   host template. Device Type protocol settings can also load preset values and
   save their own snapshot.
6. Open **Device → Graphs** for NTP graphs alongside other device graphs. Open
   **Device → NTP** for Current Readings, Observation History or NTP Alarms.
   Configure additional supported metric thresholds in FCAPS.

Manage NTP assignments through the plugin so graph templates share one source.
Native objects are visible in Cacti's Data Input Methods, Data Templates, Graph
Templates and Device Templates. Manually creating separate NTP sources for every
graph bypasses this sharing; provisioning detects duplicates and stops instead
of deleting sources or history.

Native objects use stable hashes. Upgrade does not replace operator edits to a
complete template set. All 17 metric graphs are provisioned up front so Cacti
creates every RRD field. The device Graphs view displays only selected NTP groups supported by
the assigned method. Unsupported measurements remain unknown. Existing graphs
and RRD files are retained when display groups or methods change.

## Preserved settings and history

- Existing assignments receive a migration preset and binding snapshot. Method
  (including Automatic), endpoint, port, timeout, intervals and FCAPS policy are
  preserved. Automatic still uses local chrony for the assigned collector and
  direct UDP for a remote server.
- The native migration does not rewrite current state, observations, alarm IDs,
  acknowledgements, tickets or journal entries. It uses device locks and
  transactions, is resumable, and does not drop legacy tables or columns.
- Editing a preset does not change assigned devices. Load and save to apply it.
  Replacing an existing NTP alarm policy requires the explicit **Replace this
  device's NTP alarm rules** checkbox. Other protocol rules are retained.
- Observation retention defaults to the previous 30 days and supports 1–3650 days.
  Normal collection enforces that policy; migration does not prune history. RRD
  retention is controlled separately by Cacti's data profile.
- Existing SQL observations remain in Observation History. They are not converted
  into invented RRD readings; new graphs start with native collection after upgrade.

## Database and measurements

| Table | Contents |
| --- | --- |
| `plugin_icct_nms_ntp_presets` | Named configuration, description, revision and alarm policy |
| `plugin_icct_nms_ntp_bindings` | Device/preset revision, settings and alarm snapshot, source ID and displayed graph IDs |
| `plugin_icct_nms_ntp_monitors` | Existing per-device assignment and revision |
| `plugin_icct_nms_ntp_monitor_state` | Latest attempt, last success, current sample, freshness/hash and failure |
| `plugin_icct_nms_ntp_monitor_history` | Existing history plus new samples and additive `context_json` provenance |

The 17 numeric fields are signed and absolute offset, RMS offset, source jitter,
peer round-trip delay, root delay, root dispersion, system time offset, frequency
correction, residual frequency, frequency skew, update interval, stratum,
synchronized flag, collection availability, collection age and duration.
Offsets/delays use milliseconds, frequency uses ppm, and intervals/age use seconds.

Samples/context also store device/collector IDs, device/server addresses, server
port, method, observation time, assignment/preset revisions, reference ID/address/
time, leap status and schema version. Chrony retains jitter sample count/span and
selected peer diagnostics. UDP additionally retains protocol version, leap
indicator, poll/precision exponents and the four measurement timestamps. Older
rows remain valid; absent fields are not backfilled with guesses.

UDP cannot report a server's upstream IP, clock frequency, RMS offset or measured
jitter. Unsupported fields are null / RRD `U`. Failed queries produce availability
0 and unknown synchronization; an actual unsynchronized response produces
synchronization 0. Actual zero remains zero. Missing readings cannot resolve a
clock-threshold alarm; a fresh healthy reading can.

## Collection requirements

- **Local Chrony:** measures only the assigned collector through the pinned Unix
  socket and existing read-only sudo policy.
- **Linux SSH Chrony:** uses the assigned SSH profile and verified host key without
  enabling SSH health monitoring. A changed key or unavailable broker produces a
  failed observation, without fallback.
- **Direct NTP:** queries the saved server, or inventory address when blank. UDP
  port defaults to 123 and can be explicitly configured.

Chrony commands remain fixed `tracking`, `sourcestats` and `ntpdata` reads. The
plugin does not configure chronyd, select servers or change clocks. NTP
authentication extensions, vendor time MIBs and non-chrony command adapters are
not implemented.

Cacti owns execution cadence. Interval 0 means every poll; other intervals must
be multiples of the poller interval. Longer intervals do not replay previous
physical readings into intervening graph slots. Device locks prevent duplicate
collection from concurrent scripts. Disabled devices/protocols and a mismatched
collector return unknown values.

Cacti **Script Timeout** must exceed the saved NTP timeout by at least 10 seconds.
SSH requests use at most a 40-second response budget, bounded by the remaining
script budget. If connection/authentication exceeds it, collection fails visibly
and preserves saved SSH settings. On remote collectors, deploy the same plugin
version and existing database/broker configuration; validate collector ownership
and socket access before production use.

## Cacti 1.2.31 compatibility

Some legacy devices store NULL in unused SNMP credential fields. Cacti's native
poller cache requires non-null fields even for Script/Command inputs. The included
`compatibility/cacti-1.2.31-null-poller-fields.patch` normalizes only the in-memory
cache values; it does not edit saved device credentials or availability settings.
This patch was tested and applied to `lib/api_poller.php` on the RHEL VM. Retain or
reapply the equivalent fix when upgrading Cacti if upstream has not included it.
The native integration fixture includes a device with a NULL SNMP community.

Cacti still applies each device's existing availability checks before running its
inputs. A device failing those checks has graph gaps, even if its NTP method is
local. Review device reachability separately; this migration preserves those settings.

## Verification

Portable regressions require PHP with ctype/filter/mbstring/dom/pcntl and Node.js:

```sh
python3 icct_nms/shared/tests/run_regressions.py --php /path/to/php
```

Native integration requires a disposable Cacti root/database, a
`.icct-disposable-qa.json` marker containing that database name, and `rrdtool` on
PATH. It refuses names outside `icct_discovery_qa_*`. It exercises schema lifecycle,
migration/idempotency, output mappings, shared data source, actual loopback UDP,
RRD updates and PNG rendering, alarm preservation/recovery, rollback and concurrent
CLI inputs. Fixtures and `ntp-native-qa.png` stay in that disposable installation.

```sh
php /disposable/cacti/plugins/icct_nms/protocols/ntp/tests/ntp_native_integration.php \
  --cacti-root=/disposable/cacti --database=icct_discovery_qa_ntp
```

`ntp_integration_test.php` and `ntp_ssh_integration.php` additionally require the
existing Linux chrony/private SSH fixtures. Run those, the deployed broker, and
the actual PHP poller/Spine on the target collector before rollout. Portable and
loopback checks do not substitute for environment-specific tests.

Protocol Presets, Device Types, Add Device and Edit Device all render the same
`templates/settings.php` component. `icct_nms_ntp_form_server_address()` supplies
the fixed address on initial render, and shared `js/settings.js` handles method
changes and inherited settings. All save paths normalize through
`icct_nms_ntp_form_values()`; obsolete DHCP flags cannot clear a saved address.

The shared configuration editor offers only Direct NTP (UDP 123). Saving any of
these forms uses direct collection with the specified fixed server address.
Existing local/SSH assignments and historical reports remain readable until those
assignments are edited and saved; no device settings are silently migrated.
