# Cacti NTP and NetFlow templates

Portable template exports kept outside the `icct_nms/` plugin directory for copying into another repository or importing into another Cacti installation.

| File | Contents |
| --- | --- |
| `icct_nms_ntp_templates.xml` | NTP data input method, multi-output data template, 17 graph templates, and NTP Monitoring device template |
| `icct_nms_netflow_templates.xml` | NetFlow data input method, multi-output data template, 10 graph templates, and NetFlow Monitoring device template |

Exported from the ICCT NMS 1.4.57 template generators. Stable template hashes match the plugin's native provisioning, so these are the same templates used by the plugin, not a second set.

## Import

1. Install ICCT NMS 1.4.57 or a compatible later version on the destination Cacti instance. These XML files define templates; they do not include the collection scripts or plugin database schema.
2. In Cacti, open **Import Templates**, select the relevant XML file, and select a Data Source Profile matching the intended polling interval.
3. Import the templates. Review existing-template overwrite options before replacing any locally customized templates.
4. Configure NTP or NetFlow on the device in ICCT NMS, or assign a configured device type through network automation. The plugin provisions the graphs against one shared data source per protocol and device.
5. Configure thresholds through the shared graph-data-source alarm picker.

NTP uses the configured direct NTP, local chrony, or SSH collection method. NetFlow additionally requires the running receiver/importer and an exporter sending traffic to its configured address and port. Importing XML alone does not enable or configure collection.

The exports contain no device addresses, credentials, device assignments, alarm rules, or historical measurements. Copying these files to another Git repository is safe; runtime dependencies must still be installed on the destination server.

## Regenerate

From the repository root, using PHP 8 or newer:

```sh
php -r 'require "icct_nms/protocols/ntp/services/ntp_templates.php"; file_put_contents("cacti-templates/icct_nms_ntp_templates.xml", icct_nms_ntp_template_xml());'
php -r 'require "icct_nms/protocols/netflow/services/netflow_templates.php"; file_put_contents("cacti-templates/icct_nms_netflow_templates.xml", icct_nms_netflow_template_xml());'
```

These generators do not connect to a database or collect measurements. Formatting whitespace in the checked-in exports does not affect import.
