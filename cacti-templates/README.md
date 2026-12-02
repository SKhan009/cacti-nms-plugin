# Cacti NTP and NetFlow templates

Portable template exports kept outside the `icct_nms/` plugin directory for copying into another repository or importing into another Cacti installation.

| File | Contents |
| --- | --- |
| `icct_nms_ntp_templates.xml` | NTP data input method, multi-output data template, 17 graph templates, and NTP Monitoring device template |
| `icct_nms_netflow_templates.xml` | NetFlow data input method, multi-output data template, 10 graph templates, and NetFlow Monitoring device template |

Regenerated and validated against the current ICCT NMS 1.4.57 template generators on 3 December 2026 (plugin changes through main commit `077341b7`). Stable template hashes match the plugin's native provisioning, so these are the same templates used by the plugin, not a second set.

## Import

1. Install ICCT NMS 1.4.57 or a compatible later version on the destination Cacti instance. These XML files define templates; they do not include the collection scripts or plugin database schema.
2. In Cacti, open **Import Templates**, select the relevant XML file, and select a Data Source Profile matching the intended polling interval.
3. Import the templates. Review existing-template overwrite options before replacing any locally customized templates.
4. Configure NTP or NetFlow on the device in ICCT NMS, or assign a configured device type through network automation. The plugin provisions the graphs against one shared data source per protocol and device.
5. Configure thresholds through the shared graph-data-source alarm picker, or use the alarm rules saved in the selected device type. Manual Add Device and network automation provision one NetFlow source and ten graphs; both retain a device-owned copy of the type’s alarm rules.

NTP uses the configured direct NTP, local chrony, or SSH collection method. NetFlow additionally requires the running receiver/importer and an exporter sending traffic to its configured address and port. Importing XML alone does not enable or configure collection.

The exports contain no device addresses, credentials, device assignments, alarm rules, or historical measurements. Copying these files to another Git repository is safe; runtime dependencies must still be installed on the destination server.

The latest report timestamps, automatic refresh, diagnostic-style history, and device type onboarding fixes are plugin code changes. Install the current plugin alongside these exports; those behaviors are not encoded in Cacti template XML. The regenerated XML content is unchanged because the template definitions and stable hashes have not changed.

## Collection script paths on another Cacti server

Install the complete `icct_nms` plugin under the destination Cacti root. Do not put these scripts in Cacti's `scripts/` directory or copy only the two PHP files: they require the plugin services, database schema and device assignments.

| Protocol | Path relative to the Cacti root |
| --- | --- |
| NTP | `plugins/icct_nms/protocols/ntp/metrics.php` |
| NetFlow | `plugins/icct_nms/protocols/netflow/metrics.php` |

For Cacti installed at `/var/www/html/cacti`, the exact paths are:

```text
/var/www/html/cacti/plugins/icct_nms/protocols/ntp/metrics.php
/var/www/html/cacti/plugins/icct_nms/protocols/netflow/metrics.php
```

For Cacti installed at `/usr/share/cacti`, replace `/var/www/html/cacti` with `/usr/share/cacti` in all paths and commands below.

## Install and configure collection

1. Download and extract the latest repository, then enter its `icct_nms` directory. Preview installation before running it:

   ```sh
   python3 install.py --cacti-root /var/www/html/cacti --plan
   sudo python3 install.py --cacti-root /var/www/html/cacti
   ```

   Supply matching offline dependency media where required. See [the installation guide](../INSTALL.md) for media selection, supported platforms and explicit online installation options. The installer installs/enables the plugin, provisions supported collector services and installs the native templates on both fresh installations and upgrades.

2. If the XML was already imported, the plugin uses the same stable template hashes. Do not create duplicate data input methods manually. Review locally customized templates before updating them.

3. Under Cacti **Data Input Methods**, verify the commands below. Keep the angle-bracket placeholders: Cacti substitutes its PHP path, installation root and device ID.

   **NTP**

   ```text
   <path_php_binary> -q <path_cacti>/plugins/icct_nms/protocols/ntp/metrics.php <host_id>
   ```

   **NetFlow**

   ```text
   <path_php_binary> -q <path_cacti>/plugins/icct_nms/protocols/netflow/metrics.php <host_id>
   ```

4. Configure each device in ICCT NMS, or select a configured device type when adding it manually or through network automation:

   - **NTP:** enable the protocol and configure direct NTP, local chrony or SSH collection. Local chrony measures the collector's clock; use a suitable remote collection method for a different target device.
   - **NetFlow:** enable the protocol, configure the collector address/port and configure the exporter to send flows there. The receiver/importer must be running and the configured network path must permit that traffic.
   - **Graphs and alarms:** use the selected device type's settings and alarm rules, or configure thresholds through the shared graph-data-source alarm picker. NTP creates graphs supported by the selected method; NetFlow provisions one shared data source and ten graphs.

5. Verify the installed template chain and NetFlow service:

   ```sh
   sudo php /var/www/html/cacti/plugins/icct_nms/installation/cli/check_protocol_templates.php
   sudo systemctl status icct-nms-netflow.service
   ```

   The read-only template check must report the NTP input, data template, 17 graph templates and poller mappings verified, followed by the corresponding NetFlow check with 10 graph templates. These are installed template counts, not a guarantee that every metric applies to every device. The installer also runs this check and fails if a template chain is incomplete.

6. After the configured data source polling interval, check device readings, the latest report date/time, graph updates and applicable alarm rules. A passing template check verifies installation; actual readings still require working protocol configuration, credentials where applicable and incoming NetFlow traffic.

No separate cron entry is needed for either `metrics.php`: Cacti's existing poller invokes these data input methods. NetFlow's receiver/importer runs separately to ingest exported flows. Importing XML alone does not install that service or enable automatic device provisioning and alarms.

## Regenerate

From the repository root, using PHP 8 or newer:

```sh
python3 cacti-templates/regenerate.py
# If PHP is not on PATH:
python3 cacti-templates/regenerate.py --php /path/to/php
```

`regenerate.py` validates graph counts and template references and writes `manifest.json` with SHA-256 checksums for both exports and their source definitions.

These generators do not connect to a database or collect measurements. Formatting whitespace in the checked-in exports does not affect import.
