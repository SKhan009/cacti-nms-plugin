## Enable from Cacti on a managed RHEL collector

Copy the complete icct_nms folder into /usr/share/cacti/plugins with protected
ownership and permissions preserved. Select Install and Enable. A healthy full
runner accepts the request immediately. No separate desktop launch is needed.
When blocked, Enable records a request for 24 hours on this host and release.
A poller with queue access or an installation administrator opening the Cacti
console can submit it automatically once the runner and files are ready.
A blocked Enable opens Installation Checks with the pending reason. Disable
cancels a waiting retry and turns off Cacti hooks. It leaves installed packages,
system services and network settings in place. A package transaction already
in progress can finish. The runner checks enablement again before configuring
services and before reporting completion. The last verified Enable result
applies to this release and job only. Failed runner jobs
are never automatically replayed. After expiry, disable and enable again.

The host administrator must supply the full runner and protected files as
part of machine deployment. A PHP request cannot bootstrap that authority.

## Runner updates on Enable

The full system runner provisioned from 1.4.134 or later checks the protected
installation/runner-release.json catalog before processing Enable. The dispatcher
uses a fixed file list and validates ownership, permissions and hashes. It tests
the candidate in isolation before switching the active worker under the runner
lock. The catalog must be supplied by the trusted host deployment. A checksum
alone cannot authorize a developer-owned release. Keep the system dispatcher,
systemd units, SSH settings and media under administrator control.

On Enable, a 1.4.136 full dispatcher checks the fixed REPAIR_FILES list
against the protected permission catalog before it upgrades the worker.
It replaces files with incorrect owner or mode using fresh verified copies,
then restores SELinux labels. It rejects changed bytes, unprotected parent
directories, symlinks and hard links. The catalog must remain root-owned
and protected. A 1.4.134 or 1.4.135 full dispatcher can load the new worker
to repair setup.php if its own service and worker inputs are already protected.
A package-only runner cannot perform this migration.

For worker releases, bump RUNNER_VERSION in installation/cli/package_runner.py
and regenerate both SHA-256 maps for WORKER_FILES and REPAIR_FILES. Changes to the dispatcher,
file list, system units or trust policy require host provisioning. Existing
legacy services cannot learn this update mechanism from a PHP request.

## Desktop installation for RHEL 9.4 x86_64

When the runner is absent, outdated or the installed source is writable, use
Files to extract the trusted release ZIP into a new folder outside Cacti.
Right-click Install-ICCT-NMS.py and choose Run as a Program. Linux desktop
authorization is required once per collector. Never launch it from a live
plugin directory. The release ZIP includes a checksum for its other files.
The installer backs up the existing plugin, stages protected code and media
and updates the runner. It installs and enables the application, submits one
activation, waits for its result and verifies SSH as the Cacti web account.
Do not copy the download over the installed directory afterward. The runner uses
the local HTTPS origin, configures SSH and validates HTTPS before firewall
changes. Application activation alone does not prove OS setup succeeded.
For development builds regenerate the desktop payload checksum after changes.

# Installation and dependency setup

[RHEL administrator commands for installation, protocols and diagnostics](../READ.md).

The main ZIP includes the RHEL 9.4 x86_64 compatibility bundle. Each component manifest lists every required RPM. If the component copy is absent, the installer checks the same target’s base catalog for an identical filename and SHA-256, then verifies the file. Distribute each target’s base and component directories together.

Cacti Enable submits the complete offline installation only when a restricted,
fully provisioned local system runner is healthy and the plugin code is root-owned
and protected from web-account writes. It displays the verified result of a submitted job. When a developer-owned
checkout or legacy runner blocks privileged setup, Cacti can still enable the
working PHP/database application, with an explicit warning and separate
Installation Checks status. No root operation is attempted on untrusted code or
media; blocked dependencies are never reported as installed. The Enable hook
creates the two fixed upload directories if PHP can create them and restores
owner access only when PHP already owns them. No blanket permission changes. It does not prompt
for Linux credentials. On a collector with no such runner, the administrator must
perform the initial system setup. For a RHEL 9.4 x86_64 collector with one eligible
IPv4 address, full offline setup detects the HTTPS origin when it is omitted.
With no usable LAN IPv4, it selects `https://localhost` on IPv4 loopback and
does not open the network firewall. Local-only collectors can also use the
administrator-approved `https://127.0.0.1` origin. Use the configured HTTPS
address for SSH passwords, even when Cacti itself was opened over HTTP.

Enable automatically reselects an exact RHEL version and CPU media directory
when a legacy runner points at a multi-target catalog. It verifies root-controlled
media before making a read-only catalog private, and replaces the generated SSH
configuration with a new protected inode, including when the copied configuration
was owned by a desktop user. Existing live credential stores remain protected.
A desktop-user-owned or web-writable executable/RPM tree is not trusted by root;
changing ownership alone cannot establish its integrity. A fresh system or an
old privileged runner must be provisioned from a trusted release by the OS administrator.

For a complete target-specific release, extract outside the web root and run
`sudo /usr/bin/python3 install.py --offline` once. Standard Cacti paths are detected;
custom installations add `--cacti-root`. Version 1.4.29 installs only missing RHEL
requirements from local media and refuses to replace installed packages. It provisions
the package runner through the full installer and reuses Cacti's existing APIs and database.
Missing or mismatched media never causes an implicit online installation.

