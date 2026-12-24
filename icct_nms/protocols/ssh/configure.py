#!/usr/bin/env python3
"""Install the explicit Linux/systemd adapter. No database configuration is duplicated."""
import argparse
import json
import os
import pathlib
import pwd
import grp
import shutil
import stat
import subprocess
import sys
import re
import hashlib
import importlib.util
import tempfile
import time
from urllib.parse import urlsplit


def validate_origin(origin):
    parsed = urlsplit(origin)
    if (
        not re.fullmatch(r"https://[A-Za-z0-9.-]+(?::[0-9]+)?", origin)
        or not parsed.hostname
        or parsed.port is not None
        and not 1 <= parsed.port <= 65535
    ):
        raise ValueError("Use an explicit HTTPS origin without a path, credentials or query.")
    return origin


def validate_settings(origin, service_user, state_directory, guacd_port):
    validate_origin(origin)
    if not re.fullmatch(r"[a-z_][a-z0-9_-]*", service_user):
        raise ValueError("Invalid SSH service account.")
    if not re.fullmatch(r"/var/lib/[a-z][a-z0-9_-]*", state_directory):
        raise ValueError("Use an explicit private state directory directly under /var/lib.")
    if not 1024 <= guacd_port <= 65535:
        raise ValueError("Use an unprivileged Guacamole port.")


def verified_guacd(plugin, bundle):
    """Use only the pinned strict-auth build for the target OS/CPU, never a stock guacd."""
    spec = importlib.util.spec_from_file_location(
        "icct_ssh_native", plugin / "installation/cli/native.py"
    )
    native = importlib.util.module_from_spec(spec)
    spec.loader.exec_module(native)
    data = native.verify_bundle(bundle, native.setup.os_info())
    if data["component"] != "guacamole-strict":
        raise ValueError("SSH requires the guacamole-strict native bundle.")
    prefix = pathlib.Path(native.PROFILES["guacamole-strict"]["prefix"])
    for name, details in data["files"].items():
        target = prefix / name
        for checked in [target, *target.parents]:
            if (
                checked.is_symlink()
                or checked.exists()
                and (checked.stat().st_uid != 0 or checked.stat().st_mode & 0o022)
            ):
                raise ValueError("Native SSH files must be root-owned and protected.")
        if (
            not target.is_file()
            or hashlib.sha256(target.read_bytes()).hexdigest() != details["sha256"]
        ):
            raise ValueError(
                "Install the verified native bundle before configuring SSH: " + str(target)
            )
    return prefix, data


def install_native_input(plugin, php, poller, service, group):
    """Permit exactly one PHP script with fixed arguments under the existing non-root account."""
    script = plugin / "protocols/ssh/native_poll.php"
    php = str(pathlib.Path(php).resolve())
    if not all(re.fullmatch(r"[a-z_][a-z0-9_-]*", name) for name in (poller, service, group)):
        raise ValueError("Invalid SSH input account")
    if pwd.getpwnam(service).pw_uid == 0 or service == poller or grp.getgrnam(group).gr_gid == 0:
        raise ValueError("Use separate non-root SSH and poller accounts")
    for path in (pathlib.Path(php), script):
        if not re.fullmatch(r"/[A-Za-z0-9_./-]+", str(path)) or not path.is_file():
            raise ValueError("Invalid native poll path")
        for part in (path, *path.parents):
            if part.is_symlink() or part.stat().st_uid or part.stat().st_mode & 0o022:
                raise ValueError("Require root-controlled SSH input path: " + str(part))
    visudo = shutil.which("visudo")
    if not visudo or not all(os.access(path, os.X_OK) for path in ("/usr/bin/sudo", "/usr/bin/timeout")):
        raise ValueError("Native SSH polling requires sudo, visudo and timeout")
    target = pathlib.Path("/etc/sudoers.d/icct-nms-ssh-input")
    rule = f"{poller} ALL=({service}:{group}) NOPASSWD: NOSETENV: {php} -q {script}\n"
    if target.is_symlink() or (target.exists() and target.read_text() != rule):
        raise ValueError("Existing SSH input policy differs")
    if not target.exists():
        with tempfile.NamedTemporaryFile(mode="w", dir=target.parent, prefix=".nms-") as tmp:
            tmp.write(rule)
            tmp.flush()
            os.fchmod(tmp.fileno(), 0o440)
            subprocess.run([visudo, "-cf", tmp.name], check=True, stdout=subprocess.DEVNULL)
            os.link(tmp.name, target)
    return {"php": php, "user": service, "group": group}


