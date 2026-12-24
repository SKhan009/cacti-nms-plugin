"""Fixed, administrator-provisioned offline activation of an enabled ICCT plugin."""
import os
import configparser
from urllib.parse import urlsplit, unquote
from pathlib import Path
import pwd
import grp
import stat
import subprocess
import sys

import setup


# Scripts and unit templates read or executed by root. Never accept a path from a web request.
SERVICE_INPUTS = (
    "protocols/syslog/rhel/install_syslog_rhel.sh",
    "protocols/syslog/rhel/syslog_port.sh",
    "protocols/syslog/rhel/rsyslog-template.conf",
    "protocols/syslog/rhel/icct-nms-syslog-worker.service.in",
    "protocols/syslog/rhel/icct-nms-syslog-retention.service.in",
    "protocols/syslog/rhel/icct-nms-syslog-retention.timer",
    "protocols/syslog/rhel/icct-nms-syslog.logrotate.in",
    "protocols/snmp/traps/rhel/install_traps_rhel.sh",
    "installation/cli/ntp_access.py",
    "installation/cli/check.php",
    "shared/deployment/configure_peer_discovery_rhel.sh",
    "chat/deployment/icct-nms-chat.service",
    "shared/deployment/icct-nms-diagnostics.service",
    "inventory/discovery/deploy/icct-nms-discovery.service",
    "inventory/discovery/deploy/icct-nms-location.service",
    "protocols/netflow/rhel/icct-nms-netflow.service.in",
    "shared/services/bootstrap.php",
    *setup.WORKER_SCRIPTS.values(),
)


def protected_file(path):
    """Root must own executable inputs and their path; reject writable paths and links."""
    for item in (*path.parents, path):
        info = item.lstat()
        if info.st_uid != 0 or info.st_mode & 0o022 or (
            not stat.S_ISDIR(info.st_mode) if item != path else not stat.S_ISREG(info.st_mode)
        ):
            raise ValueError("Unsafe privileged activation input: " + str(item))


def plan_packages(runner, media, target, grouped, installed, external):
    """Validate every required profile before any transaction; never substitute releases."""
    missing = set().union(*map(set, grouped.values())) - set(installed) - set(external)
    # Activation starts configured services; it never builds the strict SSH policy.
    if target.get('family') == 'rhel':
        missing.discard('selinux-policy-devel')
    if not missing:
        return []
    if media is None:
        raise ValueError("Matching offline media is required for: " + ", ".join(sorted(missing)))
    runner.require_private_media(media)
    plan = []
    assigned = set()
    for profile, names in grouped.items():
        selected = sorted((set(names) & missing) - assigned)
        if not selected:
            continue
        files = runner.verified_media(media, target, profile)
        setup.verify_package_headers(files, target, selected)
        plan.append((profile, selected, files))
        assigned.update(selected)
    return plan


def install_profiles(config, media, target, grouped, receipts, receipts_path, installed, save):
    """Use the full installer solver, including dependencies supplied by other profiles."""
    names = set().union(*grouped.values())
    before = installed(names)
    components = {name: media / "components" / name for name in grouped if name != "base"}
    planned = setup.offline_profiles(target, media / "packages", components, ssh_policy=bool(config.get("ssh")))
    after = installed(names)
    for name in set(planned) & set(after) - set(before):
        receipts[name] = after[name]
    save(receipts_path, receipts)


def validate_service_inputs(config):
    root = Path(config["root"])
    plugin = root / "plugins/icct_nms"
    if config.get("ssh"):
        for name in ("protocols/ssh/configure.py", "protocols/ssh/native_poll.php",
                     "protocols/ssh/icct-nms-ssh.service.in", "protocols/ssh/guacamole/icct-nms-guacd.service.in",
                     "installation/cli/native.py", "installation/cli/setup.py", "installation/cli/host_platform.py",
                     "installation/dependencies.json"):
            protected_file(plugin / name)
    for relative in SERVICE_INPUTS:
        protected_file(plugin / relative)
    if Path("/etc/systemd/system/icct-nms-local-exporter.service").exists():
        for relative in ("protocols/netflow/rhel/local_exporter.sh",
                         "protocols/netflow/rhel/icct-nms-local-exporter.service"):
            protected_file(plugin / relative)
    return root, plugin


def enabled(config):
    """Recheck the actual Cacti status as its unprivileged account before mutations."""
    account = pwd.getpwuid(config["uid"])
    if account.pw_uid == 0:
        raise ValueError("The collector service account must not be root.")
    code = """require $argv[1] . '/include/cli_check.php';
    exit((int) db_fetch_cell_prepared('SELECT status FROM plugin_config WHERE directory=?',
         ['icct_nms'], false) === 1 ? 0 : 2);"""
    result = subprocess.run(
        ["/usr/sbin/runuser", "-u", account.pw_name, "--", "/usr/bin/php", "-r",
         code, config["root"]], capture_output=True, text=True, timeout=30)
    if result.returncode == 2:
        return False
    if result.returncode:
        raise ValueError("Could not verify Cacti plugin enablement as the configured user.")
    return True


