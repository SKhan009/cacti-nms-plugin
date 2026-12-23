# SSH terminal installation

The PHP SSH client, browser terminal assets and strict-auth Guacamole source patch are bundled. Runtime uses the verified local build, a dedicated broker account, a separate Guacamole account and the administrator's explicit HTTPS origin. Password and key authentication never switch methods; host-key approval remains required.

Build the pinned native bundle on matching RHEL release and CPU architecture, using approved offline build prerequisites:

```sh
python3 installation/cli/native.py build --component guacamole-strict --bundle /media/guacamole-native
```

Include this directory in the offline release with `installation/cli/package.py --native-bundle /media/guacamole-native`, together with the matching OS package bundle. On the target, the release bootstrap verifies all files and configures SSH in one command:

```sh
sudo python3 install.py --cacti-root /var/www/html/cacti --ssh-origin https://nms.example.org
```

Use the exact browser origin, including a nonstandard HTTPS port. Provision the site's certificate and HTTPS virtual host first; setup does not create a certificate or bypass certificate verification. No Internet access is required by this command when the release carries its verified package and native bundles.

For a provisioned Cacti installation with the native bundle already installed:

```sh
sudo python3 protocols/ssh/configure.py --cacti-path /var/www/html/cacti --origin https://nms.example.org --web-user apache --web-group apache --poller-id 1 --native-bundle /media/guacamole-native
```

The adapter verifies installed native hashes against the pinned bundle, provisions `icct-nms-ssh.service` and `icct-nms-guacd.service`, retains SELinux enforcement, installs the scoped broker-socket policy, starts both services and checks access from the PHP account. Guacamole listens only on loopback port 4823 by preset default; `--guacd-port` explicitly selects another unprivileged port. The installer bootstrap uses `--ssh-guacd-port` for the same setting.

Existing encrypted credentials are retained. For an explicitly selected existing private store, use `--service-user` and `--state-directory` with its current noninteractive account and `/var/lib/<name>` directory. The bootstrap equivalents are `--ssh-service-user` and `--ssh-state-directory`. Setup rejects another account's directory, changed private keys, symlinks and a different existing configuration. It does not copy credentials, create devices, assign presets or enable monitoring.

Installation Checks verifies the strict native file hashes and the broker socket; it also reports both services independently. Device credentials and pinned host keys are validated separately when opening a terminal. Optional packages alone do not establish SSH readiness.

## Plugin terminal

Open **Open SSH Terminal (HTTPS)** from the existing device view or its SSH settings. **Test** performs actual host-key verification and authentication through the broker. **Connect** starts the bundled Guacamole display; **Disconnect** revokes its browser-bound authorization. No password or private key is returned to the browser. Terminal operations retain the device's monitoring switch and never create devices or replace host-key approvals.

Each console requires the native Inventory/protocol and device permissions plus management access. HTTPS by default, native CSRF tokens, one-use connection tickets, browser-session binding, live permission/revision checks and bounded authorization leases protect every operation. Browser certificate warnings must be reviewed by the user; the plugin does not bypass them or substitute an HTTP terminal.

## Cacti graphs and alarms

Installing or upgrading to 1.4.109 registers **SSH - NMS Health Reading** once. Its arguments are the Cacti host ID and a metric. Reuse that input for future device templates. The installer prefers compatible installed inputs and graph dependencies. The bundled [XML](cacti/icct_nms_ssh_health_templates.xml) supplies missing definitions offline.

The **SSH - NMS Device** template includes the **SSH - NMS Health Metrics** data query and three graphs. Use a Cacti data source profile matching the poller interval. Sites using a data input whitelist must approve the script through their normal review process. Existing hosts keep their device templates. Automation uses the selected device and graph rules, and each device still needs its own credential and verified host key.

| Graph | Metric | Disabled starter alarm |
|---|---|---|
| SSH - NMS CPU Usage | `cpu_percent` | Above 90% |
| SSH - NMS Memory Usage | `memory_percent` | Above 90% |
| SSH - NMS Uptime | `uptime_seconds` | Below 600 seconds |

Choose a severity and enable the desired rules in FCAPS. The query and input read the same cached Linux health sample. Stale or unsupported readings return `U`. Devices with different command sets require a compatible collection profile.

## Check SSH monitoring from the Cacti server

Run `php -q protocols/ssh/status.php` from the installed plugin directory as the Cacti poller user.
Each line reports one assignment. This reads stored state without opening a connection.
Exit 1 indicates no assignments or a monitoring issue. Exit 2 indicates a setup error.
A disabled assignment or one with monitoring off is informational.