def write_managed(path, content):
    """Retain a changed unit before atomic replacement; repeated setup is idempotent."""
    path = pathlib.Path(path)
    if path.is_symlink():
        raise ValueError("Refusing service configuration symlink: " + str(path))
    # Replace even an identical user-owned local file with a fresh protected
    # inode. Do not carry an old ACL or writable open descriptor into service.
    # A local SSH config is generated from the administrator's approved
    # settings, not from the copied user's file. Always replace its inode,
    # even when bytes match, so old ownership, ACLs and open write handles
    # cannot survive an Enable repair.
    if path.name != "ssh.config.local.json" and path.exists() and path.read_text() == content:
        return
    # Local SSH settings are backed up privately, never alongside web content.
    if path.exists() and path.name != "ssh.config.local.json":
        saved = path.with_name(path.name + ".before-icct-ssh")
        if not saved.exists():
            shutil.copy2(path, saved)
    mode = 0o600 if path.name == "ssh.config.local.json" else 0o644
    fd, temporary = tempfile.mkstemp(prefix=".icct-new-", dir=path.parent)
    try:
        with os.fdopen(fd, "w") as stream:
            os.fchmod(stream.fileno(), mode)
            stream.write(content)
            stream.flush()
            os.fsync(stream.fileno())
        os.replace(temporary, path)
    finally:
        pathlib.Path(temporary).unlink(missing_ok=True)


def protect_http_configuration(plugin, family):
    """Deny static access even when .htaccess overrides are disabled by the administrator."""
    content = (
        '<Directory "'
        + str(plugin)
        + '">\n    <Files "ssh.config.local.json">\n        Require all denied\n    </Files>\n</Directory>\n'
    )
    if family == "rhel":
        write_managed("/etc/httpd/conf.d/icct-nms-ssh-private.conf", content)
        subprocess.run(["httpd", "-t"], check=True)
        subprocess.run(["systemctl", "reload", "httpd"], check=True)
    elif family == "debian":
        write_managed("/etc/apache2/conf-available/icct-nms-ssh-private.conf", content)
        subprocess.run(["a2enconf", "icct-nms-ssh-private"], check=True)
        subprocess.run(["apache2ctl", "configtest"], check=True)
        subprocess.run(["systemctl", "reload", "apache2"], check=True)
    else:
        raise ValueError("No supported Apache adapter for the SSH configuration guard.")


def verified_policy(plugin):
    """EL 9.4 targeted policy generated from the existing module with checkmodule -M -m -C."""
    source = plugin / "protocols/ssh/icct_nms_ssh.te"
    compiled = source.with_name("icct_backend_ssh.cil")
    for path, digest in (
        (source, "9d8963af1d82a0ac7ffb70985324780dc6e186b42549a5acdbc5f0687f2a8fc3"),
        (compiled, "c8687f870741909710b3f4a8168f77242baca2fe1c77d0dca9537f29b3a2aa4e"),
    ):
        if path.is_symlink() or not path.is_file() or hashlib.sha256(path.read_bytes()).hexdigest() != digest:
            raise ValueError("Missing or changed SSH SELinux policy: " + str(path))
    return compiled