def local_repositories(directory=Path("/etc/yum.repos.d")):
    """Use only local media roots declared by the administrator. Ignore network mirrors."""
    for path in sorted(directory.glob("*.repo")):
        protected_file(path)
        repo = configparser.ConfigParser(interpolation=None, strict=False)
        repo.read(path)
        for section in repo.sections():
            if not repo.getboolean(section, "enabled", fallback=True):
                continue
            for url in repo.get(section, "baseurl", fallback="").split():
                parsed = urlsplit(url)
                if parsed.scheme != "file" or parsed.netloc or "$" in url:
                    continue
                root = Path(unquote(parsed.path))
                if root.is_absolute() and (root / "repodata/repomd.xml").is_file():
                    yield root.resolve().as_uri()


def local_mod_ssl():
    """Install only signed local packages without replacing the running Apache stack."""
    if subprocess.run(["rpm", "-q", "mod_ssl"], capture_output=True).returncode:
        import dnf
        with dnf.Base() as base:
            base.conf.plugins = False
            base.conf.install_weak_deps = False
            urls = sorted(set(local_repositories()))
            if not urls:
                raise ValueError("No enabled local file-based AppStream media for mod_ssl.")
            for index, url in enumerate(urls):
                repo = base.repos.add_new_repo("icct-local-" + str(index), base.conf, baseurl=[url])
                repo.gpgcheck = True
                repo.skip_if_unavailable = False
            base.fill_sack()
            installed = {p.name for p in base.sack.query().installed()}
            base.install("mod_ssl")
            base.resolve(allow_erasing=False)
            adding = list(base.transaction.install_set)
            if (base.transaction.remove_set or any(p.name in installed for p in adding)
                    or "mod_ssl" not in {p.name for p in adding}):
                raise ValueError("No compatible missing-only mod_ssl transaction for the installed httpd.")
            for pkg in adding:
                if not Path(pkg.localPkg()).is_file() or base.package_signature_check(pkg)[0] != 0:
                    raise ValueError("Missing or untrusted local RPM: " + pkg.name)
            base.do_transaction()
    setup.run(["httpd", "-t"])
    setup.run(["systemctl", "reload", "httpd"])
    if "ssl_module" not in subprocess.check_output(["httpd", "-M"], text=True):
        raise ValueError("Apache has not loaded mod_ssl.")


def provision_services(config, target):
    root, plugin = validate_service_inputs(config)
    user = pwd.getpwuid(config["uid"]).pw_name
    group = grp.getgrgid(config["gid"]).gr_name
    if config["uid"] == 0:
        raise ValueError("The collector service account must not be root.")
    # The runner is installed in a private directory; service paths must point to Cacti.
    previous = setup.PLUGIN
    old_flag = os.environ.get("ICCT_DEFER_RUNNER_TO_FULL_INSTALLER")
    os.environ["ICCT_DEFER_RUNNER_TO_FULL_INSTALLER"] = "1"
    setup.PLUGIN = plugin
    try:
        setup.receiver_services(root, user, group, target, no_packages=True)
        setup.run([sys.executable, plugin / "installation/cli/ntp_access.py", "install", "--user", user])
        setup.configure_peer_discovery(target)
        setup.services(root, user, group)
        notes = []
        if config.get("ssh"):
            setup.configure_ssh(root, user, group,
                                bundles=[str(Path(config["media"]) / "native/guacamole-strict")],
                                **config["ssh"])
            notes.append("SSH broker and Guacamole handshake verified. Check site HTTPS separately.")
        for units, instruction in (
            (("icct-nms-trap-receiver.service", "icct-nms-trap-worker.service"),
             "Trap receiver needs a site authorization file and listener."),
            (("icct-nms-guacd.service", "icct-nms-ssh.service"),
             "SSH broker needs its site HTTPS origin and strict-auth setup."),
        ):
            paths = [Path("/etc/systemd/system") / name for name in units]
            if all(path.is_file() and not path.is_symlink() for path in paths):
                for path in paths:
                    protected_file(path)
                setup.run(["systemctl", "enable", "--now", *units])
                setup.run(["systemctl", "is-active", *units])
            else:
                notes.append(instruction)
        if config.get("local_mod_ssl"):
            try:
                local_mod_ssl()
                notes.append("Apache SSL module loaded. Site certificate trust and firewall access require verification.")
            except Exception as error:
                notes.append("HTTPS setup failed: " + str(error)[:450])
        return notes
    finally:
        # Collect readiness after every service start attempt, including failures.
        # Run PHP as the collector account, not as the privileged runner.
        try:
            setup.run(["/usr/sbin/runuser", "-u", user, "--", "/usr/bin/php",
                       plugin / "installation/cli/check.php", "--save-only"])
        except (ValueError, OSError, subprocess.SubprocessError) as error:
            print("Could not save installation checks: " + str(error), file=sys.stderr)
        setup.PLUGIN = previous
        if old_flag is None:
            os.environ.pop("ICCT_DEFER_RUNNER_TO_FULL_INSTALLER", None)
        else:
            os.environ["ICCT_DEFER_RUNNER_TO_FULL_INSTALLER"] = old_flag
