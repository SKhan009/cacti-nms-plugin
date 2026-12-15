# ICCT NMS Device Mgmt

[RHEL administrator commands for installation, protocols and diagnostics](READ.md).

[Protocol monitoring roadmap for Cacti templates, presets, discovery and Add/Edit Device](protocols/MONITORING_ROADMAP.md).

`icct_nms` is an independent Cacti 1.2.31 plugin implementing the shared responsive Device Mgmt designs. It works with the NMS plugin disabled or uninstalled. Runtime requests and collectors use only Cacti core tables and this plugin's `plugin_icct_nms_*` tables. There is no other-plugin database lookup or fallback.

## Interface graphs and Port Config

In Edit Device → Data Query, expand SNMP - Interface Statistics. Select the desired
interfaces and create Traffic, Errors/Discards, Status and Administrative Status
graphs for each. If the last option is missing, a Cacti administrator can run
`php plugins/icct_nms/ports/cli/admin_status_template.php` from the Cacti root.
This adds a query option using a copy of the native Status template once.
It requires a query exposing ifAdminStatus as input-output.

In Port Config, hover over Port Name to see the permitted graph readings, graph IDs
and sample times. Cacti supplies interface identity and metadata. The plugin matches
the host, query, interface index, name and data source. Traffic is in bits per
second and errors and discards are per-second rates. New graphs can need several
polls. Missing or fractional status samples are unknown. Both status graphs should
use the same polling interval. Existing port severity rules use these status values.
Interfaces without a graph for a state retain the existing IF-MIB collection path.

## Version 1.4.64

Adds **User Groups** with plugin-owned Carbon-style forms and an eight-step editor.
It uses Cacti's existing group tables, authorization, realm catalog and settings
metadata. See [User Groups structure and validation](user_groups/README.md).

## Version 1.4.63

Adds **Chat** to the console and plugin menus, supporting local Cacti users and directly
paired primary/remote servers over encrypted UDP. Carbon **Chatting** and **Chat Settings**
tabs separate conversations from connection requests. The other server accepts each request;
encryption keys are negotiated automatically. Chat includes sent/delivered/read ticks,
manual retry, attachments and chunked long messages. Install its worker on each participating
server; see [Chat setup and delivery behavior](chat/README.md).

## Version 1.4.55

The shared alarm editor has one Protocol / alarm source selector. Protocol metrics
use graph data sources; SNMP retains OID/MIB and Trap/Inform routes. Syslog is
excluded. Saved legacy rules and their histories remain unchanged.

## Version 1.4.54

NTP collection choices are Direct NTP, Local chrony and verified SSH. The Automatic
choice and new-device default checkbox are removed. Existing Automatic assignments
continue polling unchanged; their editors display the effective method. Legacy
Automatic presets/types resolve to Direct NTP when selected in a new draft.

## Version 1.4.53

NTP forms hide collection timing, UDP port, retention, alarm limits and notification
controls. Saved values continue automatically; alarm edits use the shared
graph-template/data-source workflow. Collection method and Static/DHCP remain.

## Version 1.4.52

Restored the shared Collection method dropdown in Add/Edit Device as well as
Protocol Presets and Device Types: Automatic, Direct NTP, Local collector chrony,
and Device chrony over verified SSH. New devices default to Automatic; saved
methods and failed-save drafts keep their selection. Static/DHCP, automatic graph
selection, and the graph/data-source alarm workflow remain unchanged.

## Version 1.4.51

Devices with existing NTP reading alarms now open the Alarms editor on Protocol
NTP and native Data sources when NTP graphs are associated. New alarms use the
same graph-template/data-source/threshold controls and RRD evaluation as SNMP.
Existing direct-reading rules and alarm identities remain available and unchanged.

## Version 1.4.50

NTP forms automatically enable all graph groups and no longer show graph-group
checkboxes. Saving loads every graph supported by the collection method even
when the selected preset or device type previously selected a subset. Existing
shared data sources, alarm rules and measurement history are preserved.

## Version 1.4.49

NTP settings use the original flat form with NTP source addressing, Static and
DHCP radio labels. The inner Advanced settings accordion and explanatory
paragraphs are removed. Collection defaults, alarm handling and saved values
remain unchanged.

## Version 1.4.48

Add/Edit Device loads NTP collection settings automatically and uses the existing
Alarms protocol/type dropdowns for NTP parameters, readings and alarm rules.
The duplicate named-preset, collection-method and alarm-limit controls are removed
from the device NTP panel. Presets and Device Types retain their full editors;
remaining advanced settings, saved collection methods and alarm policies are preserved.
New unassigned devices start in Automatic mode; explicit Device Type settings still apply.

## Version 1.4.47

New-device protocol selection no longer treats suggested SNMP settings as an
existing assignment. NTP-only saves skip removing an unconfigured SNMP panel.
SNMP removal preserves credentials without validating inactive fields; v1/v2
saves normalize empty unused v3 selectors while retaining v3 validation.

## Version 1.4.46

NTP settings now keep the preset, collection method and main alarm limits visible.
Advanced settings contain collection timing, retention, graph selection, custom
source/port and alarm replacement. Irrelevant UDP fields are hidden for chrony;
preset and device-type loading update the same shared form without changing saved
values. Opening a device does not reapply or overwrite its preset.

## Version 1.4.45

Installation saves four NTP method presets, a default preset for new NTP devices, and an NTP Server device-rule link to the native Cacti template chain. Protocol selection loads the saved preset; saving a device provisions all 17 graphs on one shared data source. Supported selected graphs appear in Device → Graphs. Existing devices retain settings, alarms and history. Protocol Presets can select which saved preset new NTP devices use.

## Version 1.4.44

NTP graphs now appear only in Device → Graphs, using the shared cards, search, pagination, time ranges, thumbnails and graph actions. The NTP panel retains readings, alarms and history. Existing NTP graph bookmarks redirect to Graphs; selected graph groups and Cacti graph permissions are respected. Automatic refresh uses the shared controls and preserves custom time ranges. Collection settings, native graphs and stored history are unchanged.

## Version 1.4.43

NTP uses the same collection, addressing and alarm-limit controls in Protocol Presets, Device Type and Add/Edit Device. Device type inheritance now carries graph selections and retention, and updates the address selector when loading a preset. The common server fields remain visible with irrelevant controls disabled for the selected method. Simple device alarm-limit edits update their corresponding FCAPS rules while retaining unrelated rules and metadata; custom or multiple matches remain in the full alarm editor. Existing device assignments remain independent of later preset changes.

## Version 1.4.42

NTP exposes 46 numeric readings and matching FCAPS alarm parameters, retaining the established 17-field native graph contract. Expanded peer details are stored with each observation. The graph-only tab now refreshes after a new reading. New alarm starters stay disabled until explicitly selected. Poll-slot scheduling prevents timing jitter from skipping samples, and upgrades retain blank alarm descriptions. The dependency catalogue now includes peer-discovery packages. See the [NTP guide](protocols/ntp/README.md).

Validated on the RHEL VM with real chrony and verified SSH reads, the deployed broker, native Cacti PHP polling/RRD output, all NTP graph images and live Chrome refresh. Portable regressions pass (41 PHP/JavaScript suites; 72 Python tests passed, one environment-specific test skipped). Cacti 1.2.31 needed the included null-SNMP poller-cache compatibility patch; saved host settings and historical rows were verified against the pre-upgrade database backup.

## Version 1.4.41

NTP now uses named presets and a native Cacti Data Input Method, shared Data Template/Data Source, Graph Templates and Device Template. The old NTP poller-hook loop and SSH timer are removed. Migration retains device settings, current observations, history and FCAPS alarm identities/acknowledgements. New readings store expanded metrics and device/server/preset provenance; missing values remain unknown. See the [NTP configuration and upgrade guide](protocols/ntp/README.md).

Validated with a disposable Cacti/MariaDB installation, real loopback UDP, native RRD updates and graph rendering, migration/recovery tests and concurrent CLI inputs. Live Linux chrony, the deployed SSH broker and target poller/Spine remain deployment checks. The portable regression run has an existing unrelated offline package-catalog failure; this source release is not a certified offline installer.

## Version 1.4.37

Fullscreen Image View now gives the shared topology surface the full remaining panel height. Rack View fits cabinets to the available height, retains zoom with scrollable overflow, and keeps editing controls and the alarm legend visible. Map View retains its existing resize/fit behavior and can shrink below its normal minimum height in fullscreen. Hidden views remain hidden. Live browser checks covered image zoom/fit/edit, rack zoom/fit/edit, map zoom/reset, switching views while fullscreen, and return to normal layouts; no saved placements were changed.

## Version 1.4.36

Fullscreen topology now expands its inner surface and canvas to the available viewport height. Editing actions and the toolbar retain their space, and the alarm legend stays at the bottom. Normal dashboard sizing and saved device positions are unchanged. Verified in the live browser in fullscreen view/edit modes and after exiting fullscreen.

## Version 1.4.35

MIB services explicitly load their owner and device-type helpers when used outside the web controller. This prevents missing-include fatal errors in CLI validation from triggering Cacti's automatic plugin disable handler. The standalone regression uses the real helpers. The installed, read-only `installation/cli/check_mib_runtime.php` checks parsing, offline imports, repository comparison and unchanged enabled status, and reports test failures without uncaught exceptions. Cacti's native plugin failure protection remains enabled.

## Version 1.4.34