def configure_selinux(plugin, use_bundled_policy=False):
    """Permit only the broker socket; retain enforcement and existing HTTP network policy."""
    getenforce = shutil.which("getenforce")
    if not getenforce or subprocess.check_output([getenforce], text=True).strip() not in (
        "Enforcing",
        "Permissive",
    ):
        return
    makefile = pathlib.Path("/usr/share/selinux/devel/Makefile")
    for utility in ["semodule", "semanage", "restorecon"]:
        if not shutil.which(utility):
            raise ValueError("Missing SELinux utility: " + utility)
    if use_bundled_policy:
        subprocess.run(["semodule", "-i", str(verified_policy(plugin))], check=True)
    else:
        if not makefile.is_file() or not shutil.which("make"):
            raise ValueError("Provision make and selinux-policy-devel from the offline bundle.")
        with tempfile.TemporaryDirectory(prefix="icct-ssh-policy-") as directory:
            policy = pathlib.Path(directory) / "icct_backend_ssh.te"
            shutil.copyfile(plugin / "protocols/ssh/icct_nms_ssh.te", policy)
            subprocess.run(
                ["make", "-f", str(makefile), "icct_backend_ssh.pp"],
                cwd=directory, check=True, stdout=subprocess.PIPE, stderr=subprocess.PIPE,
            )
            subprocess.run(["semodule", "-i", str(policy.with_suffix(".pp"))], check=True)
    # RHEL maps /run to /var/run in the SELinux file-context equivalence table.
    pattern = "/var/run/icct-nms-ssh(/.*)?"
    rules = subprocess.check_output(["semanage", "fcontext", "-l", "-C"], text=True)
    exists = any(line.split() and line.split()[0] == pattern for line in rules.splitlines())
    subprocess.run(
        [
            "semanage",
            "fcontext",
            "-m" if exists else "-a",
            "-t",
            "icct_backend_ssh_runtime_t",
            pattern,
        ],
        check=True,
    )


def log_access(base, filename):
    """Use a mountable dedicated Cacti log directory, never a shared parent like /var/log."""
    path = pathlib.Path(filename or base / "log/cacti.log")
    if not path.is_absolute() or path.is_symlink():
        raise ValueError("Expected an absolute Cacti log path with a regular file.")
    directory = path.parent.resolve(strict=True)
    if not directory.is_dir():
        raise ValueError("Missing Cacti log directory.")
    log = directory / path.name
    dedicated = {base / "log", pathlib.Path("/var/log/cacti"), pathlib.Path("/var/log/cacti/log")}
    return str(log), str(directory if directory in dedicated else log)


def check_guacd(web_user, port):
    """Negotiate only protocol selection. Never supply device details or credentials."""
    probe = (
        "import socket,sys\n"
        "with socket.create_connection(('127.0.0.1',int(sys.argv[1])),5) as s:\n"
        "    s.sendall(b'6.select,3.ssh;')\n"
        "    if s.makefile('rb').read(7) != b'4.args,': sys.exit(2)\n"
    )
    command = ["runuser", "-u", web_user, "--", sys.executable, "-I", "-c", probe, str(port)]
    for attempt in range(10):
        result = subprocess.run(command, capture_output=True, timeout=8)
        if result.returncode == 0:
            return
        if result.returncode == 2:
            break
        if attempt < 9:
            time.sleep(0.3)
    raise RuntimeError("Guacamole SSH protocol check failed. Check journalctl -u icct-nms-guacd.")


def wait_for_broker(command):
    """Type=simple starts before PHP opens its socket; wait only for that same endpoint."""
    for attempt in range(40):
        result = subprocess.run(command, capture_output=True, timeout=5)
        if result.returncode == 0:
            if result.stdout.strip().endswith(b"BROKER_CONNECTED"):
                return
            raise RuntimeError("Cacti exited before the SSH socket check. Check Cacti log write access.")
        if result.returncode != 2:
            result.check_returncode()
        if attempt < 39:
            time.sleep(0.25)
    raise RuntimeError("SSH broker did not open its configured socket within the startup deadline.")


def reconcile_local_config(path, existing, desired, state, units=pathlib.Path("/etc/systemd/system"),
                           backups=pathlib.Path("/var/backups/icct-nms-install")):
    """Back up a copied, uninitialized local config. Never retarget a live credential store."""
    if not isinstance(existing, dict):
        raise ValueError("Invalid existing SSH configuration.")
    changed = sorted(k for k in set(existing) | set(desired) if existing.get(k) != desired.get(k))
    info = path.lstat()
    # A copied non-secret config, whatever its desktop owner, is not a
    # privileged input. Only the explicit administrator-approved desired
    # settings are written. A live store or existing unit still blocks changes.
    if (not stat.S_ISREG(info.st_mode)
            or state.exists() or state.is_symlink()
            or any((units / name).exists() or (units / name).is_symlink()
                   for name in ("icct-nms-ssh.service", "icct-nms-guacd.service"))
            or any(existing.get(k, desired[k]) != desired[k] for k in ("master_key", "store_dir"))
            or set(existing) - set(desired) - {"native_input"}):
        raise ValueError("Protected SSH configuration differs in fields " + ", ".join(changed) +
                         ". Existing configuration and credentials retained.")
    backups.mkdir(mode=0o700, parents=True, exist_ok=True)
    if backups.is_symlink() or backups.lstat().st_uid or backups.lstat().st_mode & 0o022:
        raise ValueError("Unsafe SSH backup directory.")
    with tempfile.NamedTemporaryFile(dir=backups, prefix="ssh-config-", delete=False) as out:
        out.write(path.read_bytes())
        out.flush()
        os.fsync(out.fileno())
    print("Preserved uninitialized SSH config at " + out.name + ". Updating fields " + ", ".join(changed))


