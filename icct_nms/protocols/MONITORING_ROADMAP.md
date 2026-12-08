# Protocol monitoring roadmap

Use this guide when adding or extending a device monitoring protocol in ICCT NMS. Carry the same measurement definitions, Cacti template selections, and preset values through manual Add/Edit Device and discovery automation. NTP and NetFlow/IPFIX are the existing script-based examples. SNMP shows where native Data Queries and Graph Rules already provide the required functionality.

## BLR requirements to trace

The references below are to Chapter 5 of BLR.pdf. Page numbers are the PDF page positions.

| BLR clause | Design and verification |
| --- | --- |
| §5.3.2.1–§5.3.2.2, pp. 6–7 | Discover through the configured network and collector, classify the result, and maintain one Cacti inventory device. Verify both automated creation and the interactive review path. |
| §5.3.3.1, pp. 8–9 | Reuse Cacti availability monitoring and applicable SNMP/MIB data sources. Check how the device is monitored when SNMP is unavailable. |
| §5.3.3.2, p. 9 | Provide reusable polling and graph templates. List the selected Device Type's templates in Add/Edit Device and let the operator choose the applicable templates for the device. |
| §5.3.3.3, p. 9 | Verify synchronization status and source, offset, jitter, and delay against the actual collection method. Check units and historical readings. |
| §5.3.3.4.1–§5.3.3.4.4 and §5.3.3.4.6, pp. 9–10 | Verify supported flow formats, persistence, LAN/WAN history, filtered graphs and reports, and over-utilization attribution where the exporter provides the required evidence. An aggregate bandwidth graph alone establishes only aggregate history. |
| §5.3.3.4.5, p. 10 | Track network anomaly detection separately. Verify findings and their evidence against this clause. |
| §5.3.3.5, p. 10 | Verify the reports required for the protocol against the underlying readings or records, including their filters and time ranges. |

For each new protocol, record which clauses it addresses, the device or fixture used to verify them, and any equipment or evidence still required.

## End-to-end flow

```mermaid
flowchart TD
    Input["Cacti Data Input Method or existing Data Query"] --> Data["Data Template and per-device Data Source"]
    Data --> Graph["Graph Template"]
    Graph --> DeviceTemplate["Cacti Device Template"]
    DeviceTemplate --> Preset["Protocol Preset with settings and compatible templates"]
    Preset --> Type["Device Type with protocol choices, templates and alarm rules"]
    Type --> Network["Discovery Network and Cacti Automation"]
    Type --> Wizard["Add/Edit Device"]
    Network --> Assignment["Saved device settings and native associations on one Cacti host ID"]
    Wizard --> Assignment
    Assignment --> Poller["Assigned Cacti poller and RRD history"]
    Poller --> Views["Device graphs, readings, reports and graph alarms"]
```

| Cacti object | What to define or reuse |
| --- | --- |
| Data Input Method | How the poller obtains the reading. Prefer an installed native SNMP method or Data Query where it supplies the required values. Use a plugin script for measurements that need protocol-specific collection or decoding. Pass the Cacti host ID and resolve the saved device and collector settings from it. |
| Data Template and Data Source | The Data Template defines output names, RRD data types, limits, heartbeat, and the Data Source Profile. A Data Source is the instance on a device. Multiple graphs of the same measurements should share that source. Choose cadence and retention through a compatible Cacti profile. |
| Graph Template | The series, units, aggregation and presentation. Reference the existing Data Template outputs. Verify the same values and time window in graph-backed readings. Reuse the existing source when adding a summary, as the NetFlow Traffic Summary does. |
| Device Template | The native package of Graph Templates and Data Queries associated with the host. Preserve its existing associations when adding a protocol. Cacti maintains the resulting graph instances and poller items. |
| Data Query | Discovers indexes such as interfaces when rows vary by device. Use the native query and index association for those graphs. A device-wide script measurement can provision its selected graphs without an interface query. |

Keep template identities and RRD field names stable. Provision through the existing plugin install or upgrade path and Cacti template APIs. Review any RRD schema change as a migration so existing graph IDs and archives stay usable.

Seed starter presets by stable key only when their database entry is missing. Reuse saved selections, connection settings, alarm rules, and native rule IDs on reinstall and upgrade. An explicitly empty or reduced rule list is a saved choice. Run the [preset reinstall integration test](../installation/cli/preset_reinstall_integration.php) after changing installer or preset code.

## Configure and onboard a device

1. **Protocol Presets.** Define the default connection and measurement settings. Select the compatible Data Template, Graph Templates, Device Template, and Data Queries where applicable. Validate the selection on save against Cacti's installed dependencies. Connection secrets and device-specific trust decisions belong to the device configuration. [Protocol preset service](shared/services/protocol_preset_service.php)
2. **Device Types.** Link or configure the protocol preset for the type. Choose which protocols are enabled and which are configured but disabled. Set the native template or matching Device Rule, select any required indexed Graph Rules, and set the type's alarm policy. An explicit empty alarm selection should remain empty. The type overrides the protocol defaults for a new assignment. [Device Type service](../presets/services/device_type_service.php)
3. **Discovery Networks and Automation.** Select the site, Cacti poller, discovery methods, and onboarding Device Type for the network. Cacti owns the discovery result and host identity. During automated onboarding, resolve any selected matching Device Rule before attaching NTP or NetFlow graphs. Apply the type's protocol settings and copy its alarm policy to the new host. Network-level CDP/LLDP options can add neighbour discovery. For interactive review, the selected type and template from the wizard are used. [Automation onboarding](../inventory/discovery/services/automation_onboarding.php) · [Discovery workflow](../inventory/discovery/services/discovery_workflow.php)
4. **Add/Edit Device.** Selecting a Device Type prefills the available protocol settings and template choices. Save Basic Information to establish the native host ID and classification. Save the enabled protocol configuration through its existing assignment service. When opening an existing device, show its saved settings, graph choices, and alarm policy. Use the type defaults for a new assignment and preserve saved overrides, disabled states, and explicit removals. [Device save service](../inventory/services/device_service.php) · [Wizard presets and saves](../inventory/js/wizard.js)
5. **Poll and review.** Check the native associations and the assigned poller before reviewing **Device → Graphs**, protocol readings, and reports. For thresholds on polled measurements, use the shared **Alarms** Graph Template and Data Source workflow. Treat an absent, stale, or unsupported observation as unknown and use zero only when measured. Preserve raw event or flow evidence in the appropriate protocol view.