MIB uploads accept up to eight files together (1 MiB per file, 4 MiB total), retaining the existing upload/review layout. Dependencies resolve by their declared module names from the selection, repository, or bundled offline modules. Legacy RFC-1212, RFC-1215, RFC1155-SMI and RFC1213-MIB imports used by vendor UPS MIBs are included. Uploaded dependency objects do not become additional monitoring templates. Invalid module excerpts and duplicate versions identify the offending file/module; missing vendor dependencies remain explicit errors.

## Version 1.4.33

Reverts the complete v1.4.31 MIB update: restores the previous single-file upload, parser, dependency handling, repository review and UI. Removes the added UPS download bundle and its source manifest. Existing uploaded MIBs and generated Cacti templates remain intact. Redis removal and Cacti polling reuse fixes remain included.

## Version 1.4.32

Redis is removed from installer profiles, Installation Checks, Offline Packages actions, shipped component media and diagnostics service ordering. Diagnostics continue to use the Cacti database for queued jobs/results and the authenticated loopback channel for immediate tests. Native Cacti polling, diagnostics tools and other protocol runtimes are unchanged. Existing system Redis installations are not stopped or uninstalled by this upgrade.

BLR §5.2.2.2 specifies Cacti on LAMP; §5.5.1.1.5 specifies MySQL/MariaDB. The diagnostic requirements in §5.3.1.8 do not mandate Redis. A full search of the supplied 23-page scanned BLR chapter found no Redis reference; the relevant requirement pages were visually checked. Removing an unused implementation dependency does not waive the document's availability, scalability or performance acceptance requirements.

## Version 1.4.30

Backend collection reuses native Cacti observations before issuing plugin-only requests. Additional observations are shared between workers through collector-local plugin metadata with per-device database leases, exact timestamps, lossless octet encoding and profile/cycle validation. Failed native-owned readings remain unknown; lock, storage or collector ownership failures do not enable another transport or poller. Fresh post-collection uptime checks remain mandatory for reboot detection.

Ports and identity retain typed values when Cacti selects its PHP SNMP transport, then use Cacti formatting for the existing consumers. Cacti's configured command-line transport and native bulk size remain supported; failed operations never switch transports. Slower native sources can supply a sufficiently recent sample without suppressing faster configured measurements. Native poller-output batches merge under their own short publication lease, independent of network collection. Native datasource ownership is rechecked on lease acquisition. Native `run_data_query`, `device_remove` and `api_device_save` hooks invalidate affected observations; generation checks reject in-flight snapshots from before a reindex or configuration change. Obsolete shared samples are removed only from plugin-owned storage on the assigned collector.

Collector stages keep their order but isolate exceptions. Long collection cycles are logged. Inventory uses native bulk authorization while preserving authorized disabled hosts. Identical RRD requests share one request-local result; time windows, consolidation functions and users remain separate. No persistent RRD cache masks Boost/rrdcached updates. Device data-query associations use native propagation APIs and recache once per query activation.

UI templates/assets and SSH functionality are unchanged. Script/script-server output is not guessed into SNMP OIDs. General host identity fields without a trustworthy per-field observation time are not promoted to fresh measurements. Separate collector databases keep their own samples; the main server never probes on a remote collector's behalf. No new packages or Cacti core changes are required.

Validation includes standalone PHP regressions, concurrent worker fixtures, JavaScript UI regressions, Python installer tests and PHP syntax checks. Run the portable suites with `python3 shared/tests/run_regressions.py` from the plugin directory (PHP with ctype, filter, mbstring, DOM and pcntl; Node.js; Python 3). The concurrent fixture exercises real PHP subprocesses with a file-backed test database/lock adapter; it is not a live MySQL, SNMP-device or RHEL certification. The explicitly guarded NTP integration test requires a disposable Cacti database. Live cmd.php/Spine, Boost, remote database recovery and device packet-count validation remain deployment checks.

## Version 1.4.24

Devices send Syslog to the collector’s rsyslog TCP or UDP listener. The ICCT Syslog worker matches the sender IP to an enabled device on the assigned poller, then applies its transport, severity, facility and keyword selections. The offline package runner applies receiver-port changes. The receiver installer publishes the validated port for read-only display when the runner is unavailable. ARP diagnostics identify TAP interfaces from the collector’s detailed link information.

## Version 1.4.22

Installation accepts Cacti's packaged resource link while rejecting links within plugin-writable paths. Installation Checks reads current NTP observations for this collector, distinguishes native runtimes from package ownership, and verifies strict Guacamole using the installed service's executable. Syslog retains timestamped rejection and error diagnostics across idle batches and restarts. Existing devices, protocol assignments, credentials and local configuration are preserved during source deployment. See [installation instructions](installation/README.md).

## Version 1.4.2

A release can include the complete plugin and a verified OS/CPU-specific offline package bundle in one installer archive. The bootstrap verifies checksums, backs up existing source, preserves local configuration and uploaded data, copies source atomically and invokes native Cacti setup. Release builds exclude credentials, runtime data and developer tests. Debian offline APT installation uses empty repository sources/lists so local package installation cannot fall back to network repositories.

## Version 1.4.1

Installation Checks lists required PHP extensions, local binaries, bundled assets and worker states behind Cacti Installation/Upgrades permission. The explicit Linux administrator installer provides a read-only plan, native plugin installation, package provisioning, dynamic service paths/accounts, and checksummed offline package bundles tied to the target OS/release/architecture. See [installation instructions](installation/README.md). SSH/HTTPS, Pathchar and currently unimplemented NTP/TACACS+ backends remain explicit requirements; package installation alone does not imply all protocols are ready.

## Version 1.4.1 — QA and offline RHEL

Hidden fault validation opens the owning FCAPS tab before focus. Secure browser tokens use one HTTP-compatible implementation. Topology identifies cables by device/port pairs, merges reciprocal reports and preserves separate parallel cables. Alarm workflow charts read the authorized alarm journal. A shared local palette defines severity colors for PHP, JavaScript and CSS.

Diagnostics use the database as their sole queue and result store; Redis is no longer used or required. Missing or mismatched saved Serial settings require review and Save instead of substituting connection settings. NetFlow application names require exporter evidence; absent identity is shown as Not reported. Invalid saved JSON is reported instead of silently resetting settings. Only preset/starter defaults initialize absent configuration.

Install required RPMs and their dependencies from approved offline RHEL media before installing feature services. The NetFlow installer performs local preflight checks and does not invoke a package manager or download files. Cacti, MariaDB, PHP 8.0+, the listed PHP extensions, native SNMP/RRD tools, Python 3 and feature-specific tools must be installed. Fonts, map boundaries, Leaflet, SSH PHP dependencies and browser assets are bundled. SSH still requires HTTPS, the strict-auth patched guacd build and a configured private broker; plain HTTP supports the other browser workflows but cannot enroll SSH credentials. Preserve the installation's SELinux policy, secrets and user uploads during source updates.

## Version 1.3.5

NetFlow tooltips use concise purpose and input-range guidance, with short examples where useful.

## Version 1.3.4

NetFlow field tooltips explain purpose, accepted input/range, units, examples and how to apply the setting. Collector and exporter help distinguishes receiver and device addresses. Text input lengths match backend limits; device NetFlow setup also includes exporter source IP help.

## Version 1.3.3

NetFlow setup explanations now appear in the project-style information tooltips beside each field. The two explanatory paragraphs and saved/unsaved preset status lines are removed. Independent version/mode presets and draft restoration remain available. Numeric input ranges match backend validation.

## Version 1.3.2

All supported protocol presets show saved/unsaved status. SNMP v1/v2/v3, SSH password/private-key modes and Serial Modbus RTU/ASCII each retain independent non-secret settings, alongside the existing per-version NetFlow presets. CDP, LLDP and Syslog retain separate single presets. Installation/upgrade seeds missing variants without replacing saved values. Switching modes keeps page-local drafts; Save persists the selected mode for new protocol assignments without changing saved devices. Passwords, private keys and SNMP community strings are excluded.

## Version 1.3.1

Installation and upgrades save portable starter presets for SNMP, CDP, LLDP, SSH, Serial, Syslog and NetFlow. Existing settings are preserved; shipped presets exclude passwords, keys and SNMP community strings. Set credentials on each device. NetFlow v5, v7, v9 and IPFIX have independent saved presets: switching format restores its values and keeps unsaved drafts until the page is left. Save persists the selected format and makes it the default for newly added NetFlow protocols. Existing device assignments remain unchanged. Fresh collector defaults use the installation hostname (confirm it is reachable from exporters); IPFIX starts on port 4739 and NetFlow on 2055. NTP and TACACS+ remain unavailable pending their backend integrations.

## Version 1.3.0

NetFlow/IPFIX now integrates enabled Presets, per-device exporter mappings, and a read-only Device Mgmt reporting tab linked from topology. The nfdump receiver decodes v5, v7, v9 and IPFIX with IPv4/IPv6 transport. Owned tables retain decoded flows, trends and anomaly history; capture imports are transactional and idempotent. Reports include time/IP/port/protocol/version/application/LAN-WAN filters, bandwidth charts, top source/destination hosts, protocols, exporter-reported application identities, conversations, pagination and CSV export. Per-device rules flag scans, SYN floods, worm-like SMB/RPC fan-out and bandwidth overuse; fresh normal observations resolve findings. Collectors are isolated by native Cacti poller ID and run offline after package installation. See [deployment and operating notes](protocols/netflow/README.md) for exporter setup, retention, classification and sampling.

## Version 1.2.19