The one-time `cli/build_release.py --target auto --media-root BUILD_CATALOG --output RELEASE.zip`
command builds and audits all profiles on the detected RHEL-family 9 x86_64 or ARM64
host. Use an explicit `--target rhel-9.4-x86_64` to guard a specific build.
The launcher discovers matching manifests in platform-specific catalog directories.
`python3 install.py --platform-info` reports the observed host and available media;
on native Windows use `py -3 install.py --platform-info` (inventory only, not a
native Windows installation). See the repository `INSTALL.md` for
build prerequisites and release acceptance. For the included EL 9.4 x86_64 bundle, use the exact configured Cacti HTTPS origin in place of the example.

```sh
sudo /usr/bin/python3 install.py --cacti-root /usr/share/cacti --offline --ssh-origin https://nms.example.org
```

Install Cacti itself first, then copy the complete `icct_nms` directory into its `plugins` directory. All application pages, PHP vendor libraries, browser scripts, fonts and standard MIB files are shipped locally. No npm/composer/CDN download runs during page use.

Cacti 1.2.31 is the tested release. Other Cacti 1.2 releases can install when their native database and plugin APIs are available. PHP 8.0 or newer and the required PHP extensions are needed by the application. Installation errors identify the detected PHP runtime and missing extensions or Cacti APIs.

## Provisioned Linux setup

Run inside the **target** Cacti installation:

```sh
python3 plugins/icct_nms/installation/cli/setup.py plan --cacti-root /path/to/cacti
sudo python3 plugins/icct_nms/installation/cli/setup.py install --no-packages --cacti-root /path/to/cacti
```

Provision dependencies from approved offline media first, or supply a verified bundle as shown below. An install without `--bundle`, `--no-packages` or explicit `--online` is rejected and never contacts a repository. For an online target, use `sudo python3 plugins/icct_nms/installation/cli/setup.py install --online --cacti-root /path/to/cacti`; this installs from the configured trusted repositories. The explicit install command installs/enables the plugin through Cacti's native lifecycle, makes the two upload/work directories writable, installs worker units with this installation's paths and account, and configures and validates the Syslog receiver without injecting test messages into production history. Source code, database credentials and device credentials are not copied into a second configuration. Existing service units are backed up before replacement. Existing devices, presets, timezone, NTP peers, SSH keys and host firewall policy are preserved. NTP monitoring grants the collector account only the fixed chrony tracking, source-statistics and peer-data reads through `/run/chrony/chronyd.sock` as the chrony user; no wildcard sudo commands or privileged web agent are added.

Supported package-manager adapters: RHEL/Rocky/AlmaLinux with DNF; Debian/Ubuntu with APT; both require systemd for automatic worker setup. Extra repositories may be needed for nfdump or netperf. The installer does not silently enable third-party repositories, skip unavailable packages or claim success when a service fails. Provision approved repositories first. Use `--web-user` and `--web-group` for a custom PHP service account. Use `--no-packages` when packages are already supplied by the administrator.

Open **Settings → Installation Checks → Checks** with native Installation/Upgrades permission. It shows real binaries, bundled assets, current web PHP extensions and worker state. Run `php plugins/icct_nms/installation/cli/check.php` for the CLI PHP environment; web and CLI can have different extensions. Repeat setup on every remote collector using that collector's own Cacti configuration/poller ID.

## RHEL packaged Cacti recovery

RHEL RPM installations can use `/usr/share/cacti/resource` as a symlink to
`/var/lib/cacti/resource`. Setup resolves that existing resource directory and
creates only its `snmp_queries/icct_nms` child. Symlinks within that child path
or within the plugin upload paths are rejected with the exact offending path.

For a source checkout already under `/usr/share/cacti/plugins/icct_nms`, run:

```sh
cd /usr/share/cacti
sudo python3 plugins/icct_nms/installation/cli/setup.py install --no-packages --cacti-root /usr/share/cacti
sudo php plugins/icct_nms/installation/cli/check.php --save
```

The check command is PHP. The root `install.py` bootstrap is supplied by a
complete release archive. A source checkout uses `installation/cli/setup.py`.
The `--no-packages` option uses installed dependencies. Missing `nfdump`,
`nfcapd`, optional tools, or a strict-auth Guacamole build still require the
corresponding verified offline media.

Offline Packages also requires its runner and complete media with
`packages/bundle.json` and the required component bundles. A folder containing
assorted tools without bundle manifests cannot provision the runner. See
**Offline Packages in the browser** below for provisioning and runner
recovery.

If Installation Checks reports writable source files, inspect their ownership,
ACLs and parent directories with `namei -l` and `getfacl`. Administrator-owned
source directories must prevent the PHP account from replacing scripts. Grant
write access only to the runtime paths described under permissions below.
An active worker service reports process health. Missing executables or
feature configuration shown in other checklist rows require their own setup.

## Verify Syslog delivery on RHEL

Configure **Device Mgmt → Protocol Config → Syslog** with the actual sender IP,
enable Syslog, and select the required severity, facility and transport.
Messages map to the packet sender IP. The sender-provided hostname is displayed
as message data. For a loopback test, the enabled binding must use
`127.0.0.1`.