def main():
    p = argparse.ArgumentParser(description=__doc__)
    p.add_argument("--cacti-path", required=True)
    p.add_argument("--origin", required=True)
    p.add_argument("--web-group", required=True)
    p.add_argument("--web-user", required=True)
    p.add_argument("--poller-id", required=True, type=int)
    p.add_argument("--service-user", default="icct-nms-ssh")
    p.add_argument("--guacd-port", type=int, default=4823)
    p.add_argument("--native-bundle", required=True)
    p.add_argument("--state-directory", default="/var/lib/icct-nms-ssh")
    a = p.parse_args()
    if sys.platform != "linux" or os.geteuid() != 0:
        p.error("Run as root on a Linux system with systemd.")
    base = pathlib.Path(a.cacti_path).resolve()
    plugin = base / "plugins/icct_nms"
    php = shutil.which("php")
    if (
        not (base / "include/cli_check.php").is_file()
        or not (plugin / "protocols/ssh/gateway.php").is_file()
        or not php
    ):
        p.error("Installed Cacti, ICCT NMS SSH files and PHP CLI are required.")
    validate_settings(a.origin, a.service_user, a.state_directory, a.guacd_port)
    if a.poller_id < 1:
        p.error("Use a valid native collector ID.")
    state = pathlib.Path(a.state_directory)
    prefix, native_manifest = verified_guacd(plugin, a.native_bundle)
    if not re.fullmatch(r"[a-z_][a-z0-9_-]*", a.web_group):
        p.error("Invalid service account or web group.")
    for utility in ["systemctl", "systemd-analyze", "setfacl", "useradd", "runuser"]:
        if not shutil.which(utility):
            p.error("Required service utility missing: " + utility)
    subprocess.run(
        [
            php,
            "-r",
            "foreach (['openssl','posix','pcntl','sockets'] as $e) {if (!extension_loaded($e)) {fwrite(STDERR, 'Missing PHP extension: '.$e);exit(2);}}",
        ],
        check=True,
    )
    group = grp.getgrnam(a.web_group)
    if pwd.getpwnam(a.web_user).pw_uid == 0:
        p.error("The PHP web account must not be root.")
    code = (
        'require $argv[1]."/include/cli_check.php"; if (!db_fetch_cell_prepared("SELECT id '
        'FROM poller WHERE id=?",array((int)$argv[2]))) exit(3); echo '
        'json_encode(array("ssh_config"=>$config["icct_backend_ssh_config"]??null,"url_path"=>$config["url_path"],"log_path"=>read_config_option("path_cactilog")));'
    )
    result = json.loads(
        subprocess.check_output(["runuser", "-u", a.web_user, "--", php, "-r", code, str(base), str(a.poller_id)], text=True)
    )
    result["log_path"], writable_log = log_access(base, result["log_path"])
    if result["log_path"] != "/var/log/cacti.log" and pathlib.Path(result["log_path"]).parent not in {
        base / "log", pathlib.Path("/var/log/cacti"), pathlib.Path("/var/log/cacti/log")
    }:
        p.error("SSH provisioning needs a dedicated Cacti log directory.")
    key = state / "master.key"
    config = {
        "control_socket": "/run/icct-nms-ssh/control.sock",
        "store_dir": str(state / "secrets"),
        "master_key": str(key),
        "origin": a.origin,
        "guacd_listen": "127.0.0.1:" + str(a.guacd_port),
        "poller_id": a.poller_id,
    }
    config_file = plugin / "ssh.config.local.json"
    # Existing collectors may keep their active settings outside the web root.
    # Never redirect an installer write to an arbitrary path from Cacti.
    if result.get("ssh_config") and result["ssh_config"] != str(config_file):
        external = pathlib.Path(result["ssh_config"])
        if (external != pathlib.Path("/etc/icct-nms/ssh.config.local.json")
                or not external.is_file() or external.parent.is_symlink()
                or any(item.stat().st_uid or item.stat().st_mode & 0o022
                       for item in (external, external.parent))):
            p.error("Review the administrator-managed external SSH configuration before enabling native input.")
        config_file = external
    for checked in [
        str(state),
        str(state / "secrets"),
        str(state / "master.key"),
        str(config_file),
    ]:
        if pathlib.Path(checked).is_symlink():
            p.error("Refusing symlink in service configuration: " + checked)
    native = {"php": str(pathlib.Path(php).resolve()), "user": a.service_user, "group": a.web_group}
    if config_file.exists() and json.loads(config_file.read_text()) not in (config, dict(config, native_input=native)):
        if config_file != plugin / "ssh.config.local.json":
            p.error("Administrator-managed external SSH configuration differs. Existing settings retained.")
        try:
            reconcile_local_config(config_file, json.loads(config_file.read_text()), dict(config, native_input=native), state)
        except ValueError as error:
            p.error(str(error))
    try:
        user = pwd.getpwnam(a.service_user)
    except KeyError:
        subprocess.run(
            [
                "useradd",
                "--system",
                "--home-dir",
                str(state),
                "--shell",
                "/sbin/nologin",
                a.service_user,
            ],
            check=True,
        )
        user = pwd.getpwnam(a.service_user)
    if user.pw_uid == 0 or user.pw_shell not in [
        "/sbin/nologin",
        "/usr/sbin/nologin",
        "/bin/false",
    ]:
        p.error("Use a dedicated non-root service account without an interactive shell.")
    protect_http_configuration(plugin, native_manifest["target"]["family"])
    # Record the reconciled non-secret settings before creating state so a later
    # interrupted first start can be retried without appearing to retarget a live store.
    if config_file.exists() and json.loads(config_file.read_text()) not in (config, dict(config, native_input=native)):
        write_managed(config_file, json.dumps(config, indent=2) + "\n")
    for suffix in ["", "/secrets"]:
        path = pathlib.Path(str(state) + suffix)
        if path.exists() and (path.stat().st_uid != user.pw_uid or path.stat().st_mode & 0o077):
            p.error("Existing SSH state must belong to the selected private service account.")
        path.mkdir(exist_ok=True)
        os.chown(path, user.pw_uid, group.gr_gid)
        path.chmod(0o700)
    if not key.exists():
        fd = os.open(key, os.O_WRONLY | os.O_CREAT | os.O_EXCL, 0o600)
        with os.fdopen(fd, "wb") as stream:
            stream.write(os.urandom(32))
    if (
        key.stat().st_uid not in [0, user.pw_uid]
        or len(key.read_bytes()) != 32
        or key.stat().st_mode & 0o077
    ):
        p.error("Existing SSH key has invalid ownership, length or permissions.")
    os.chown(key, user.pw_uid, group.gr_gid)
    key.chmod(0o600)
    config["native_input"] = install_native_input(plugin, php, a.web_user, a.service_user, a.web_group)
    write_managed(config_file, json.dumps(config, indent=2) + "\n")
    # Remove any inherited named ACL before making the generated file readable
    # to the approved web group; never preserve a desktop user's write access.
    subprocess.run(["setfacl", "-b", "--", str(config_file)], check=True)
    os.chown(config_file, 0, group.gr_gid)
    config_file.chmod(0o640)
    unit = (plugin / "protocols/ssh/icct-nms-ssh.service.in").read_text()
    for tag, value in {
        "SERVICE_USER": a.service_user,
        "WEB_GROUP": a.web_group,
        "PHP_BINARY": php,
        "PLUGIN_PATH": str(plugin),
        "CACTI_PATH": str(base),
        "CACTI_LOG_ACCESS": writable_log,
        "STATE_NAME": state.name,
    }.items():
        if any(c in value for c in '\n\r"\\%'):
            p.error(
                "Service paths and identities cannot contain control characters or systemd escape characters."
            )
        unit = unit.replace("@" + tag + "@", value)
    guacd_unit = (plugin / "protocols/ssh/guacamole/icct-nms-guacd.service.in").read_text()
    guacd_user = "icct-nms-guacd"
    try:
        daemon = pwd.getpwnam(guacd_user)
    except KeyError:
        subprocess.run(
            [
                "useradd",
                "--system",
                "--user-group",
                "--home-dir",
                "/nonexistent",
                "--shell",
                "/sbin/nologin",
                guacd_user,
            ],
            check=True,
        )
        daemon = pwd.getpwnam(guacd_user)
    if daemon.pw_uid == 0 or daemon.pw_shell not in [
        "/sbin/nologin",
        "/usr/sbin/nologin",
        "/bin/false",
    ]:
        p.error("Guacamole requires its dedicated non-interactive account.")
    guacd_unit = guacd_unit.replace("@GUACD_BINARY@", str(prefix / "sbin/guacd")).replace(
        "@GUACD_PORT@", str(a.guacd_port)
    )
    target = native_manifest["target"]
    configure_selinux(plugin, (target["id"], target["version"], target["arch"]) == ("rhel", "9.4", "x86_64"))
    write_managed("/etc/systemd/system/icct-nms-guacd.service", guacd_unit)
    write_managed("/etc/systemd/system/icct-nms-ssh.service", unit)
    # This proof contains hashes only. Never copy credentials into an installer receipt.
    write_managed(prefix / "icct-verified.json", json.dumps(native_manifest, indent=2) + "\n")
    # Cacti can be enabled before its first log write. Keep existing log data
    # and ownership, and apply the ACL to the file we actually opened.
    flags = os.O_RDONLY | os.O_NOFOLLOW | os.O_NONBLOCK
    try:
        log_fd = os.open(result["log_path"], flags | os.O_CREAT | os.O_EXCL, 0o640)
        created = True
    except FileExistsError:
        log_fd = os.open(result["log_path"], flags)
        created = False
    try:
        if not stat.S_ISREG(os.fstat(log_fd).st_mode):
            raise ValueError("Cacti log must be a regular file.")
        if created:
            os.fchown(log_fd, pwd.getpwnam(a.web_user).pw_uid, group.gr_gid)
        subprocess.run(["setfacl", "-m", "u:" + a.service_user + ":rw", f"/proc/self/fd/{log_fd}"],
                       pass_fds=(log_fd,), check=True)
    finally:
        os.close(log_fd)
    subprocess.run(
        [
            "systemd-analyze",
            "verify",
            "/etc/systemd/system/icct-nms-guacd.service",
            "/etc/systemd/system/icct-nms-ssh.service",
        ],
        check=True,
    )
    subprocess.run(["systemctl", "daemon-reload"], check=True)
    for name in ["icct-nms-guacd.service", "icct-nms-ssh.service"]:
        subprocess.run(["systemctl", "enable", "--now", name], check=True)
        subprocess.run(["systemctl", "restart", name], check=True)
        subprocess.run(["systemctl", "is-active", "--quiet", name], check=True)
    if shutil.which("restorecon"):
        subprocess.run(["restorecon", "-RF", "/run/icct-nms-ssh", str(config_file)], check=True)
    # A running process alone is insufficient: require the actual local control socket.
    probe = "require $argv[1].'/include/cli_check.php';require_once $argv[1].'/plugins/icct_nms/shared/services/backend.php';$c=icct_backend_ssh_config();$s=@stream_socket_client('unix://'.$c['control_socket'],$n,$e,3);if(!$s)exit(2);fclose($s);echo 'BROKER_CONNECTED';"
    wait_for_broker(["runuser", "-u", a.web_user, "--", php, "-r", probe, str(base)])
    check_guacd(a.web_user, a.guacd_port)
    print(
        json.dumps(
            {
                "broker_socket": "connected",
                "guacd_ssh_protocol": "accepted",
                "configuration": str(config_file),
                "service": "icct-nms-ssh",
                "guacd_service": "icct-nms-guacd",
                "guacd_listen": config["guacd_listen"],
                "origin": a.origin,
                "status": "ready",
            },
            indent=2,
        )
    )


if __name__ == "__main__":
    main()