Enable SSH monitoring for a Linux device and verify the server fingerprint independently before approval.
Monitoring uses the assigned Cacti poller and interval. During refresh, only a matching successful
sample within two intervals is eligible. A failed refresh invalidates it.
To reproduce a graph read, run `php -q protocols/ssh/metrics.php HOST_ID cpu_percent`
with the numeric Cacti host ID. The other fields are memory_percent and uptime_seconds.
The Script/Command input is SSH - NMS Health Reading. Unknown values return U.

## Native Cacti monitoring on Linux

Spine or cmd.php runs the existing SSH - NMS Health Reading Script/Command input.
Each monitored host needs an active Cacti data source using metrics.php. Hosts with
no such source receive no SSH health refresh. Interface and topology data refresh
alongside the health sample. Use status.php for read-only checks. Invoking metrics.php
manually can start a real connection.

The Linux adapter installs a single fixed sudoers command for the poller account
and sets native_input in the active SSH configuration. The poller and web user must
match on this installation. The command runs native_poll.php as the credential owner
with the web group and accepts a numeric host ID on stdin. The account never needs
a root login. Keep the Cacti installation and configuration under administrative control.
The script timeout must allow for authentication, commands and a two-second margin.
Missing or failed input returns U. Check last_success to verify collection.

The diagnostics listener and terminal gateway skip SSH scheduling in native mode.
Installations without native_input retain legacy background collection until upgraded.
The terminal still requires the broker and guacd. NTP and diagnostics keep their
existing services.


## Linux SSH startup checks

Cacti opens its log for append during CLI startup. For a dedicated Cacti log directory
such as /var/log/cacti, the installer resolves the directory before generating the systemd
write exception. The ACL stays on the individual file. Other log locations retain a file-only
exception so a shared directory such as /var/log is never made writable as a whole.

The installer checks the broker socket and the Guacamole SSH protocol response as the
configured web user. These checks do not log in to a device. Verify a monitored device
by checking that its last_success advances after a Cacti poll.

## Optional HTTP access for isolated Linux tests

HTTPS is the default. HTTP exposes the Cacti session, passwords, key uploads and terminal
traffic to interception or modification. Only use expendable test accounts on an isolated
network. From the plugin directory, run `sudo python3 protocols/ssh/http_test.py enable --minutes 60`.
The helper takes the host from ssh.config.local.json. Use --port for a custom HTTP port
and --config for a nonstandard SSH configuration file. This does not change Apache, Cacti
cookie settings or redirects. Browser POST requests require the exact enabled origin.

Run `sudo python3 protocols/ssh/http_test.py disable` to end access early. The time limit is
checked on each request. Switch to HTTPS before expiry to avoid interrupting a terminal.

For an isolated test network, `sudo python3 protocols/ssh/http_test.py enable --persistent`
keeps HTTP access enabled until disabled. SSH settings and the terminal automatically use
the current Cacti origin. The server still checks the approved scheme, host and port.
Idle session timeout and Cacti polling remain independent.

For same-machine SSH logs on RHEL, run
`sudo bash protocols/syslog/rhel/enable_local_sshd.sh` with the local inventory IPv4
address if there are several. This enables the standard local journal forwarder if absent.
Only loopback TCP sshd events use the local address for matching. The original source
stays in history. Enable Syslog TCP or Both and allow auth/authpriv and informational
messages. Remove /etc/icct-nms-local-sshd.ip to remove the binding.

## Interface discovery and terminal records

The SSH device template also uses SSH - Interface Statistics. Cacti's indexed script
input reads the existing collector snapshot. It does not open a second SSH connection.
After an upgrade, run `php installation/queries/install_ssh_interfaces.php` from the
plugin root with permission to install Cacti XML. Review the association under Data
Query and the matching names and indexes under Port Config. New or renamed interfaces
can take another Cacti cycle to appear. Missing counters are unknown. The query does
not add per-interface RRD graph templates. Hardware such as USB remains separate.

Management users can review browser terminal opens, credential tests, attempts and
confirmed connections under device Logs. Session end times come from the broker
session history while retained. Shell text, credentials and raw session IDs are
excluded. Direct operating-system logins remain in Syslog.

## Use the shared Cacti input for a new metric

### Select a reusable command profile

Use the existing **SSH Metric** field in a Cacti data template. Clone a template
before editing it if other devices should keep their existing Linux settings.
Leave the host ID binding and the output field unchanged.