Alarm History expands to fit all rows on the selected page without an internal vertical scrollbar. Pagination follows the final row; narrow screens retain horizontal table scrolling.

## Version 1.2.18

Pagination uses a shared solid triangle SVG for previous/next across Device Mgmt, device graphs and records, device types, Syslog, topology connections/discovery, racks, MIB lists/objects and alarm lists/history. Accessible labels, disabled states and existing navigation are preserved.

## Version 1.2.17

Escalation now shows Ticket Severity, Ticket Name and Remarks alongside a newest-first status timeline: OPENED (blue), IN PROGRESS (teal), RESOLVED (yellow) and REOPEN (orange). Escalation creates an open local ticket; authorized list actions progress, resolve and reopen it with immutable remarks and timestamps. Ticket metadata is saved in the existing history snapshots and stays scoped to its alarm activation. Device permissions, CSRF and revision checks apply. This is local ticket tracking; no external ticket delivery is configured.

## Version 1.2.16

The final alarm detail layout adds checked-circle Ack/Esc indicators, native acknowledger username/email, and Alarm History pagination with page size, range, page selection and navigation. Stored acknowledgement remarks remain associated with their event-time snapshot and are carried forward only within the same activation. The history table scrolls under a fixed header while its pagination remains visible. The removed plus buttons and blank missing table fields remain as requested.

## Version 1.2.15

The Alarms eye action opens a dedicated full-page view with the Figma summary labels, Acknowledgement & Remarks, and Alarm History/Escalation tabs. Back navigation and detail CSV export use the same saved alarm and device permissions as the list. Acknowledgement and escalation actions are available from the list; the detail header contains only Export. Missing history fields are left blank. Tab selection survives a reload, dates use `DD-MM-YYYY HH:mm:ss` in Asia/Kolkata, and the page refreshes saved data every 30 seconds.

History now captures immutable event-time severity, Description, Fix, acknowledgement and occurrence count. Editing a rule's text records a new details event without rewriting older snapshots. Upgrading starts a current-observation baseline for existing alarms; older events without captured content remain marked as unavailable. Run the native plugin upgrade to add the snapshot column before using this view.

## Version 1.2.14

The new **Alarms** menu lists device-linked Cacti data-source thresholds, SNMP/MIB fault rules, port alarms and current native device reachability failures. The configured Cacti poller maintains a durable alarm journal; the page refreshes every 30 seconds and supports device/severity/acknowledgement/escalation filters, search, occurrence sorting, pagination and CSV export. First-seen times and recurrence counts are retained; missing measurements never imply recovery. Initial synchronization records currently observed alarms without inventing historical occurrence times. Existing raw Syslog messages remain in each device's Syslog history.

Operators can acknowledge, record a local escalation, close alarms, and manage local ticket status. Alarm History records collector transitions and operator notes. These workflow actions do not send email, create an external service-desk ticket or forward an escalation to CNMS. Device management permissions, device ACLs and graph visibility apply to reads and writes. Concurrent edits require a fresh revision. A manually closed alarm stays closed until an observed recovery and recurrence.

MIB and device fault forms now use editable **Description** and **Fix** fields. Existing fixes and descriptions are preserved; previously empty device descriptions receive factual text derived from the saved threshold. The read-only device view and Alarms list show the same saved content. Upgrade and enable the plugin through native Plugin Management to install the two additive alarm tables before using the page. For a one-time resynchronization after ordinary collection, run `php plugins/icct_nms/alarms/cli/collect_alarms.php` on the assigned collector.

## Version 1.2.13

Map View and Birds Eye View now show this LNMS and Cacti's configured remote pollers. The local LNMS is the radar center; availability comes from native poller heartbeats. Assign each poller to a native site under Presets → Site → LNMS / Remote Poller Locations. Only sites with valid coordinates are plotted geographically. Missing locations remain explicit; IP addresses and installation URLs never create guessed coordinates. The radar uses labeled logical positions when geographic information is incomplete. No Bluetooth, subnet scan, internet geolocation or device-site demo markers are used. The plugin root URL opens the dashboard.

### Discover independent Cacti servers in Birds Eye View

On the server running discovery, install the Avahi browser tools (`avahi-tools` on RHEL) and start `avahi-daemon`. On each peer that should be discoverable, an administrator can opt in by installing the following file as `/etc/avahi/services/icct-nms.service` and starting `avahi-daemon`. Change the port to the peer's Cacti web port if needed.

```xml
<?xml version="1.0" standalone="no"?>
<!DOCTYPE service-group SYSTEM "avahi-service.dtd">
<service-group>
  <name replace-wildcards="yes">ICCT NMS on %h</name>
  <service protocol="ipv4">
    <type>_icct-nms._tcp</type>
    <port>80</port>
  </service>
</service-group>
```

Allow local mDNS (UDP 5353) on the intended LAN interfaces. In Birds Eye View, open **Discover Cacti Servers** with collector administration access. Select **Pair** beside the IPv4 address. The peer appears at a logical radar position, and the pairing stays in this browser. **Unpair** removes it. Use **Discover Cacti Servers** again to refresh the list of announcements.

An announcement indicates discovery on the local network. It does not verify identity, measure distance, or report poller health. Pairing is a dashboard preference and does not grant access to either server. Use the address you expect before pairing. The servers keep their own Cacti databases and pollers.


## Version 1.2.12

Dashboard Image View now renders the connected topology using each device's assigned Device Type image. Upload an image in Presets → Device Types, then assign that type to a device. When no image is uploaded, the node retains its name, status and alarm count without substituting an icon. Image View shares the topology's discovered/manual links, positions, status colors, alarm counts, zoom, summary and layout controls. The normal topology, rack and geographic map retain their own display settings.

## Version 1.2.11

This update adds saved MIB template editing, aligned read-only views and empty states, matching Syslog severity colors, and device save fixes for hidden SNMP controls and multi-protocol defaults. Syslog availability transitions are stored separately from received messages. NTP and NetFlow tables are included for compatibility; their monitoring modules remain pending.

Upgrade through Cacti Plugin Management after copying the plugin so the additive Syslog and protocol tables are installed. Existing devices, templates and event history are preserved.

## Installation

1. Copy this directory to `cacti/plugins/icct_nms`.
2. Install or upgrade and enable **ICCT NMS Device Mgmt** through native Plugin Management.
   When replacing an older release, disable and re-enable ICCT NMS in Plugin Management to run its configuration upgrade. Version 1.2.5 repairs missing physical rack records for saved rack presets, including installations where the earlier catalogue migration already ran. Existing device placements are retained. Copying files alone does not run database upgrades; Cacti installs plugins in a disabled state until enabled.
3. Grant the **View ICCT NMS Device Mgmt** realm. Cacti's existing device-management permission and device ACLs remain authoritative.
4. Open **ICCT NMS → Device Mgmt**. On the configured VM: `http://127.0.0.1:8080/cacti/plugins/icct_nms/inventory/controllers/inventory.php`.

Lifecycle setup creates the plugin-owned tables from `shared/database/schema.sql`. Normal requests never create, repair or populate tables. Uninstall retains ICCT settings and all Cacti devices for a later reinstall. New installations contain no sample equipment. Native numeric SNMP polling, devices, sites, collectors, templates, graphs and RRD data stay under Cacti's ownership.

## Files

- `setup.php`, `INFO`: native lifecycle, access realm and menu/collector hooks.
- Feature `controllers/` folders contain authenticated HTTP entry points; feature `cli/` folders contain workers.
- `inventory/`: device and wizard services, templates, and JavaScript.
- `protocols/{snmp,ssh,lldp,cdp,ping,serial,syslog}/`: protocol-specific implementation and runtime files.
- `protocols/shared/`: common protocol configuration and discovery decoding.
- `dashboard/{map,topology,rack-view,widgets}/`: related services, templates, CSS, and JavaScript.
- `graphs/`, `ports/`, `fcaps/`, `presets/`, `configuration/`: feature services, templates, and scripts.
- `shared/{services,templates,css,js}/`: Cacti integration, page shell, and cross-feature presentation.
- `shared/assets/`: fonts, images, map data, MIB assets, and shared third-party browser libraries.
- `setup.php` is the only root PHP file. Navigation, forms, AJAX and services call feature paths directly. Cacti access realms retain their native filename identifiers.
- `shared/database/`: plugin schema; `shared/deployment/`: service installation files.
- `protocols/snmp/mibs/storage/`: protected temporary MIB working files.

Source uses four-space indentation, LF endings and a final newline. Controllers handle requests, services validate and persist, and templates render. Comments explain credential preservation, device permissions, preset isolation and collector boundaries. Dependencies on Cacti core APIs are explicit.

## Data and saves

Device Mgmt lists permitted, nondeleted Cacti hosts, including authorized disabled devices. Device status, uptime, polling interval and availability use real saved evidence. ICCT tables own segments, classification, manual identities, short names, rack placement, discovery presets, snapshots and protocol assignments. Manual identity and observed SNMP identity remain distinct. The assigned collector automatically reads identity through native Cacti SNMP credentials: IP-address/interface MAC, LLDP chassis identity (and an explicitly reported chassis MAC), and a unique ENTITY-MIB chassis serial, plus template-defined identity OIDs. Empty fields populate from current observations; manual values take precedence. Endpoint, collector, template or credential changes invalidate the identity snapshot. Auto-observed values are not silently saved as manual overrides. New devices must be saved and SNMP configured before polling; unsupported hardware fields stay blank. These reads do not use an arbitrary IP or another plugin’s collector. Empty or stale evidence is never replaced with imported samples.