Use the saved receiver port from **Presets → Protocols → Syslog**. For the default
UDP port, this explicit test sends to the receiver:

```sh
logger --server 127.0.0.1 --port 514 --udp --priority local0.notice --tag icct-check "ICCT_SYSLOG_DELIVERY_TEST"
sudo tail -n 5 /var/log/icct-nms/remote.ndjson
```

A plain `logger -p local0.notice ...` writes to local logging. Local journal
forwarding requires the companion
`protocols/syslog/rhel/enable_local_syslog_rhel.sh` configuration.
In **Alarms → Syslog**, select the bound device and search for the marker.
Repeated messages may update an existing row and its count.

For ingestion diagnostics, run the following inside the Cacti MariaDB console:

```sql
SELECT meta_value, updated_at
FROM plugin_icct_nms_meta
WHERE meta_key = 'syslog_worker_status';
```

The heartbeat reports current batch drops and retains `last_drop_reasons`,
`last_drop_at`, `last_error` and `last_error_at` across idle batches and worker
restarts. Use their timestamps to distinguish a past rejection from the current
service state. `unmapped-source` means the sender has no eligible binding on
this collector. Check the numeric sender IP, device and protocol enablement,
and the device's native Cacti poller assignment. Transport, severity, facility
and keyword filtering have separate rejection reasons. Existing internal
availability events alone do not verify network Syslog delivery.

## Offline bundle

Build on an online machine with the **same OS ID, release and CPU architecture** as the offline target. Copy the plugin there before building. On DNF systems install `dnf-plugins-core` first; on APT systems the build requires root to resolve packages.

```sh
sudo python3 plugins/icct_nms/installation/cli/setup.py bundle --bundle /tmp/icct-packages
```

The bundle includes dependencies even when they are already installed on the build server. It contains `bundle.json` with OS/release/architecture, requested packages and SHA-256 hashes. Transport the entire directory through your approved media together with this plugin release. Store packages outside the web root; `installation/bundles` is denied by Apache but is not a public download location.

On the offline server:

```sh
python3 plugins/icct_nms/installation/cli/setup.py plan --bundle /media/icct-packages
sudo python3 plugins/icct_nms/installation/cli/setup.py install --bundle /media/icct-packages
```

Installation refuses a mismatched target, missing/changed packages or an empty bundle. Offline DNF disables repositories. Offline APT uses empty repository sources/lists and only the verified local DEBs; no remote package repository can be used. Hashes detect transport changes; they are not a substitute for obtaining the bundle from your trusted build system. Never reuse an ARM VM package bundle on an x86 physical RHEL server.

The installer provisions the verified packages before checking PHP CLI. On RHEL, `php-mbstring`, `php-mysqlnd` and `php-xml` supply the corresponding PHP extensions. If Plugin Management reports an extension missing after provisioning, check the web PHP service separately from CLI and reload the web PHP runtime that serves Cacti so it loads the installed modules.

## Requirements which packages cannot finish

- SSH uses the existing strict-auth Guacamole adapter, HTTPS origin and dedicated account. A stock guacd package is insufficient. Follow `protocols/ssh/README.md`; checks do not mark this ready just because a binary exists.
- Pathchar needs a compatible `pchar` binary from an approved source; it is not available in every base repository. No arbitrary binary download is performed.
- RHEL NTP monitoring needs read access to the existing chrony socket. TACACS+ tools are available as packages, while plugin authentication integration is pending.
- Devices still need valid credentials and protocol assignments; exporters must point to the reachable collector IP/port. Listening sockets or installed packages alone do not prove actual device data collection.
- Serial/USB access, raw-socket diagnostic permissions and externally managed firewall rules depend on local policy; verify them on the target. Runtime checks report missing components instead of simulating success.


## One archive with plugin and dependencies

Build a release outside the plugin directory:

```sh
python3 installation/cli/package.py --bundle /path/to/verified-packages --output /tmp/icct-nms-offline.zip
```

Extract the archive outside the web root, then run its single bootstrap:

```sh
python3 install.py --cacti-root /path/to/cacti --plan
sudo python3 install.py --cacti-root /path/to/cacti
```

The bootstrap verifies the plugin files and every bundled package, rejects mismatched OS/release/CPU bundles, backs up an existing plugin to a private archive, copies application code atomically and runs the native plugin/package/service installer. The installer carries the package media inside `icct_nms/installation/bundles/media` and deploys it with the plugin. The installed media directory is private to root and blocked by Apache. Existing local configuration, MIB sessions and uploaded device images are excluded from release builds and retained during deployment. Developer tests and caches are not shipped. Source-only archives require explicit `--online` or `--no-packages`.

Debian 12's Netperf package requires the official `non-free` repository component. Have the administrator configure approved repositories before building/installing. The installer does not silently enable components or omit requested tools. Debian package-adapter tests are distinct from systemd service validation on a full Debian host.

For application-only deployment into an existing externally managed Cacti installation, use `python3 install.py --cacti-root /path/to/cacti --application-only`. This installs pages/schema through native Cacti APIs without touching OS packages or worker services. The full installer archive is verified first.

### Optional protocol dependencies