| Command set | CPU | Memory | Uptime |
| --- | --- | --- | --- |
| Linux default | cpu_percent | memory_percent | uptime_seconds |
| Cisco IOS | ios__cpu_percent | ios__memory_percent | ios__uptime_seconds |
| MikroTik RouterOS | routeros__cpu_percent | routeros__memory_percent | routeros__uptime_seconds |

The double underscore separates the profile name from its metric key. Use one
profile per host. All enabled SSH sources on that host share one sample. An
unprefixed key uses the selected profile too. Conflicting profiles fail closed.
The administrator can install named profiles in /etc/icct-nms-ssh-templates/
using the same root ownership and permissions as the hash-based files below.
A local named file takes precedence over a bundled file in cacti/profiles/.
Only use profiles reviewed for the target device, firmware and read-only role.
The IOS and RouterOS examples have parser fixture coverage. Test SSH exec support
and command permissions on the target device before deploying them broadly.

Link the corresponding SSH-only graph templates to the Cacti device template.
The poller checks enabled, verified hosts, device rule assignments, graph rules,
explicit selections and removed-graph preferences. Missing graphs get their
native Cacti sources on the next eligible reconciliation pass. Existing graphs
are retained. Newly created sources can start collecting on the following poll.
Keep the Cacti automation graph setting enabled for automatic creation.

### Polling interval changes

Install a matching Cacti data source profile before changing the base poller
interval. The poller checks active local sources using the shared input and
updates their profile, step, heartbeat and poller records. Use local RRA
storage and RRDtool with create --source support. Migration retains a sibling
backup with the original bytes and last update time. Coarser steps consolidate
fine data, so retain the backups for full-resolution history. Plan disk space for
both copies. Check the Cacti log for skipped migrations or missing profiles.
Use shared/tests/ssh_rrd_history_test.php to exercise disposable RRD files.

### Add commands using a device template hash

1. Choose the Cacti device template and find its stable hash with
   `SELECT name, hash FROM host_template ORDER BY name`. Check all devices using it.
   Each monitored SSH device on that template will run the same commands.
2. On the Linux collector install a reviewed JSON file at
   `/etc/icct-nms-ssh-templates/<hash>.json`. Use root ownership, directory mode 0755
   and file mode 0644. These files contain executable instructions. Keep secrets out
   of them and use a read-only device account. Never accept commands from form fields.
3. In Cacti create a data template using **SSH - NMS Health Reading**. Keep the Cacti
   device ID binding, set the metric field to the JSON key, and use the output
   `reading`. Select a matching poller profile and suitable RRD type and limits.
   For load averages use GAUGE, minimum 0 and no fixed maximum. Link the data template
   to a graph template and assign it through your device template or graph rules.
   The existing indexed health query still lists only its three standard fields.
4. After the next successful SSH collection check
   `php protocols/ssh/metrics.php <host_id> load_1m` from the plugin directory.
   The first native call in a new slot refreshes the sample.
   The input returns U for missing or expired values. It never starts a new session.

The [Linux example](cacti/linux-load.example.json) adds two readings from one command.
Without a file the existing Linux collector runs unchanged. Use `extend-linux` to keep
Linux CPU, memory, uptime and optional interface and hardware discovery. Use `replace`
to skip all Linux probes on other systems. For example, given a device that supports
SSH exec and prints "Temperature 32.5 C" for the command below, use this mapping.

```json
{
  "mode": "replace",
  "commands": [{
    "command": "show temperature",
    "metrics": {
      "temp_c": {"pattern": "~Temperature +(-?[0-9.]+) +C~", "min": -60, "max": 150}
    }
  }]
}
```

The collector runs up to eight commands sequentially within a shared command timeout.
Each response is limited to 64 KiB. Use unique lowercase metric names beginning with
a letter, followed by letters, digits or underscores (64 characters total). The first
PCRE capture must be numeric. Optional scale multiplies it before min and max checks.
Use cpu_percent, memory_percent and uptime_seconds in replacement profiles to feed
the original graphs in percent and seconds. Interactive prompts require a different
collector. Removing a file restores Linux defaults, so disable monitoring first on
non-Linux devices.

### Trace a reading

In native mode metrics.php groups reads by the configured poller interval.
The first call starts native_poll.php, which checks the collector assignment. In runtime.php the collection lock prevents two
requests polling a device concurrently. metric_profile.php validates the template
and extracts numeric fields. The collector stores them under _metrics in sample_json
with a revision derived from the selected profile and file contents. The broker
validates freshness and revisions before merging fields for metrics.php.
An edited extension cannot publish an old custom reading under a new definition.
The browser terminal uses a separate ticket and Guacamole session.