Short Name is generated from Device Name (word initials, or the first eight characters of a single word) when empty, and remains editable. Manual values are retained; generated values persist on Save. The Basic Information screen does not display the saved-observations table.

Device saves call Cacti's `api_device_save` through the reused validation service. Unshown core settings and blank V3 credential replacements remain saved. Native form choices, sites, pollers and templates come from Cacti. Rack capacity and serial assignment revisions are checked on the server. Protocol saves create private device presets, preserving shared ones. The poller hook collects text SNMP inventory and discovery into ICCT tables; an ICCT listener processes diagnostics and configured serial monitoring. It does not create private numeric pollers or replace core graph ownership.

CDP and LLDP have separate panels and checkbox entries in Add Protocol. Timing uses the existing shared device discovery schedule. Saving either panel selects its corresponding neighbour method. SNMP Network Discovery separately selects IP-neighbour and MAC/FDB observations and collection enablement. Removing one protocol preserves the other discovery methods. Edit mode initially shows only assigned CDP/LLDP, SSH or serial sections and enabled core SNMP. Add Protocol reveals an unsaved section explicitly. Accordions include visible chevrons and removal controls; confirmed, CSRF-protected removal detaches only this device’s assignment (SNMP removal disables core SNMP polling). Shared presets, connections and encrypted secrets remain. SNMP uses version/security radios and separate V1/V2 and V3 layouts, with confirmation of replacement passphrases. Bulk-walk maximum repetitions is omitted because the installed core host API exposes no separately persisted host setting for it.

The protocol/diagnostics navigation stays at the bottom-right while fields scroll above it. Search, combined filters, numeric name sorting, paging, tree view and CSV export use the same saved inventory. CSV formula prefixes are neutralized.

## Device Mgmt actions

The eye opens read-only details; the pencil opens edit mode. The three-dot menu shows only the device’s saved diagnostic methods, followed by Cross Launch URL, Alarm Suppression, Re-Index Device, Modify Device, Clone Device, Disable/Enable Device and Delete Device. Ping, Trace Route and ARP start immediately on the assigned local collector and show real output in a Device Mgmt popup, without creating queue jobs or navigating to a results page. They use saved diagnostic parameters, bounded execution, native permissions and CSRF validation. The existing collector accepts authenticated loopback requests; no system permissions are changed. Other diagnostic methods retain their saved-profile queue. Re-index calls the native Cacti service. Disable and Delete open Cacti's native confirmation page rather than executing on menu opening. Clone prepares an unsaved Add Device form with visible, non-secret settings and requires a new hostname/identity; it does not copy credentials, graphs, observations or protocol assignments.

A saved HTTP(S) Cross Launch URL opens directly. Without one, the item is disabled. Alarm Suppression is disabled because no matching backend service exists. The native Cacti sidebar Device Mgmt entry opens the standalone layout in its own tab using Cacti’s external-link support, avoiding the core AJAX fragment loader. The header menu opens on hover or keyboard focus without a click toggle. Row menus stay within the viewport and close on outside click, Escape or table scroll.

## Limits

Only the supplied Device Mgmt screens are included. Port Config/FCAPS wizard steps remain disabled; the graph row action opens native Cacti graphs. Syslog, Netflow, NTP and TACACS+ report unavailable configuration instead of saving inert settings. The BEL wordmark is a text/CSS approximation.

SSH retains HTTPS, host-key verification and encrypted broker requirements. An administrator must configure this plugin's own `ssh.config.local.json` and compatible broker before credential changes or SSH monitoring can run. Restored credential references do not recover missing encrypted secrets. The HTTP VM was not used for SSH credential enrollment. No other-plugin SSH database or broker is used as a fallback. Serial monitoring requires the actual saved equipment profile and provisioned collector adapter/lock directory; a connection alone is not fabricated monitoring evidence.

## Recovery on the existing VM

NMS had been uninstalled and its inventory tables removed. ICCT-owned tables were created, and relevant saved records were recovered from `/var/backups/nms-upgrade-acceptance-20260927/cacti.sql`. More recent manual identities and the saved serial connection/assignment were recovered from the HTML export made before removal. These were one-time administrative recovery operations. Requests never consult these backups or another plugin's database. Historical active jobs and authentication sessions were not replayed. Settings not present in either recovery source cannot be reconstructed.

Core host configuration and graph/data ownership were hashed before and after recovery and QA cleanup. All 13 original devices remain. A temporary disabled device verified real native create/SNMP saves and owned metadata/discovery/diagnostic persistence with NMS uninstalled, then was removed.

## Verification

From the repository root:

```sh
node --check plugins/icct_nms/shared/js/inventory.js
find plugins/icct_nms -name '*.php' -exec php -l {} \;
```

The development verification suite is maintained locally and is not included in this plugin-only repository.

Checks cover saved credential/core-field preservation, ACL enforcement, native validation, private preset isolation, owned schema/lifecycle registration, absence of legacy runtime dependencies and table behavior. VM PHP 8.0 checks and live independent save flows passed. A real ICCT-owned Ping job completed against the local Cacti host with four packets received and zero loss while NMS was uninstalled. Desktop/mobile navigation and the inventory menu were checked in the browser. Native Delete/Disable final confirmations were not submitted against existing devices. SSH enrollment and serial equipment I/O were not tested.

Serial Communication is grouped into physical interface, connection, communication and protocol sections. Direct saved ports expose RS-232/RS-485 and native termios parameters; RTU gateways show their existing address and port, with physical controls visible but disabled because the gateway manages them. Saves validate the current connection revision, collector ownership, bus address, timeout/retries and equipment profile. A shared connection cannot be changed through one device. Polling intervals are retained in device metadata and updated on an equipment assignment when one exists. Modbus ASCII is available on direct serial connections, with 7/8 data bits, hexadecimal ASCII frames, LRC validation and CR/LF termination. RTU-only gateways reject ASCII. ASCII reuses the existing Modbus register equipment map and address validation. Vendor Specific remains disabled. The UI lists actual saved collector endpoints and does not fabricate serial ports. Physical hardware I/O has not been tested.

Plugin confirmations, success notices, server errors and native required-field validation use a shared accessible modal. Cancel, close and Escape dismiss confirmations without submitting. The destructive action is submitted only after selecting Remove; the existing CSRF and backend checks remain authoritative. Static preview submits use the same modal without writing to the VM.

Each configured protocol has a per-device enable checkbox before its removal control. Disabling greys out and disables its parameters without deleting assignments, presets or credentials. Owned metadata stores the state. CDP/LLDP discovery and serial/SSH execution check that state; SNMP pauses through the native host version and restores its previous version on enable. SSH retains its previous monitoring flag. Disabled configuration remains visible and can be re-enabled. Live VM checks verified LLDP filtering and SNMP pause/resume with the original configuration hash restored.

## Graphs step

Step 4 shows native `host_graph` associations as a template/status table, without chart previews. Graph status and Edit links use Cacti-authorized graph IDs. The searchable Add Graph Template dropdown uses the same eligibility query as Cacti's device editor. Adds run the native automation and plugin hooks; removal uses `api_device_gt_remove` and keeps existing graphs/data. Actions require management permission, device access and CSRF validation. Diagnostics Next opens Graphs; Graphs Previous returns to Diagnostics.

Graph associations expand inline as accordions. Only the time X axis, saved Y axis label, and saved graph minimum/maximum limits appear as read-only fields. The ordered graph items follow the native Graph Template Items columns, including source, type, CF, GPrint, CDEF, VDEF, alpha and color. Allowed graph instances are filtered through Cacti graph authorization before details are loaded; associations without a graph show template defaults. No graph images are rendered.

Step 5 shows native data query associations and cached item/row counts. Its searchable Add Data Query selector is above the list. Re-index methods and add/change/remove/reload use the native Cacti query APIs with management permission, device access and CSRF validation. Verbose output appears inline in the Data Query section. Removal retains existing graphs and data sources. Graphs Next opens Data Query; Data Query Previous returns to Graphs.

Serial saves keep connection preset IDs separate from equipment reading profile IDs. Existing connections can be reconfigured without an equipment profile; their polling interval is retained in device metadata. An existing equipment assignment retains its profile and receives the updated interval. Saving connection settings keeps native collector/address checks and revision validation.

## New device selection

Basic Information shows device fields only. Selecting a device template does not show graph or data-query lists in step 1. Cacti applies those associations when saving the new device; steps 4 and 5 show and configure them.

Serial connection selection appears in step 2 after adding Serial Communication. Selecting a saved TCP gateway automatically fills its gateway hostname/IP address and port. Physical controls and the gateway explanation follow the selected connection transport.

Serial dropdowns start at None without a selected connection. Dependent fields and Save remain disabled until a saved connection is selected. Direct physical settings require an RS-232 or RS-485 selection; RS-485 excludes RTS/CTS. TCP gateway physical fields show None and remain disabled, while the stored connection parameters are retained. Edit forms load applicable saved settings from the selected connection.

## Unsaved device wizard changes

Add and Edit Device use one in-page draft across Basic Information, Protocol Config, Diagnostics, Graphs, and Data Query. Next, Previous, and step links do not submit settings. Save validates and writes pending changes. Cancel, Done, and other navigation prompt with Save, Discard, or Keep editing only when the draft differs from saved values. Closing or refreshing the browser uses its native unsaved-change warning; cancel that warning to return and save. Draft credentials stay in page memory, never browser storage. A failed save retains remaining edits and reports if earlier actions succeeded.