Installation Checks now inventories Python WebSocket support, NTP client tools, TACACS+ tools, Apache Guacamole and FTP/TFTP/SFTP clients separately from application integration. Installed dependencies have no Install button. Package-only setup does not configure plugin features, PAM, time sources or firewall rules. Repository package scripts may apply their distribution defaults.

Use `setup.py install --component websocket --online` (also `ntp`, `tacacs`, `guacamole`, `transfer`). Build an offline dependency bundle with `setup.py bundle --component websocket --bundle /outside/webroot/websocket-bundle`; install with `setup.py install --component websocket --bundle /outside/webroot/websocket-bundle`. Each bundle is pinned to its component, OS release and architecture; existing base bundles remain compatible.

Guacamole custom builds under `/opt/nms-guacamole/1.6.0` are recognized without replacing the running daemon. A stock guacd package does not satisfy the SSH strict-auth policy. Debian has no automatic Guacamole repository profile; use the approved native build guide. Debian TACACS+ profile installs a client library, while RHEL installs server tools; neither changes login authentication.

Project scope under BLR §5.2.2.3 includes SSH, FTP, TFTP, NTP, TACACS+, NetFlow/IPFIX and SNMP/discovery protocols. §5.3.3.3 requires NTP node statistics (sync, source, offset, jitter, delay), which remain distinct from chrony being installed. BLR §5.2.2.2 specifies Cacti on LAMP, §5.5.1.1.5 names MySQL/MariaDB, and §5.3.1.8 lists the diagnostic tools. Redis is not a named BLR requirement and the plugin has no Redis client integration. Diagnostics persist queued jobs/results in Cacti’s database and retain their authenticated loopback channel for immediate requests. WebSocket support is a separate implementation dependency.

Permission checks cover required writable upload directories and critical source files. Keep application source owned by an administrator and not writable by the HTTP/collector account; keep only the documented storage directories writable. Existing service accounts, SELinux enforcement and pchar raw-socket capability are preserved.

### Native dependencies in complete offline releases

Pinned Guacamole Server 1.6.0 and pchar 1.5 source archives are shipped under `installation/native-source`. Guacamole's Apache signature was verified using signing-key fingerprint `F467E54ACC52F1D2778826865B2977AEE5E4518F`; source and patch SHA-256 pins are enforced by `cli/native.py`. pchar includes a two-line modern C++ correction for ambiguous unsigned `abs()` calls. Upstream license/NOTICE/README files are retained in native bundles.

Build without root on a matching OS release/CPU:

```sh
python3 installation/cli/native.py build --component guacamole-strict --bundle /tmp/guacamole-native
python3 installation/cli/native.py build --component pathchar --bundle /tmp/pathchar-native
```

Guacamole build dependencies: C/C++ compiler, make, patch, pkg-config, cairo/png/jpeg/pango/OpenSSL/libssh2/libuuid development headers. Pathchar needs a C++ compiler and make. No build downloads are performed; missing build tools stop the build. Sources are extracted with traversal/link checks. Bundles contain regular files only and are pinned to OS release and architecture.

Install finished bundles with `sudo python3 installation/cli/native.py install --bundle /tmp/guacamole-native --web-group apache`. Substitute the real collector group. Native files go under `/opt/icct-nms/native`; conflicting existing builds are rejected. Pathchar receives only `cap_net_raw` and group execution access, never setuid-root. Existing `/usr/local/sbin/pchar` and running Guacamole services are retained.

Add either/both `--native-bundle` options when building a complete release with `package.py --bundle /path/to/os-packages`. The release bootstrap verifies native artifacts before mutation and forwards them to setup automatically. Runtime libraries must be present in the matching OS package bundle. Direct setup also accepts repeated `--native-bundle` arguments. Build/install operations preserve application credentials and HTTPS configuration; SSH broker activation still requires a real HTTPS origin.

### One installer with all protocol package profiles

Build a fresh system installer from a matching media directory with `packages/`, every available `components/<profile>/` bundle and both `native/` bundles:

```sh
python3 installation/cli/package.py --media /path/to/extracted-media --output /tmp/icct-nms-complete-offline.zip
```

Extract the ZIP outside the web root. Run `python3 install.py --cacti-root /path/to/cacti --plan` to check the target and list the package and native profiles, then run the same command as root without `--plan`. On RHEL this also provisions the **Offline Packages** runner using the verified media. On a fresh RHEL collector, add `--trap-auth-file /path/to/private-authorization-file --trap-listener udp:COLLECTOR_IP:162` with the actual collector IP to enable the authenticated SNMP trap receiver and worker. Add `--ssh-origin https://nms.example.org` when the SSH broker has a real HTTPS origin. Site authorization files stay separate from the release.

BLR §5.3.2.5.1 includes SFTP. The transfer profile includes the OpenSSH client alongside FTP and TFTP tools. Device file transfer workflows, TACACS+ authentication and vendor-specific adapters require application integration and device acceptance tests.

For online setup, `setup.py install --online --all-components` installs the core dependencies plus all available protocol package profiles. This includes Python WebSocket support, NTP tools, TACACS+ tools and FTP/TFTP/SFTP clients. RHEL also offers the distribution Guacamole package; Debian uses the verified native build instead. A package being installed does not imply its application backend is implemented.

