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

Open **Open SSH Terminal (HTTPS)** from the existing device view or its SSH settings. **Test saved credential** performs actual host-key verification and authentication through the broker. **Connect** starts the bundled Guacamole display; **Disconnect** revokes its browser-bound authorization. No password or private key is returned to the browser. Terminal operations retain the device's monitoring switch and never create devices or replace host-key approvals.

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
The broker uses the assigned Cacti poller and interval. During refresh, only a matching successful
sample within two intervals is eligible. A failed refresh invalidates it.
To reproduce a graph read, run `php -q protocols/ssh/metrics.php HOST_ID cpu_percent`
with the numeric Cacti host ID. The other fields are memory_percent and uptime_seconds.
The Script/Command input is SSH - NMS Health Reading. Unknown values return U.

## Cacti monitoring cycles (1.4.111)

The existing Cacti poller_bottom hook publishes one request for the local poller.
The diagnostics listener consumes that request, forwards its nonce to the SSH broker and
processes configuration fields once per cycle. Both services must be running on the collector.
The broker checks the request against Cacti, selects enabled, verified assignments and
starts at most four concurrent health workers. Worker completion drains the remaining queue.
Unstarted work expires after one polling interval. Console lease checks and session cleanup
continue without triggering device reads. No additional cron entry is needed.

The graph inputs read the last validated sample. Collection is asynchronous after polling,
so a new installation may need the next graph cycle to display its first sample.
The status command reports the last cycle on stderr. Claimed means the listener took
the request. Check each host's last_success to verify successful SSH collection.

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
keeps the HTTP option until disabled. The browser connection radios on the SSH form and
terminal navigate between administrator-approved origins. Switch before editing.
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