Protocol save errors keep the selected accordion open and preserve the in-page draft. Field validation appears beside the field; server errors appear within the affected form. Shared success notifications use dismissible toasts, including after save redirects. Only confirmation messages use popups; diagnostic and discovery dialogs remain interactive tool views.

Graph origin badges use the stable graph-template hashes in Cacti’s `install/templates/*.xml` and `.xml.gz` packages. Matching originals are System Defined; templates with other hashes are User Defined. Saved stock template names, graph settings, items and inputs are compared with the supplied originals; changes show “System Defined · Edited” and an explanatory footnote. Export-version prefixes and newly introduced exporter fields are ignored. If original packages are unavailable, the UI shows Origin Unavailable instead of guessing. Labels are read-only and do not change Cacti templates.

## Presets

The shared navigation menu and Cacti console include Presets. `presets.php` starts on Segment with the Site, Segment, Device Type, Network Connections and Protocols tabs; Segment, Device Type and Network Connections are implemented. Segment cards read the existing `plugin_icct_nms_categories` records used in device classification. Management users can add or rename segments in an inline editor. Duplicate names and invalid text produce inline feedback with the draft retained; successful writes show the shared success toast. Deletion requires confirmation and is blocked while a device classification device type preset or imported SNMP recording references the segment. All writes enforce the native management realm and CSRF token. Existing classifications are retained; this screen does not seed or replace saved segments. Static HTML is available at `html-css/icct_nms/presets.html`.

Protocol help icons use concise, keyboard-accessible tooltips. Numeric guidance reads the form’s minimum/maximum attributes and units, with “maximum not configured” when the save validation only sets a lower bound. Discovery controls match the server ranges: collection 300–86400 seconds (a multiple of the poller interval), stale 600–604800 seconds (at least twice collection), refresh 10–300 seconds. SSH, serial/Modbus, SNMP security and diagnostic parameters include range or selection guidance.

The Device Type tab (`presets/controllers/presets.php?tab=device-type`) lists the saved name/segment, topology icon, physical port count, image and edit/delete actions. Names sort in either direction, and pagination supports 10, 25 or 50 items. Existing device classifications are included without inventing port counts or device photos. Add/edit saves the catalogue in `plugin_icct_nms_meta` under `device_type_profiles`; renaming or moving an assigned type updates its device classifications atomically after checking device access. Assigned types must be reassigned before deletion. Only the name is required; other fields are optional, blank ports remain unset and zero ports is valid. Validation retains the editor and uses inline errors; saves use success toasts.

The bundled icons and additional icon files live in `shared/assets/images/icons/`. Device image uploads live in `shared/assets/images/device-types/uploads/`, are validated as PNG/JPEG/WebP (500 KB, 16 megapixels maximum), decoded with PHP GD and saved as PNG thumbnails up to 512 pixels. Network, rack and map visibility each support None, Icon or Image; Image requires a saved image. `icct_nms_type_asset()` resolves the selected local asset for a view. This catalogue is owned by ICCT NMS and does not modify the separate NMS plugin's settings. Uploaded files are runtime data excluded from Git; back up the upload folder together with the database.

On installation, make only `shared/assets/images/device-types/uploads/` writable by the web-server account. On RHEL use `httpd_sys_rw_content_t` for that directory and retain the included `.htaccess`. Keep the rest of the plugin read-only. PHP GD is required for uploads. The static Device Type preview is `html-css/icct_nms/device-types.html`; it demonstrates the interface without writing to Cacti.

The Network Connections tab (`presets.php?tab=network-connections`) shows five cards per desktop row with the name, colored line preview and edit/delete actions. Its six initial profiles match the supplied reference. Add/edit supports the NMS topology styles (solid, dashed, dotted, dash-dot, fine-dotted, short-dashed) and endpoint symbols (none, circle, square, arrow), with a live preview. ICCT saves its own catalogue in `plugin_icct_nms_meta` under `connection_profiles`; it does not overwrite the separate NMS plugin’s connection table. Empty saved catalogues remain empty. Native realm/CSRF checks protect writes; duplicates and invalid colors/styles stay inline with the draft retained. The static preview is `html-css/icct_nms/network-connections.html`.

Native SNMP/availability fields use one shared range definition for server validation and HTML/tooltip limits: SNMP port 1–65535; SNMP timeout 1–16777215 ms (Cacti unsigned MEDIUMINT capacity); ping timeout 1–2147483647 ms; ping retries 0–2147483647. These are accepted limits, not recommended timeout settings. Saved values remain unchanged.

Device Type add/edit appears inline below the preset tabs, matching the Segment and Network Connection panels. Topology visibility controls stay visible without an accordion. It uses the four-column reference layout and an overlay icon picker with six compact columns. The picker automatically discovers SVG, PNG, JPG/JPEG, GIF, WebP, BMP, ICO and AVIF files in the single `shared/assets/images/icons/` folder. Copy trusted image files directly into this folder and refresh the Presets page to add choices. Uppercase extensions and filenames with spaces are supported. The Add/Edit Device form filters saved type profiles by segment without displaying icon, image or port summaries. A segment with one type selects it automatically when changed; existing selections, including None, are retained on initial load. Device saves validate the type against the selected segment, and appearance settings remain in the shared preset catalogue.

Presets → Site reads Cacti’s native `sites` table on each page load, with a searchable list and active device counts. Add/Edit covers the site name, address, timezone, latitude/longitude, map zoom, notes, and alternate name. Saves use Cacti’s native `sql_save()` and site cache timestamps, with management realm 3 and CSRF protection. Coordinate ranges are −90–90 latitude and −180–180 longitude; zoom is 0–23. Validation errors retain the form; successful saves show a toast.

## Dashboard map topology

`plugins/icct_nms/dashboard/controllers/topology.php` is the Dashboard entry in the ICCT NMS console and header menus. It uses the same bundled Leaflet 1.9.4, local state/UT polygons and GeoServer web service as NMS. ICCT owns its map controller and data adapter; it does not load NMS runtime code or read NMS-owned device tables.

The administrator's existing Cacti configuration is reused:

```php
$config['nms_geoserver_wms_url'] = 'http://127.0.0.1:8090/geoserver/wms';
$config['nms_geoserver_layer'] = 'nms:countries';
```

Cacti authenticates both the page and WMS image endpoint under the existing ICCT view realm. Bounded EPSG:3857 PNG requests use only the configured upstream URL and layer; request parameters cannot select a server. No change to the GeoServer service or security configuration is required.

Map View draws the configured Cacti pollers at their assigned native sites. Counts show LNMS poller availability, not inventory device counts. Poller address, role, site and last heartbeat are available in each node summary. Management users can open the native Cacti collector settings. Unlocated pollers remain listed with a link to their summary. Native inventory data and measurement services remain in use for the device topology and its summaries.

CPU sources are explicit cpu_percent / 5min_cpu or 100 − ssCpuIdle. Memory is memory_percent or (mem_total − mem_free) / mem_total. Reads use only graphs the account can access, fresh AVERAGE data before CDEF/VDEF transformations. Arbitrary graph names, load averages and unknown units are not treated as percentage measurements. Ping output is parsed on the server, checked against its current device/profile/collector signature and retained privately by request owner; no raw output or credentials are sent to the map.

Dashboard views use a Topology / Image View / Rack View / Map View switcher. Topology shows authorized connected devices; Image View uses saved type images (uploaded or bundled) without an icon fallback; Rack View shows saved placements. Map View shows LNMS pollers. Birds Eye View also supports paired Cacti peers. Map credits remain available through the information control.


Add/Edit Device keeps only Rack Name and Placement in the Rack. Reusable rack presets appear at the selected site even before they are instantiated. Selecting a preset limits placement choices to its units-per-rack count. On save, the preset is instantiated directly at that site; existing matching racks are reused. Capacity and occupied-unit checks remain authoritative.

Map View uses locally served India state boundaries on white and fits configured LNMS locations. Poller coordinates are not clamped to India. GeoServer country/ocean raster overlays are omitted from this view; the authenticated WMS relay remains available for compatibility.

### Rack placement

Dashboard Rack View displays one cabinet for every saved Rack Config preset, including empty racks. Rack names and unit capacities come from the same catalogue as Add/Edit Device. Racks do not require a node or site assignment. Use the pencil control to drag devices into consecutive units or the device list to unassign them. Authorized unassigned devices remain available in the list. Dragging stages a draft without changing saved placements. Click Save to persist all moves together. Leaving edit mode, changing site or switching views prompts Save, Discard or Keep editing; reloading or closing the page uses the browser unsaved-changes warning.

Add/Edit Device uses Rack Name and a multi-unit picker. Each preset represents one physical rack. Name and capacity changes synchronize the selector and rack view; occupied racks cannot be deleted or reduced below their occupied/reserved units. Occupied and reserved units are disabled; a device must occupy consecutive units. Both surfaces share a locked, transactional placement service with native management/device permissions, capacity and overlap checks, and stale-move detection. Numbered placements use the existing rack_devices table; reserved dummy items use plugin-owned metadata and do not create Cacti devices. Placement edits enter the device configuration history.


Drag the grey Reserved slot dummy from the edit device list into an empty rack unit to reserve space, or back into the list to clear it. Reservations use the same Save/Discard draft and overlap validation as device placements. Rack cards and map popup device names do not navigate to Edit Device.