For a complete offline release, add repeated `--component-bundle /path/to/profile-bundle` arguments to `package.py` together with the core `--bundle` and native bundles. The resulting archive carries the profile manifests and packages inside the plugin’s private media folder. Its bootstrap validates every selected profile's OS/CPU, component ID and SHA-256 hashes before updating source or invoking a package manager, then automatically forwards them to setup. The read-only `install.py --plan` lists the selected components.

Direct offline setup accepts the same repeated `--component-bundle` arguments. Adding `--all-components` requires every available profile bundle and rejects incomplete sets before making changes. Existing Cacti pages, credentials and records are preserved. Debian's package manager is instructed not to remove existing packages; a conflicting installed time daemon must be resolved by the administrator rather than silently replaced.

### Runtime and distribution compatibility

Python 3.9+ is required by setup and the collectors. Installation Checks obtains the measured Python version from the local collector snapshot; missing, old, unmeasured or non-executable runtimes are not reported ready. The web page does not execute Python to probe it. Setup, native build/install, archive packaging and release deployment reject an old Python runtime before mutations.

Package profiles resolve distribution-specific names rather than applying Debian 12 names to every APT system. Ubuntu uses `libjpeg-turbo8`; Ubuntu 24.04+ and Debian 13+ use `libssh2-1t64`. The resolved package list is included in and checked against the offline bundle manifest. Debian 12 and RHEL package lists remain unchanged. Ubuntu source builds and bundles must be produced on Ubuntu with the matching release and CPU, not reused from Debian.

APT NTP profiles use `ntpsec-ntpdig`, a client-only query tool, so installing protocol dependencies does not replace an existing systemd-timesyncd, chrony or ntpd service. Checks also recognize existing chronyc/ntpdig/ntpq tools. RHEL retains its chrony package profile. Setup never invokes a command to set the system clock or rewrite time peers.

### Preserve the working plugin during setup

The release source is aligned with the running VM's public application source, including its database-backed diagnostics queue and shared UI helpers. Redis is absent from the installer profiles, Installation Checks, offline media and diagnostics service dependencies. Upgrading replaces the plugin service definition; it does not stop, disable or uninstall an existing Redis installation that another application might use. Older Redis component bundles are no longer accepted. Local credentials, MIB sessions, generated plugin query XML and uploaded device images are excluded from release archives and rejected as deployment targets. Existing source is backed up before replacement, and the bootstrap refuses a plugin version downgrade.

Setup provisions only the required writable application paths: MIB storage, uploaded device images and Cacti's `resource/snmp_queries/icct_nms` directory. On SELinux systems it preserves enforcement and applies persistent writable labels only to those paths. Other application source stays administrator-owned and read-only to the web account.

## Offline SSH service setup

Include a verified `guacamole-strict` native bundle and matching OS package bundle in the release, then add `--ssh-origin https://nms.example.org` to `install.py`. The installer forwards the exact origin, verifies the strict build and starts the dedicated broker and loopback Guacamole services. RHEL bundles include SELinux policy build tools; enforcement stays enabled. See `protocols/ssh/README.md` for explicit existing-store and account options. Without an explicit origin, setup leaves SSH configuration unchanged and Installation Checks reports its measured state.

## Read-only NTP statistics on offline RHEL

The standard installer provisions chrony, sudo and an exact read-only permission for the collector account. It never edits chrony sources, enables/restarts chronyd or adjusts a clock. Existing offline bundles must be rebuilt for this release's dependency manifest.

For a remote RHEL device, copy the bundled `installation/cli/ntp_access.py` to that device and run it for the **saved SSH monitoring account**, after provisioning chrony and sudo from approved offline media:

```sh
python3 ntp_access.py plan --user monitoring_account
sudo python3 ntp_access.py install --user monitoring_account
```

The fixed policy permits only tracking, source-statistics and peer-data reads as `chrony`, through the explicit `/run/chrony/chronyd.sock` Unix socket. There are no wildcard arguments or UDP/transport fallbacks. Existing SSH host-key approval remains required. NTP collection does not enable SSH health monitoring. Missing permission, insufficient samples or a source change produces an explicit collection error without substitute measurements.

Jitter is chrony's selected-source residual offset standard deviation (`sourcestats`, in milliseconds), with its sample count and span stored alongside it. Peer delay is the measured round-trip delay to that same selected NTP peer (`ntpdata`), distinct from root delay to the ultimate reference. Tracking brackets both reads; a source/reference update invalidates the collection. All measurements and errors are stored per inventory device. Older history retains missing jitter/delay as unknown and is never backfilled with zero or RMS offset.

## Feature installation through Cacti

The Offline Packages catalog groups dependencies into Cacti framework requirements,
plugin protocols and diagnostics, and optional services. The native Cacti account,
device inventory and Installation/Upgrades permission control access.

Each Install button submits a fixed feature or RPM selection to the local
privileged runner. The runner reads the RPM database, selects missing packages,
verifies the bundle for the collector's RHEL release and CPU architecture, resolves
dependencies from local media, and reports the transaction result. Existing
packages are included in the readiness count. A feature's protocol configuration
and credentials are completed in Device Mgmt after its dependencies are ready.