A **Device Rule** matches discovered device identity to a Cacti Device Template. A **Graph Rule** matches eligible indexed data, such as SNMP interfaces, and instantiates the appropriate graph. For device-wide NTP and NetFlow measurements, selecting the Graph Templates in the protocol preset is enough for the protocol provisioner to create the graphs. Create an indexed Graph Rule when the new requirement actually calls for indexed matching.

## Existing examples

| Protocol | Follow the working path |
| --- | --- |
| NTP | The `ICCT NMS - NTP Collection` Data Input Method feeds `ICCT NMS - NTP Measurements`. The `ICCT NMS - NTP Monitoring` Device Template groups native graphs. Select compatible graphs in the preset and verify the readings and alarm data sources on the resulting device. [Native NTP templates](ntp/services/ntp_templates.php) |
| NetFlow/IPFIX | The receiver imports flow records. The `ICCT NMS - NetFlow Collection` Data Input Method measures them through `ICCT NMS - NetFlow Measurements`. The `ICCT NMS - NetFlow Monitoring` Device Template groups the graphs and measurement query. The Traffic Summary uses the same RRD as the individual measurement graphs. [Native NetFlow templates](netflow/services/netflow_templates.php) |

## Where to connect a new protocol

The hook registrations are in [setup.php](../setup.php). Cacti registers one callback per plugin for each hook. Extend the existing dispatcher and call the same validated assignment service used by Add/Edit Device. Leave core scheduling and graph creation with Cacti.

| Cacti hook | Existing use and extension point |
| --- | --- |
| `api_device_new` | The existing device-created callback detects native discovery context and hands off to shared onboarding. Add the new protocol's onboarding stage there when it can be configured from a preset. [Device-created callback](syslog/services/syslog_service.php) |
| `add_graph_template_to_host` | Shared dispatcher handles recognized protocol template associations, including eligible NTP and NetFlow selections. Trigger only for a known compatible template. [Template dispatcher](shared/services/template_lifecycle.php) |
| `run_data_query` | Shared dispatcher handles query-related updates and the NetFlow measurement query. Use the native query path for indexed metrics and preserve the existing SNMP behavior. [Query dispatcher](shared/services/query_lifecycle.php) |
| `create_complete_graph_from_template` | NetFlow also handles native graph creation through this hook. Check whether an existing association hook already covers the new protocol. [NetFlow template lifecycle](netflow/services/netflow_template_lifecycle.php) |
| `poller_output` and `poller_bottom` | Existing post-collection callbacks process observations and alarms. Numeric collection belongs to the Data Input Method on the assigned poller. [Polling callbacks](../shared/services/polling.php) |

Use the existing hook deferral when Cacti attaches templates before the Device Type has been saved. Otherwise the first callback could provision global defaults ahead of the intended type. Onboarding records the initial resolved preset and progress by host, uses the same snapshot on retry, and retains existing assignments. Make callback re-entry and repeated saves safe so the same host keeps one set of applicable sources, graphs, and alarm rules. If a required device credential or approval is missing, keep setup pending for the operator. [Onboarding state and hook deferral](../inventory/discovery/services/onboarding_snapshot.php)

For asynchronous inputs, use the appropriate receiver or importer. NetFlow's receiver persists exported flow records and Cacti polls numeric aggregates from them. Endpoints, filterable flow records, and anomaly evidence still come from the flow store. Apply the same principle to event protocols such as Syslog and SNMP Traps. Create a graph only when the requirement includes a defined numeric measurement. [NetFlow implementation](netflow/README.md) · [NTP implementation](ntp/README.md)

## Verification before delivery

- **Native Cacti chain.** Verify the Data Input Method and its real or fixture output, the Data Template and poller mappings, selection compatibility, Graph Template rendering, and Device Template associations. Confirm the RRD and displayed readings agree on units and aggregation. [Installed template check](../installation/cli/check_protocol_templates.php)
- **Manual and automated onboarding.** Use the same Device Type in both paths. Compare enabled states, settings, graphs, associated queries, and alarm rules. Save twice, retry an interrupted onboarding, and load the device in Edit Device. Confirm existing devices keep their saved choices after a preset edit. [Onboarding unit test](../shared/tests/automation_onboarding_test.php) · [Wizard defaults test](../shared/tests/protocol_defaults_test.js)
- **Collection and alarms.** Check the assigned collector, stale and missing samples, valid zero values, and unauthorized device access. Verify alarm trigger and recovery from readings, and use separate evidence for any anomaly-detection requirement. [NetFlow native integration test](netflow/tests/native_sync_integration.php) · [NTP template selection integration test](ntp/tests/compatible_selection_integration.php)
- **Upgrade and rollout.** Use a marked disposable Cacti database for fixture-based integration tests. Compare an existing device's data sources, graph IDs, overrides, alarms, and history before and after upgrade. Confirm the deployed application reads fresh data and renders the intended graphs.