Dashboard Topology displays status-coloured device cards and actual fault-rule counts, with the core switch initially centered. The pencil enables drag placement (or arrow-key positioning); Save persists normalized canvas positions independently of rack/site placements. Leaving an unsaved layout prompts Save, Discard or Keep editing. Zoom, fit and fullscreen sit on the right rail. Connection lines resolve current, unambiguous CDP/LLDP neighbour observations from successful snapshots within the device’s configured stale interval and matching its current enabled methods and configuration; missing or ambiguous peers do not create links. Layout saving uses native management/device authorization, CSRF validation, bounds checking, a database lock and a stale-write revision.


Device Type presets include a Device Shape section with Square, Rectangle, Wide rectangle and Tall rectangle. Shape is stored in the shared type profile and resolved by both segment and type name for existing and new devices. Add/Edit Device previews the inherited shape; network topology cards use its dimensions, while rack labels and map device popups show the same shape symbol. Rack unit occupancy and site map markers keep their physical/location meaning. Changing a type shape applies to its assigned devices on page refresh. Compact topology dimensions are 52×52 (square), 72×52 (rectangle), 156×44 (wide) and 44×72 (tall). Wide cards use a centered horizontal icon/code heading; preset, rack and map symbols share the slim proportions. Dense inventories scale cards to the available grid spacing without changing saved coordinates. Default rows leave the core switch centered between the upper and lower device groups. Browser checks verified 80 mixed-shape sample cards at 1280×720 and 96 at 1920×1080 without overlaps or clipping; narrow panels reduce label size, and user-arranged overlapping positions remain user controlled.

Topology Configuration is available from both plugin and Cacti menus. Device Connections saves manual source/target ports and connection presets, with self-link/duplicate/permission validation. Source and target device selectors support name/address search and tooltips. A shared, filterable and paginated list shows saved manual connections and actual detected neighbours with local/remote ports, method, freshness and detection time, rather than listing every configured collector. Discovery settings live in Add/Edit Device → Protocol Config: LLDP/CDP select their own neighbour method; SNMP includes shared collection timings, IP-neighbour/MAC observations and collection enablement. The assigned collector automatically collects selected, enabled methods. The result list excludes disabled or unselected methods. Discovered Devices combines those observations with native Cacti network discovery results, supports search, method/network filters and pagination, and keeps indirect evidence separate from direct neighbour adjacency. Networks displays and edits core automation networks inside the plugin, including subnet ranges, collector/site, schedule and multi-day selections, notifications, reachability/SNMP options and automatic-add settings. Save writes the same native automation record and recalculates address counts with Cacti’s subnet parser, while keeping runtime counters intact. Discover Now uses Cacti’s native local/remote collector dispatch. Automation data requires realm 23; device settings require realm 3 and per-device access. Unknown neighbours must be added as Cacti devices before appearing as topology cards. ARP/FDB observations do not constitute a full routed Layer 3 topology or a proven physical cable.


### MIB Repository

#### MIB Simulator setup on offline RHEL

From the installed `icct_nms` plugin directory on the Cacti collector, run:

```sh
sudo bash protocols/snmp/mibs/simulator/install_rhel.sh apache
```

Replace `apache` with the account serving Cacti's PHP requests if it differs. The installer uses the bundled files and requires Python 3 and systemd. When SELinux is enabled, install `policycoreutils-python-utils` from matching offline RHEL media if needed.

Reload **MIB Repository → Simulator**, load a `.mib` file, select the OIDs, and click **Start**. The simulator serves synthetic SNMP v2c readings at `127.0.0.1:1161`. See the [simulator guide](protocols/snmp/mibs/simulator/README.md) for setup and troubleshooting.

#### MIB files and Cacti templates

New uploads are compared with active repository content using SHA-256, declared module identity and parsed OID definitions. Identical file content is blocked even under another filename. Existing module names or filenames also block the upload, including changed content; acknowledgment cannot create a second active entry. Overlapping OIDs across otherwise distinct modules show a warning and require acknowledgment before Save/Proceed. Undo cannot restore an entry if its module, content or filename is already active. The comparison is repeated under the save lock; newly introduced duplicates are rejected and changed comparisons require fresh acknowledgment. Saved bytes are parsed with the current parser for comparison, without modifying existing uploads or templates. Unresolved OID comparisons are labelled unavailable.

Automatic configuration uses session-only preparation. Step 2 verifies and prepares data sources only. Step 3 prepares graph templates using the latest graph settings; step 4 prepares the device template. Future stages have no prepared plans until their Generate action runs. Regenerate updates the current stage and clears later prepared results, while preserving completed earlier stages. Each Generate streams actual progress, counts, names and OIDs for Data Sources, Graph Templates and the Device Template. Results are labelled Prepared and do not change native Cacti tables, repository metadata or SNMP query files. Next retains the same session draft. Cancel discards it; it expires after one hour. Only the final Add validates the definitions again and saves all three template types and associations in a database transaction.

The MIB Repository opens an Inventory-style table of saved uploads with search, dynamic device-type/module filters, sorting and shared pagination. Click a repository name to open its MIB object list with module, syntax and native Cacti data-source status filters. Upload stays at the top. Inline icons edit the repository name/device type, view the scoped OID tree, recoverably delete the upload or download each original file. Repository metadata edits preserve generated native templates and file checksums. Object View selects the exact OID in the tree; supported objects retain the existing Configure flow. Upload `.mib`, `.my` or `.txt` modules against a device type, including imported dependencies. The plugin's PHP parser reads locally; it does not contact a device. Review exposes names, OIDs, syntax/enumerations, access, descriptions and units. Numeric scalar objects are initially selected; table columns require a device-specific instance OID, and enumerated states require review. Nonnumeric definitions and notifications remain inspectable metadata.

Upload first reads the file into a temporary session draft. The × button, Cancel and Escape discard it, clear the selection and abort any active transfer. Only Save/Proceed saves the original file to the repository; Proceed then opens the MIB browser wizard: Data Sources → Graph Templates → Device Template. Select numeric OIDs in the sidebar and edit automatically populated labels, units, OIDs, RRD types/bounds and names. Each Save persists the current step before moving forward; saved progress resumes without duplicate templates. Names receive no automatic NMS prefix. Native Cacti Generic OID templates provide the data/graph structure; graph creation requires data templates. Device templates link the selected graphs and are available in Add/Edit Device. Assigning a generated template creates live native graph/data instances and pushes the device's SNMP settings into Cacti's poller cache. Cacti owns RRD creation and updates. Uploads themselves create no live device or data instances. Files and metadata are retained in database chunks with SHA-256 verification. View access follows the plugin realm; upload/template creation requires management realm 3.

Saved MIB configurations can be edited in place. Save updates the current data source, graph, or device template while retaining its native ID. Linked graph items, templated data source settings, poller caches, and RRD bounds/types are updated without recreating data sources or discarding history. The graph editor’s Save control also persists existing-template changes. Duplicate names and stale edit sessions are rejected. Existing collection methods and graph source groups are retained; changing them requires a new template. A polling profile change on an instantiated data source requires RRD migration and is rejected.

Limits: 8 files, 1 MiB per file, 4 MiB per upload, 512 object definitions and 512 selected metrics. Missing dependencies and duplicate template names are reported before persistence. IF-MIB interface indexes must be provided by the reviewer; this feature does not enumerate live tables; graph threshold lines are separate from alarm/severity rules. This workflow follows BLR pages 4 and 9 requirements for MIB parameter selection and device-type polling/graph templates, using the existing NMS parser/template workflow as its reference.

Topology cards display the saved device short name, or a generated type code when blank (CORE SW for the named core switch; CSW/SW/SRV/RTR/SNS prefixes for applicable types). Existing manual codes remain intact. Icons are centered above the code and the full device name remains available in the tooltip. The named core switch is selected before a generic switch fallback and is fixed at the canvas center: pointer/keyboard editing excludes it, old saved core coordinates are ignored, and the server normalizes its stored coordinates on layout saves. Other cards retain editable positions.


MIB dependencies and sample downloads are bundled in `shared/assets/mibs/`, with upstream sources and module notices recorded in `SOURCES.md`. The upload and Review Again flows use the plugin's in-process PHP SMI reader. They require no Internet, `snmptranslate`, system MIB installation or writable plugin parsing directory. Transitive imports resolve from saved repository files and bundled modules. Original uploaded bytes remain checksum-verified in the database. UTF-8/BOM, CRLF and UTF-16 BOM files are supported (UTF-16 conversion uses PHP iconv). Missing vendor modules are named explicitly; the original file can still be saved, but unresolved objects cannot create templates. Upload those dependencies and use Review Again.

PHP must still permit file uploads and have a writable upload temporary directory; errors identify PHP upload limits, missing temporary files and write failures. Keep bundled modules read-only. The legacy optional command-line comparison parser uses protected `protocols/snmp/mibs/storage/`, but normal uploads never invoke it.

### Device diagnostics and BLR discovery coverage

Device Mgmt, the Diagnostics tool selector, topology device details and map device details all use the saved Device Diagnostics assignment. Disabled devices and devices without selected methods expose no diagnostic actions; the collector continues to enforce the same selection. Topology cards open details in view mode and remain draggable only in edit mode. Device Diagnostics also displays a read-only discovery summary from saved Protocol Config, using the same method selection, configuration hash and freshness rules as topology links. Diagnostic ARP reads the collector cache; remote IPv4/IPv6 neighbour observations are collected through SNMP/IP-MIB, and learned MAC observations through BRIDGE-MIB/Q-BRIDGE-MIB.