LLDP/CDP discovery reads SNMP neighbor tables from managed devices and uses the
plugin's collectors with PHP SNMP and Net-SNMP tools. Its catalog entry checks
those dependencies. Pathchar uses the ICCT Pathchar RPM. Syslog uses rsyslog and
logrotate. NetFlow/IPFIX uses nfdump and nfcapd. Serial/GNSS collection uses Python
and the bundled collectors.

Check available targets with `python3 install.py --platform-info`. Build matching media for any additional targets.
Transfer complete bundles including their manifests and dependencies. The
installer displays the measured collector platform and rejects incompatible
media. Build complete distributable archives with:

```sh
python3 installation/cli/package.py --help
```

When building a complete release, supply the verified media directory with the
packager's `--media` option so the RPMs are carried inside
`icct_nms/installation/bundles/media`.

## Offline Packages in the browser

**Checks** reports application and collector readiness. **Offline Packages** is the RHEL package manager. The page stays read-only on Windows WAMP and other hosts without the RHEL runner.

The complete installer keeps its media in `icct_nms/installation/bundles/media`. It has `packages/` for core dependencies and `components/<profile>/` for the individual verified bundles. See the bundle commands above to build media for a different OS release or CPU. Native Guacamole and Pathchar bundles, when supplied in `native/`, use the native installer described above.

The RHEL Syslog receiver installer provisions port management offline using the installed system Python, ACL and SELinux tools. On an existing RHEL collector with rsyslog, run `sudo bash /usr/share/cacti/plugins/icct_nms/protocols/syslog/rhel/install_syslog_rhel.sh /usr/share/cacti` (adjust both paths for your Cacti installation). Syslog port changes work without RPM bundles. An existing package runner retains its verified media. The application-only installation continues to skip OS services.

The complete installer provisions the runner automatically. To reprovision it, run the command below as a system administrator. The media directory must be root-owned with mode `0700`. Its files and all parent directories must be root-owned and writable only by root.

```sh
sudo /usr/bin/python3 /var/www/html/cacti/plugins/icct_nms/installation/cli/package_runner.py provision \
  --cacti-root /var/www/html/cacti --web-user apache
```

Copying the plugin folder or using `--application-only` does not start the
runner. On a server where dependencies are already installed, run the command
above with `--no-packages` to enable the runner without changing installed RPMs.
Alternatively, run the complete installer's `install.py --no-packages` to
deploy and configure the plugin and runner together. Use the account actually
running Cacti's PHP requests if it differs from `apache`.

Without bundled media, provisioning with `--no-packages` enables installed RPM inventory and Syslog port management using existing prerequisites. For an existing configured trap receiver and worker, setup enables both units at boot. First-time trap setup requires the site authorization file and listener. Device polling uses the SNMP settings saved in Cacti.

With complete media the runner verifies all bundles, installs missing runner prerequisites from the local media, uses the bundled media directly and starts a systemd timer. The target needs Cacti, PHP and the RHEL system Python/DNF runtime for this initial provisioning. The browser submits only an allowlisted operation through Cacti's authenticated Installation/Upgrades page. It shows the runner's actual RPM checks, transaction selection and verification. RPM operations use local media only and stop if installation would replace an installed package. Service configuration and plugin activation are separate.

**Uninstall** applies to eligible tools installed by this runner. It protects pre-existing packages and core dependencies and rejects transactions that would remove additional packages. Runner failures appear in the progress dialog and in `journalctl -u icct-nms-package-runner.service`.

### If package actions report an unavailable runner on RHEL

**Not checked** means the page has no usable runner status. The message above the package list identifies the condition and shows the appropriate command.

1. If the runner has not been set up, transfer the **complete offline release** for the server's RHEL release and CPU architecture and extract it outside the web root. If the required RPMs and runner prerequisites are already installed, run this from the extracted directory:

   ```sh
   sudo /usr/bin/python3 install.py --cacti-root /usr/share/cacti --web-user apache --no-packages
   ```

   Replace `/usr/share/cacti` with the actual Cacti root and `apache` with the account serving Cacti's PHP requests. Omit `--no-packages` if the complete installer should install the missing dependencies from its local media.
2. If the runner is configured for a different Cacti installation or PHP cannot submit requests, reprovision it with the correct Cacti root and PHP account using the `package_runner.py provision` command above.
3. If the status is unreadable or stale, check the systemd timer and runner log on that collector:

   ```sh
   systemctl status icct-nms-package-runner.timer
   sudo journalctl -u icct-nms-package-runner.service -n 30 --no-pager
   ```

Reopen **Installation → Offline Packages** after the runner is ready and select **Verify media**. All package action buttons remain clickable. If required RPMs are absent, the operation reports the missing media rather than disabling the button.

In **Presets → Protocols → Syslog**, enter the receiver port and select **Save**. This control requires the updated RHEL offline
runner, provisioned by the complete offline installer. The default is 514.
The runner updates TCP, UDP, and any enabled local journal forwarding together.
Use the same port on sending devices and in the site firewall. On SELinux
Enforcing hosts, the selected port must be permitted for rsyslog before applying
it. The change requires no repository or internet access.

## Isolated regression tests