BLR sections 5.3.2.1.1 and 5.3.5.3.1 are partially covered: LLDP/CDP Layer 2 neighbour discovery, IP-neighbour/MAC observations and native Cacti subnet reachability discovery are implemented. This is not a complete routed Layer 3 topology, a combined IP/port-scanning discovery wizard, or verified real-time topology refresh. Those requirements remain open; indirect ARP/FDB evidence must not be promoted to confirmed physical links.

### Live diagnostic queue and result delivery

The diagnostic page submits once and reads job status automatically every 500 ms until completion. Its Run button and method selector are disabled while pending; repeat submissions for the same owner/device/tool return the existing job. Results and errors render as text without HTML interpretation. The collector checks the durable database queue once per second. Job ownership, device access, status and configuration are checked against that same database. The listener rechecks the explicitly requesting user’s registered plugin realm, rather than a web-only filename map that is absent in a CLI listener.

Topology Configuration → Device Connections contains the discovery and diagnostics actions beside existing connection results, using the same saved method selection, protocol gates, configuration hash and freshness rules as topology device popups. Legacy Discovery & Diagnostics URLs redirect to Device Connections. Discover Now queues only that authorized device through its assigned collector; diagnostics opens only its saved diagnostic choices. Layer 2 LLDP/CDP links are confirmed neighbour adjacencies; IP-MIB IPv4/IPv6 and BRIDGE/Q-BRIDGE MAC results remain observations and do not constitute a complete routed Layer 3 topology.

All diagnostic links in Device Mgmt, topology, map details and Topology Configuration use one shared popup with saved-method selection, Run Diagnostic, live queued results and Close. Direct diagnostic URLs open the same popup and retain the normal server page as a no-JavaScript fallback. Opening the popup does not run a test; Run Diagnostic submits the existing CSRF-protected queue endpoint. The options endpoint enforces the same management/device access and selected-method checks. Output uses textContent, requests remain same-origin, closing stops result polling without cancelling the collector job, and no iframe or security-header change is required. Live checks verified completed Ping and ARP readings and consistent iPerf3 selection from topology/direct URLs.

### MIB graph review and large selections

Object review and inspection use the shared gray pagination footer (10, 25, 50, 100 or All). Select All includes every readable numeric object across pages; Select Matching includes the current search, and Clear Selection clears every page. Paging/filtering preserve selection and edits. Reviews support up to the parser limit of 512 definitions, with packed JSON submission to avoid PHP `max_input_vars` truncation. A trailing marker rejects incomplete forms when JavaScript is unavailable.

Indexed objects start with an empty full instance OID and expose an Instance Index field. Enter the real device index obtained by SNMP walk, or the complete OID. The server validates both against the parsed base OID and rejects conflicting entries. Missing indexes open and focus the relevant object, even on another page. Scalar `.0` instances are derived automatically. No table index is guessed.

Each numeric metric exposes native Line 1/2/3 or Area, Average/Minimum/Maximum/Last consolidation, color, legend, optional Current/Average/Maximum statistics, and optional lower/upper threshold HRULEs. The confirmation table shows these exact choices before any template is saved. Threshold lines are visual graph items, not alarm rules or SNMP writes; device threshold OIDs remain separately selectable readings. Integration QA verifies native graph items, zero thresholds, safe input references, explicit multi-part indexes, invalid settings and 120 packed selections in isolated temporary tables.

MIB review automatically fills declared numeric bounds along with names, syntax-derived data source types and units. Fetch Device Inputs reads authorized, enabled SNMP devices’ Generic OID inputs and indexed SNMP polling OIDs, RRD bounds and linked native graph styles, colors, legends, statistics and named threshold lines. A unique configured instance fills automatically; multiple configured instances require selection. New template names remain editable and are not overwritten with existing unique names. Unconfigured objects retain MIB defaults and require their actual device indexes. Add/Edit Device uses the generated device template to activate native graphs/data sources; Cacti owns RRD paths and creation. The fetch is read-only and does not modify existing graphs or RRD files.

### General Diagnosis

Open **Configuration → General Diagnosis** from the main menu to test an IPv4 or IPv6 address without creating a device. Use **Add Protocol** to reveal the selected protocol’s inputs; remove a protocol to exclude it from the run. The page reuses the Add Device diagnostic controls: Ping, UDP/ICMP/TCP Traceroute, ARP, TCP/UDP iPerf3, Pathchar and Netperf, including their packet, hop and duration limits. Selected methods run sequentially on the current Cacti collector, with a summary and raw output for each result. The **Records** tab keeps your saved runs, including their target IP, and reuses the device diagnostic Method/Status/date filters, 10/25/50/100-row pagination, and Summary/Raw data views. Viewing or filtering records never starts another test. ARP looks up only the entered IPv4 address in the collector's neighbour cache; it is unavailable for IPv6. Other methods require the corresponding collector tool and target service, where applicable.

Requests require device-management permission, the ICCT NMS page realm and a valid CSRF token. Ad hoc jobs use `host_id=0` and an immutable validated request snapshot in the existing diagnostic queue. Workers recheck the owner, collector and request signature; device jobs retain their device-access and saved-profile checks. Upgrade through Cacti Plugin Management to install the nullable request column and register the page. No device or diagnostic profile is created by this page.

### Managed diagnostic listener on systemd collectors

When Cacti's poller uses a one-shot systemd service, its child listeners are stopped with the poller's control group. Install `shared/deployment/icct-nms-diagnostics.service` as a separate enabled service to keep diagnostics available between poller runs. The supplied unit uses the standard `/var/www/html/cacti` path and `apache` account; adjust both for the installation. In Cacti's `include/config.php`, set `$config['icct_backend_diagnostic_listener_launcher'] = 'service';` so the poller does not also launch the listener. Use `systemctl enable --now icct-nms-diagnostics.service` after installing the unit and reloading systemd. The worker retains its device, owner, protocol selection, and registered plugin realm checks; The database is the sole diagnostic queue and result store.

### Device preset inheritance

Add/Edit Device loads the latest non-secret SNMP, CDP, LLDP, SSH and Serial protocol defaults. Saving records only the names of fields that differ from the preset. Those fields retain the device's own saved values; the other fields continue to load current defaults on later edits. Matching a preset value again restores inheritance. Preset values and other devices are never changed by a device edit. Credentials, connection endpoints, addresses and placement remain device-specific. Existing configurations without tracking retain values that differ from current defaults. Form inheritance takes effect when editing; the device's operational settings are updated by an explicit Save. Graph and Data Query tabs use native Cacti template associations.

### Fault measurement inputs

Fault rules support existing graph-associated Cacti data sources and direct numeric SNMP OIDs. Direct SNMP rules store a parameter name, full instance OID, units and positive scale multiplier; the assigned collector uses the device's configured endpoint and SNMP credentials without creating a graph. Readings can be compared Above, Below, Outside Range, Equals or Not Equals. Equality conditions use numeric enumeration codes, not string labels. Source storage bounds are no longer copied into alarm thresholds. The form shows the latest saved fault reading after polling, and missing/unsupported values remain Unknown. Existing graph-based rules remain compatible. Each rule evaluates independently; notification preferences remain stored but inactive controls are omitted. Direct SNMP results are snapshots for fault evaluation, not an RRD history. Collection caches repeated OIDs per device, limits each request to a 10-second timeout and one retry, and stops initiating requests after the per-device budget (10–60 seconds).

Fault SNMP parameter selection uses this device’s resolved Cacti SNMP inputs and numeric scalar definitions from active uploaded MIBs for the selected device type. It fills the full OID, parameter name and declared raw units where available; manual edits remain available. Selecting a parameter previews a numeric reading using the saved device SNMP credentials, with device access and CSRF checks. Save a new device and its SNMP setup before reading. Table indexes are taken from resolved device inputs, never invented from a MIB. Scaling is hidden and automatic for explicit MIB unit factors (tenths, hundredths, thousandths or a declared 0.1/0.01/0.001 factor); unknown factors retain the raw value. Existing saved conversion factors are preserved until another parameter is selected. Graph transformations and data validity bounds are not copied into alarm thresholds.

### Syslog receiver (1.2.2)

In Device → Protocol Config, add Syslog, select Severity and Facility values, enter optional Trigger Keywords / Match Strings, then Save. These three parameters also support Protocol presets and device overrides. The sender address comes from the device hostname/IP; UDP and TCP are accepted by default. Keywords match any configured phrase, case-insensitively; an empty list accepts all messages. The combined keyword length is limited to 148 characters. Syslog is available in Protocol presets, device setup, and Device View → Syslog. The device view shows its saved settings and received messages with severity colors, search, duplicate counts, and pagination. The standalone Syslog Console and its navigation links have been retired; old device-specific console links redirect to that device’s Syslog tab. Events remain scoped by Cacti device permissions, and receiver services and retained events are preserved.

On RHEL, run `sudo bash plugins/icct_nms/protocols/syslog/rhel/install_syslog_rhel.sh /var/www/html/cacti` after the plugin schema upgrade. The default is TCP and UDP port 514. To change it, run `sudo env SYSLOG_PORT=1514 bash plugins/icct_nms/protocols/syslog/rhel/install_syslog_rhel.sh /var/www/html/cacti`. The installer saves the port and updates existing ICCT local forwarding. To enable local journal forwarding for the first time, run the companion `enable_local_syslog_rhel.sh` as root. It reads the saved port. Configure devices to send to that same port. On SELinux Enforcing hosts, make sure the chosen TCP and UDP port is permitted for rsyslog (`syslogd_port_t`) before applying the change. Set `OPEN_FIREWALL=1` to add the configured TCP and UDP port through firewalld. The installer validates rsyslog and retains its previous configuration on failure. The worker imports `/var/log/icct-nms/remote.ndjson`; a daily timer retains events for 90 days. Devices must forward messages to the collector. Unmapped senders, disabled devices/protocols and messages outside the selected severity, facility, keyword or transport policy are discarded.