Run standalone unit tests without connecting to the live Cacti database. Database integration entry points require explicit `--cacti-root` and `--database` arguments. The root must be an isolated Cacti copy with a `.icct-disposable-qa.json` marker identifying its disposable database, and its configuration must connect to that exact database. The guard exits before Cacti startup when the marker is absent. Do not run integration tests against the live installation or alter live database credentials for testing.

Source permission checks inspect the source file and every parent directory within the detected Cacti root. Read-only files in a writable source directory still require correction because the web account could replace them.


### November 24 runner follow-up

Inventory mode reports installed RPM versions without offline media or Python RPM bindings.
Bundle downloads use temporary staging; a failed download leaves the requested output empty for retry.
An explicit `package_runner.py provision --media /path/to/media` verifies and snapshots the
media into private runner storage, including when the source is the plugin's bundled media.

Directory mode `0777` allows any local user to replace source files and intentionally remains
`Needs setup` in permission checks. It cannot be used for privileged runner state, active
package media, credentials or verified native runtimes. Before changing plugin directories,
provision an explicit media snapshot outside the plugin. Folder modes are filesystem settings;
Git does not retain them. Restore protected plugin source directories to `0755` for deployment.

The RHEL 9.4 x86_64 collector requires packages built for that exact target. RHEL 9.8 aarch64
media from the development VM cannot supply its missing nfdump/NetFlow, SSH or other RPMs.
A successful repository metadata refresh does not establish package availability. No empty
manifest or architecture substitution can complete that installation.


### Topology interface measurements

Device Connections uses discovered-interface selectors. Each mapped endpoint retains the Cacti
host ID, ifIndex, displayed name and a fingerprint of the collected index/name/MAC/description.
Both save and read paths require fresh snapshots with matching device settings. Changed or
reused interfaces must be selected again. A legacy label is resolved only by one exact match.
An unmapped endpoint is allowed and is displayed explicitly; no interface is guessed.

Collection reuses the existing assigned Cacti poller and `cacti_snmp_session` settings. The
existing Counter64 rate calculator rejects restarts, discontinuities, changed identities,
counter decreases and excessive sample gaps. It reports both sample timestamps, elapsed
seconds and valid zero traffic. Link popups distinguish unmapped interfaces, inaccessible
counters, waiting for another sample and stale collection from valid measurements.
Interface capacity comes from collected IF-MIB values; connection presets do not supply rates.

For the local SNMP agent, its administrator can include `.1.3.6.1.2.1.31` in the existing
permitted SNMP view. Enabling collection does not create a physical connection. Choose the
actual device and discovered port at both ends. The current tested agent supplies Counter64;
no 32-bit fallback or separate polling job was introduced.

Regression checks: `php shared/tests/topology_interfaces_test.php` and
`php shared/tests/topology_interface_direction_test.php` from the plugin directory.


### Offline media in the GitHub main ZIP

The `main` branch includes `installation/bundles/media/packages`, `components` and `native`,
with their verified manifests and package payloads. GitHub's Download ZIP includes these files
as ordinary Git content; Git LFS is not required. The separate `rhel-9.4-x86_64` directory contains public AlmaLinux/EPEL compatibility media. Live RHEL validation is pending.

From the extracted repository root, generate the complete offline installer without downloading
packages again:

```sh
python3 icct_nms/installation/cli/package.py --output icct-nms-complete-offline.zip --media icct_nms/installation/bundles/media/rhel-9.4-x86_64
```

Extract the generated ZIP and follow its `INSTALL.txt`. Source-only builds remain available by
selecting `--source-only` explicitly. Keep the Apache access restriction on `installation/bundles`.


### Automatic Syslog receiver-port readiness

The existing RHEL installer provisions the root-owned package runner and enables its systemd
timer at boot, including Syslog-only installations without RPM media. Provisioning now
publishes initial inventory/receiver readiness before returning, without processing a queued
package operation. Presets → Protocols → Syslog monitors that same runner automatically:
authorized fields become editable as soon as its status is fresh, and recover without a page
reload after temporary unavailability. Entered port values are preserved during refreshes.
Cacti management/installation permissions and the allowlisted privileged request path remain
required. Ordinary page requests do not install services or obtain administrator privileges.

### Native NTP and NetFlow template verification

Fresh installs and upgrades install templates through Cacti's plugin lifecycle. Before reporting success, setup verifies the NTP and NetFlow input commands, shared data templates, all 17 NTP and 10 NetFlow graph templates, device-template links, and native poller output mappings. A missing component stops setup with an error. This check also runs with `--application-only`.

Per-device data sources and graphs are created when the protocol is saved or network automation applies a configured device type. NTP creates the graphs supported by its collection method. Alarm rules come from the selected device type; alarm events appear only when measurements meet their thresholds. Template import alone does not create monitored devices or start exporters.

Read-only verification after installation:

```sh
php /path/to/cacti/plugins/icct_nms/installation/cli/check_protocol_templates.php
```

## Package actions without terminal commands

After the complete installer provisions the root-owned package runner, authorized Cacti administrators use **Installation → Offline Packages** to install, review uninstall, and verify media. These actions do not require entering a sudo command in the browser or terminal. The initial system service installation still requires administrator privileges; copying PHP files into a web directory cannot grant those privileges.

Install, Uninstall and Verify media remain clickable even when inventory or media is unavailable. Actions return their actual result or an explanation in the operation dialog. Clicking during an operation shows its progress rather than queuing a duplicate transaction. Uninstall keeps its affected-package review and confirmation, and a completion or failure notification remains on the page even if the progress dialog was closed.

The runner restores ownership, the PHP account ACL and the existing SELinux label on its fixed request directory each cycle. Source code, runner configuration, receipts and package media remain administrator-owned. Do not grant recursive world-write permissions to Cacti or its plugin directory.

An Install request for packages already present succeeds without requiring offline media. Missing packages still require a verified bundle for the actual RHEL release and architecture; file permissions cannot supply absent RPMs or convert ARM64 packages to x86_64. Uninstall reviews remain available without media. Dependency, active-use and installation-receipt checks continue to protect the running Cacti server.

### Offline package removal and recovery

All offline installation assets live under
`<cacti-root>/plugins/icct_nms/installation/bundles/media/`.
Keep `packages/`, `components/`, and `native/` together beneath this folder;
their manifests and hashes are required, including for Guacamole. Do not flatten
these verified bundles or move system-installed binaries into the media folder.

Optional RPMs installed by the main installer or another RPM installer can be
removed through Offline Packages when their exact installed version matches
verified media for this collector. An unchanged package installed by the runner
also remains eligible. Removal previews check active use and RPM dependencies;
Cacti runtime dependencies remain protected. After removal, use Install on the
same selection to restore it from the local media. Completion and failure appear
in the operation dialog and page notification.

## UPS - SNMP Core

The main poller installs this device template during plugin installation and upgrade. The offline installer also runs the same setup on existing installations. Cacti needs its standard SNMP Generic OID graph and data templates, indexed SNMP input, a default data source profile and write access to `resource/snmp_queries/icct_nms` during setup. The installer resolves local IDs on each server and preserves previously edited alarm presets.

Choose **UPS - SNMP Core** and configure SNMP on the device. The template uses [RFC 1628 UPS-MIB](https://www.rfc-editor.org/rfc/rfc1628.html). Thirteen scalar graphs cover battery readings, input faults, output source and frequency, bypass frequency, active alarm count and self-test status. The input, output and bypass queries discover line numbers from voltage OIDs and provide eleven additional graph types. Missing line voltage support prevents discovery of that table. Available readings depend on the agent. An unsupported scalar can produce an empty graph.

In **Alarms**, the collector reads the UPS low-battery runtime from upsConfigLowBattTime. It reads Cisco ENVMON shutdown temperature and voltage limits separately for each sensor index. These limits are read-only and refreshed on collection. Presets start disabled. Other model-specific thresholds remain blank until an operator supplies an approved value. A normal reading alone cannot establish a safe limit. Protocol status codes retain their standard meanings. Graphs and thresholds use native RRD units, including tenths of a volt for battery voltage, tenths of an amp for current and tenths of a hertz for frequency. The input fault counter is a rate. The active alarm count does not identify individual traps.

From the plugin directory run `php installation/cli/ups_core.php` to restore missing defaults and `php installation/cli/check_protocol_templates.php` to check the installation. No UPS device is created by the installer.

## Automatic offline setup when enabling ICCT NMS (1.4.102)

On RHEL-family collectors with systemd, enabling ICCT NMS in **Console → Configuration →
Plugins** queues a fixed automatic setup request after Cacti successfully updates its
plugin state. The local root-managed package runner rechecks the enabled state as the
unprivileged Cacti account, checks all missing RPM profiles against the actual distribution
ID, full release and architecture, validates local manifests, hashes, RPM architectures
and transaction plans, then installs missing RPMs without replacing installed packages.
The runner configures the standard worker units and Syslog, NTP access and peer discovery.
It enables previously configured trap and SSH services; fresh trap authorization/listener
and SSH HTTPS origin/strict-auth configuration remain site-specific and are not guessed.
The result is visible in **Settings → Installation Checks → Offline Packages → Last operation**.
There is no implicit internet fallback or general privileged web shell.

On a fresh system, an administrator must install the runner once. Cacti/PHP, Python 3.9+
with RHEL RPM/DNF bindings (or the RHEL 8 system platform-python bindings), systemd and a matching verified offline media set must
already be available. Deploy the plugin as an administrator with root-owned source and
private media, then run:

```sh
sudo /usr/bin/python3 /usr/share/cacti/plugins/icct_nms/installation/cli/package_runner.py provision \
  --cacti-root /usr/share/cacti --web-user apache
```

Use the correct PHP service account and Python executable. This bootstraps the runner
and its own prerequisites without enabling the plugin or installing all protocol profiles.
Then install and enable the plugin in Cacti. For existing installations, reprovision the
updated runner once, disable the plugin and enable it again. If an enable operation fails,
correct the reported missing/incompatible media or service configuration and re-enable.
A complete release's full command-line installer remains an alternative.

RHEL minor versions (for example 8.1, 9.4, 9.8) are detected from the destination
`/etc/os-release`, not selected by source-code constants. A matching media set and supported
PHP/Python/package runtime are required for **each** exact version and CPU. No claim is
made that RPMs are available for every historical RHEL release or that one RHEL 9.4 RPM
bundle will install on RHEL 8.1 or 9.8. A source ZIP alone does not supply missing RPMs.