The base schema contract remains 1.2.0; this release adds three plugin-owned Syslog tables. Network reception uses rsyslog; Cacti remains authoritative for device identity and access.


## Feature organization

Page implementations live in their feature's `controllers/` folder. Diagnostic workers live in `inventory/diagnostics/cli/`. HTTP navigation, forms and AJAX use those feature controller paths directly. `setup.php` and `INFO` are Cacti plugin metadata and remain at the root.

Feature folders own their CSS, JavaScript, templates, and services. Cross-feature code belongs in `shared/`. `shared/assets/` contains fonts, icons, MIBs, maps, and third-party browser libraries. `protocols/snmp/mibs/storage/` contains protected MIB working files; `shared/database/` contains the schema. All general service installation files belong in `shared/deployment/`.

## Folder structure

The root contains only `setup.php`, `INFO`, `README.md` and the feature folders: `protocols/`, `dashboard/`, `inventory/`, `graphs/`, `ports/`, `fcaps/`, `presets/`, `configuration/` and `shared/`. Feature controllers are the HTTP routes; CLI workers live with their feature. Shared assets, database schema, and deployment files live under `shared/`.

The old root PHP wrappers have been removed. The root `.htaccess` internally maps existing page URLs to feature controllers, preserving query strings, fragments and POST bodies. On Apache installations with `AllowOverride None`, install `shared/deployment/apache-routes.conf` in Apache’s `conf.d` directory (adjust its plugin path if needed), validate with `httpd -t`, and reload Apache. The live RHEL instance uses this configuration.

Version 1.2.3 converts the legacy rack groups during Plugin Management upgrade. Occupied rack IDs, devices and reservations are retained as separately named presets; empty duplicate copies are removed. A backup of the previous catalogue is retained in plugin metadata.


Syslog functionality from `icct_nms_v1.3.2_COMPLETE_prod_auto_availability.zip` is selectively integrated. The existing receiver, preset/device settings, and device-scoped event history remain in use. Native Cacti availability transitions for Syslog-enabled devices appear with origin `Availability` and transport `internal`; received UDP/TCP events have origin `Device Syslog`. Initial collection establishes a baseline without generating historical failures. A database-scoped lock prevents overlapping collectors, and a transaction commits each event with its state. Ordinary Syslog severity/facility/keyword filters apply to received messages; internal availability events follow Cacti status changes independently. The standalone Syslog Console remains removed.

The additive Syslog migration is `icct_nms_schema_syslog_availability_migration()` in `shared/services/schema.php`; plugin installation/upgrade runs it. `protocols/syslog/cli/syslog_availability_sync.php` can run the same collector manually. The imported RHEL installer includes corrected feature paths and a spool capture self-test; applying source updates does not rerun it or replace a working rsyslog configuration.


Database compatibility with the supplied v1.3.2 ZIP: the four `plugin_icct_nms_syslog_*` tables and the native `sites`/`host` Map storage are compatible. `shared/database/schema.sql` also includes the ZIP's four `plugin_icct_nms_ntp_*` and five `plugin_icct_nms_netflow_*` tables, using their original names and definitions. These tables prepare storage only; NTP and NetFlow application modules and workers still require a separate integration. VM chrony/NTP clock synchronization is independent of these per-device monitoring tables.


### Discovery and GNSS workers (1.4.0)

Discovery uses the existing **Topology Configuration → Networks**, **Discovered Devices** and **Device Connections** screens. Choose combined ICMP, SNMP, TCP ports, CDP and LLDP in Add/Edit Network. Discover Now starts Cacti's native automation and an additional bounded evidence job on the assigned collector. Cacti's scheduled runs are mirrored by the discovery worker. The native Automatically Add to Cacti option retains its native rule/template behavior; otherwise Review / Add opens the existing Add Device wizard. Graph and data query selections stay in its existing steps. Range observations alone never create physical links.

Saved SNMP credential sets remain in Cacti. Results contain observations, not passwords. Repeated review uses native host IDs and a database lock; ambiguous identities require Device Mgmt review. Completed evidence survives cancellation and retry. Existing status/identity changes are recorded in the plugin event journal and reported through existing dashboard notifications.

Register each remote collector through Cacti’s existing **Remote Data Collector installation** workflow, which creates its native poller record on the primary server. Manage the registered collector through **Cacti Backend → Data Collection → Data Collectors**. Install this plugin and both workers on each collector. The worker uses that collector's native `poller_id` and Cacti's primary database connection; when the primary is unavailable it stops and retries, rather than using stale local permissions. The main server does not scan on behalf of a remote collector.

On RHEL, with the plugin at `/var/www/html/cacti/plugins/icct_nms`, PHP CLI, Python 3 and native Cacti SNMP tools already installed:

```sh
sudo install -m 0644 /var/www/html/cacti/plugins/icct_nms/inventory/discovery/deploy/icct-nms-discovery.service /etc/systemd/system/
sudo install -m 0644 /var/www/html/cacti/plugins/icct_nms/inventory/discovery/deploy/icct-nms-location.service /etc/systemd/system/
sudo systemctl daemon-reload
sudo systemctl enable --now icct-nms-discovery icct-nms-location
sudo systemctl status icct-nms-discovery icct-nms-location
```

Adjust service paths/user/group for other installations. Collection and the shipped UI assets do not require Internet access. Native ICMP probing needs Cacti's normal ping permissions. TCP scans cover explicitly selected ports (1–65535), up to 4096 addresses and 262144 address/port combinations per job.

Configure GNSS through **Presets → Site → Configure GNSS** beside the appropriate collector. Supported inputs are vendor SNMP coordinate/fix OIDs, NMEA TCP/UDP, USB/RS-232 serial, local NMEA files and gpsd TPV. Select the actual receiver transport; a generic model cannot supply vendor OIDs automatically. Coordinates update the existing Map/Birds Eye poller marker without overwriting the saved site. Invalid, future or stale fixes do not appear as a current position. Birds Eye uses logical positions when coordinates are absent, not inferred geographic distance.

For file input, place a current checksum-valid NMEA file under `/var/lib/icct-nms/gnss/` and grant the service read access. For serial, allow the service user access to the receiver device; the supplied RHEL unit uses the `dialout` group. Allow only the configured receiver/collector traffic through the existing firewall. SNMP uses the selected Device Mgmt device's credentials. A GNSS device must belong to that collector. Real hardware and remote receiver connectivity require site-specific verification.

Map View shows native LNMS/pollers. Birds Eye View also shows independent Cacti servers paired through local discovery. Cross-collector connections are derived from existing manual or fresh CDP/LLDP device links; link Up/Down comes from collected interface readings. Missing readings are not shown as a healthy link. Dashboard refresh is saved per user (5–3600 seconds).


### Segment and device type starter presets (1.4.25)

Install/upgrade supplies 10 editable segments and 19 device type profiles, using the existing
classification and preset tables. IDs are resolved from saved segments; no Cacti device or
segment ID is assumed. Existing matching profiles retain their icon, shape, physical port
count, visibility settings and uploaded images. Missing images receive one of 15 bundled SVG
illustrations based on the established icon catalogue. Port counts remain unknown unless saved
by the operator; a starter does not invent observed hardware ports.

The one-time seed marker prevents later upgrades from recreating deleted starters, undoing
renames or restoring intentionally removed images. All assets are shipped locally, including
Image View, preset thumbnails/edit previews and Device Image. Custom uploads remain PNG,
JPEG or WebP; bundled SVG support does not permit SVG uploads.

### Cisco Router and Switch SNMP Core

The installer resolves both Cisco SNMP Core exports by Cacti hash. If setup reports missing dependencies, import the two Core XML files in Cacti and run `php plugins/icct_nms/installation/cli/cisco_core.php` from the Cacti root on the main poller.

Select the router or switch template and save the device with SNMP enabled. Both link Polling Time, Uptime, Cisco CPU Usage and Interface Statistics. The router also links BGP and HSRP. Select the desired interfaces, peers and graph types under Data Query. Existing devices can add missing queries there without changing templates.

Four additional CISCO-ENVMON-MIB queries discover temperature, voltage, fan and power supply sensors. Each successful query creates missing native graphs by sensor index for available values and states. The fan graph reports state, not RPM. A device exposing no supported objects produces no sensor graphs. RRD readings follow the Cacti polling schedule.

Under Alarms → Graph alarms, select a measurement to see its editable RRD rules. The Cisco device editor lists indexed presets after Cacti creates the corresponding graph. Device Type presets show all options linked to the template. One rule applies to each matching graph index. Existing administrator presets, including intentionally empty lists, take precedence.

The installer prepares temperature, voltage, fan, power, CPU, uptime, polling time and interface alarms, plus router BGP and HSRP alarms. New rules start disabled with email and audio off. Review limits before enabling them, especially the example 12 V rail range (11,400–12,600 mV). State alarms use the ENVMON values for warning, critical, shutdown, absent and nonfunctional sensors.
