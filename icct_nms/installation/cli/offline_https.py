"""Verified EL9.4 HTTPS dependencies and local Apache provisioning."""
import hashlib
import ipaddress
import json
import os
from pathlib import Path
import re
import shutil
import socket
import ssl
import subprocess
import tempfile
import time
from urllib.parse import urlsplit

# AlmaLinux 9.4 vault AppStream (mod_ssl, sscg) and BaseOS. RPM headers signed
# by BF18AC2876178908D6E71267D36CB86CB86B3716, payload digests verified at build.
PACKAGES = {
    "hostname-3.23-6.el9.x86_64.rpm": "2cb4db37e0c8f27b4bb23dee49d3af66d91f1cedf02242d343251ed45b81b853",
    "libpath_utils-0.2.1-53.el9.x86_64.rpm": "b917ba7f30cf6938d877674afce1226bea99be8ff3bcbef2abc77ebe547e7b1e",
    "mod_ssl-2.4.57-11.el9_4.1.x86_64.rpm": "ce073846abdf36a20ea6b69138f0798aaa696659ed50d8851e36939d0e66d25a",
    "mod_ssl-2.4.57-11.el9_4.x86_64.rpm": "a6f800a601d5d54de8163301c166769cec6791158e6b42a8f402c7e020af1f8f",
    "mod_ssl-2.4.57-8.el9.x86_64.rpm": "834a10af69879063677936dc1dbc8ea8eca0baaf82159e57a37b7b64bcea3b93",
    "sscg-3.0.0-7.el9.x86_64.rpm": "f0ffdac0f79420edc374c4b7282e031a7261187e65f166d8e3770336651b334c",
}
FACTORY = "c12f09eda85f55cc678d02b74d448b3768d3492c79fe7c93130b36da3c525e11"
CONFIG = Path("/etc/httpd/conf.d/ssl.conf")
CERTS = Path("/etc/pki/tls/certs")
KEYS = Path("/etc/pki/tls/private")


def files(media, target):
    root = Path(media) / "https"
    if (target.get("id"), target.get("version"), target.get("arch")) != ("rhel", "9.4", "x86_64"):
        raise ValueError("No matching embedded HTTPS media for this host.")
    if root.is_symlink():
        raise ValueError("Unsafe HTTPS media directory.")
    result = []
    for name, expected in PACKAGES.items():
        path = root / name
        if path.is_symlink() or not path.is_file() or hashlib.sha256(path.read_bytes()).hexdigest() != expected:
            raise ValueError("Missing or changed HTTPS package: " + str(path))
        result.append(path)
    return result


def select(media, target):
    if subprocess.run(["rpm", "-q", "mod_ssl"], capture_output=True).returncode == 0:
        return []
    version = subprocess.check_output(
        ["rpm", "-q", "--qf", "%{VERSION}-%{RELEASE}.%{ARCH}", "httpd-core"], text=True).strip()
    paths = files(media, target)
    required = "mod_ssl-" + version + ".rpm"
    if required not in PACKAGES:
        raise ValueError("No matching bundled " + required + ". Existing Apache packages were preserved.")
    print("Selected embedded " + required, flush=True)
    return [p for p in paths if not p.name.startswith("mod_ssl-") or p.name == required]


def auto_origin():
    candidates = set()
    for value in subprocess.check_output(["hostname", "-I"], text=True).split():
        addr = ipaddress.ip_address(value)
        if addr.version == 4 and not (addr.is_loopback or addr.is_link_local or addr.is_unspecified):
            candidates.add(str(addr))
    if not candidates:
        # A collector with no LAN IPv4 can still provide HTTPS to its own desktop.
        # Never infer a network-facing host from the browser's Host header.
        return "https://localhost"
    if len(candidates) != 1:
        raise ValueError("Specify --ssh-origin https://HOST for this collector with multiple IPv4 addresses.")
    return "https://" + candidates.pop()


def local_only(host):
    return host.lower() in ("localhost", "127.0.0.1")


def endpoint(origin):
    parsed = urlsplit(origin)
    host, port = parsed.hostname or "", parsed.port if parsed.port is not None else 443
    if (parsed.scheme != "https" or not 1 <= port <= 65535 or not re.fullmatch(
            r"[A-Za-z0-9](?:[A-Za-z0-9.-]*[A-Za-z0-9])?", host) or len(host) > 253):
        raise ValueError("Invalid HTTPS host or port.")
    try:
        address = ipaddress.IPv4Address(host)
    except ValueError:
        if re.fullmatch(r"[0-9.]+", host) or any(not label or len(label) > 63 for label in host.split(".")):
            raise ValueError("Invalid DNS name or IP address.")
        return host, port, "DNS:" + host
    return host, port, "IP:" + str(address)


def replace_file(path, data, mode):
    if path.is_symlink():
        raise ValueError("Refusing symlink: " + str(path))
    with tempfile.NamedTemporaryFile(dir=path.parent, delete=False) as stream:
        tmp = Path(stream.name)
        try:
            stream.write(data)
            stream.flush()
            os.fchmod(stream.fileno(), mode)
            os.replace(tmp, path)
        finally:
            tmp.unlink(missing_ok=True)
    if shutil.which("restorecon"):
        subprocess.run(["restorecon", str(path)], check=True)


def certificate(host, san):
    suffix = hashlib.sha256(host.encode()).hexdigest()[:20]
    key = KEYS / ("icct-" + suffix + ".key")
    cert = CERTS / ("icct-" + suffix + ".crt")
    if any(p.is_symlink() or (p.exists() and (not p.is_file() or p.stat().st_uid != os.geteuid()
            or p.stat().st_mode & (0o077 if p == key else 0o022))) for p in (key, cert)):
        raise ValueError("Unsafe HTTPS certificate or key permissions.")
    if cert.exists() and not key.exists():
        raise ValueError("Managed HTTPS private key missing. Restore it before retrying.")
    if not cert.exists() or subprocess.run(["openssl", "x509", "-in", str(cert), "-noout",
                                             "-checkend", "2592000"], capture_output=True).returncode:
        with tempfile.TemporaryDirectory() as temp:
            private = Path(temp) / "private.key"
            public = Path(temp) / "public.crt"
            flags = ["-key", key] if key.exists() else ["-newkey", "rsa:3072", "-nodes", "-keyout", private]
            subprocess.run(["openssl", "req", "-new", "-x509", "-sha256", "-days", "365",
                            *flags, "-subj", "/CN=" + (host if len(host) <= 64 else "ICCT NMS"),
                            "-addext", "subjectAltName=" + san, "-addext", "basicConstraints=critical,CA:FALSE",
                            "-addext", "extendedKeyUsage=serverAuth", "-out", public],
                           check=True, capture_output=True)
            if not key.exists():
                replace_file(key, private.read_bytes(), 0o600)
            replace_file(cert, public.read_bytes(), 0o644)
    ssl.SSLContext(ssl.PROTOCOL_TLS_SERVER).load_cert_chain(cert, key)
    return cert, key


def render(host, port, cert, key):
    listen = f"127.0.0.1:{port}" if local_only(host) else str(port)
    virtual = f"127.0.0.1:{port}" if local_only(host) else f"_default_:{port}"
    body = (f"Listen {listen} https\n<VirtualHost {virtual}>\n"
            f"    ServerName {host}\n    SSLEngine on\n    SSLProtocol -all +TLSv1.2 +TLSv1.3\n"
            f"    SSLCertificateFile {cert}\n    SSLCertificateKeyFile {key}\n</VirtualHost>\n").encode()
    return b"# ICCT managed " + hashlib.sha256(body).hexdigest().encode() + b"\n" + body


def probe(host, port, cert=None, address="127.0.0.1"):
    context = ssl.create_default_context(cafile=str(cert) if cert else None)
    with socket.create_connection((address, port), timeout=3) as connection:
        with context.wrap_socket(connection, server_hostname=host) as secure:
            if cert and secure.getpeercert(binary_form=True) != ssl.PEM_cert_to_DER_cert(cert.read_text()):
                raise ValueError("Apache is serving a different certificate.")



def local_interface(host):
    addresses = {item[4][0] for item in socket.getaddrinfo(host, None, socket.AF_INET)}
    interfaces = json.loads(subprocess.check_output(["ip", "-j", "-4", "address", "show", "up"], text=True))
    if local_only(host):
        matches = {(link["ifname"], addr["local"]) for link in interfaces
                   for addr in link.get("addr_info", [])
                   if "LOOPBACK" in link.get("flags", []) and addr.get("local") == "127.0.0.1"}
        if addresses != {"127.0.0.1"} or len(matches) != 1:
            raise ValueError("Local HTTPS requires a verified IPv4 loopback interface.")
        return matches.pop()
    matches = {(link["ifname"], addr["local"]) for link in interfaces
               for addr in link.get("addr_info", []) if addr.get("scope") == "global"
               and addr.get("local") in addresses and "LOOPBACK" not in link.get("flags", [])}
    if len(matches) != 1:
        raise ValueError("HTTPS origin must identify exactly one active local IPv4 address. Firewall unchanged.")
    return matches.pop()


def security_files(host, repair=False):
    """Check Apache configuration and only the key pair managed by this installer."""
    paths = [(CONFIG, None)]
    if CONFIG.is_symlink() or not CONFIG.is_file():
        raise ValueError("Missing or unsafe Apache ssl.conf.")
    cert = None
    if CONFIG.read_bytes().startswith(b"# ICCT managed "):
        suffix = hashlib.sha256(host.encode()).hexdigest()[:20]
        cert = CERTS / ("icct-" + suffix + ".crt")
        paths += [(cert, 0o644), (KEYS / ("icct-" + suffix + ".key"), 0o600)]
    for path, mode in paths:
        if (path.is_symlink() or not path.is_file() or path.stat().st_uid != 0
                or path.stat().st_mode & 0o022 or (mode and path.stat().st_mode & 0o777 != mode)):
            raise ValueError("Unsafe HTTPS ownership or permissions: " + str(path))
        if repair and shutil.which("restorecon"):
            subprocess.run(["restorecon", str(path)], check=True)
        if shutil.which("matchpathcon") and selinux_active():
            subprocess.run(["matchpathcon", "-V", str(path)], check=True)
    return cert


def selinux_active():
    return bool(shutil.which("getenforce") and
                subprocess.check_output(["getenforce"], text=True).strip() in ("Enforcing", "Permissive"))


def http_port(port, repair=False):
    if not selinux_active():
        return
    rules = subprocess.check_output(["semanage", "port", "-l"], text=True,
                                    env=dict(os.environ, LC_ALL="C"))
    owners = set()
    for line in rules.splitlines():
        fields = line.split(None, 2)
        if len(fields) != 3 or fields[1] != "tcp":
            continue
        for low, high in re.findall(r"(\d+)(?:-(\d+))?", fields[2]):
            if int(low) <= port <= int(high or low):
                owners.add(fields[0])
    if "http_port_t" in owners:
        return
    conflicts = owners - {"unreserved_port_t", "port_t", "ephemeral_port_t", "reserved_port_t"}
    if conflicts or not repair or port < 1024:
        raise ValueError(f"TCP {port} lacks SELinux http_port_t. Existing labels preserved: {sorted(owners)}")
    subprocess.run(["semanage", "port", "-a", "-t", "http_port_t", "-p", "tcp", str(port)], check=True)
    return True


def firewall(*options, query=False):
    result = subprocess.run(["firewall-cmd", *options], text=True, capture_output=True,
                            env=dict(os.environ, LC_ALL="C"), timeout=30)
    if query and result.returncode in (0, 1):
        return result.returncode == 0
    if result.returncode and not (options[0].startswith("--get-zone-of-interface=")
                                  and result.stdout.strip() == "no zone"):
        raise ValueError("firewalld: " + (result.stderr or result.stdout).strip())
    return result.stdout.strip()


def allow_https(interface, address, port, repair=False):
    if not shutil.which("firewall-cmd") or firewall("--state") != "running":
        raise ValueError("Active firewalld is required for automatic HTTPS access. Firewall unchanged.")
    zone = firewall("--get-zone-of-interface=" + interface)
    if zone == "no zone":
        zone = firewall("--get-default-zone")
    if not re.fullmatch(r"[A-Za-z0-9_.-]+", zone):
        raise ValueError("Cannot determine HTTPS firewalld zone.")
    rule = f'rule family="ipv4" destination address="{address}" port port="{port}" protocol="tcp" accept'
    added = []
    try:
        for scope in (["--permanent"], []):
            flags = [*scope, "--zone=" + zone]
            if (firewall(*flags, f"--query-port={port}/tcp", query=True)
                    or (port == 443 and firewall(*flags, "--query-service=https", query=True))
                    or firewall(*flags, "--query-rich-rule=" + rule, query=True)):
                continue
            if not repair:
                raise ValueError(f"Missing {'permanent' if scope else 'runtime'} HTTPS rule in {zone}.")
            firewall(*flags, "--add-rich-rule=" + rule)
            added.append(flags)
            if not firewall(*flags, "--query-rich-rule=" + rule, query=True):
                raise ValueError("firewalld did not confirm HTTPS access.")
    except Exception:
        for flags in reversed(added):
            firewall(*flags, "--remove-rich-rule=" + rule)
        raise
    return f"Verified runtime and permanent firewalld access for {address}:{port}/tcp on {interface} in {zone}."


def check_access(origin, repair=False):
    host, port, _ = endpoint(origin)
    interface, address = local_interface(host)
    cert = security_files(host, repair)
    http_port(port)
    listeners = subprocess.check_output(["ss", "-H", "-lntp", "sport", "=", ":" + str(port)], text=True)
    if not listeners.strip() or any('"httpd"' not in row for row in listeners.splitlines()):
        raise ValueError(f"Expected only Apache on TCP {port}. Firewall unchanged.")
    probe(host, port, cert, address=address)
    if local_only(host):
        return "Verified local HTTPS at " + origin + ". No network firewall changes required."
    return allow_https(interface, address, port, repair)


def configure(origin):
    host, port, san = endpoint(origin)
    if CONFIG.is_symlink() or not CONFIG.is_file() or CONFIG.stat().st_mode & 0o022:
        raise ValueError("Missing or unsafe Apache ssl.conf. Existing Apache configuration retained.")
    original = CONFIG.read_bytes()
    first, _, body = original.partition(b"\n")
    managed = first == b"# ICCT managed " + hashlib.sha256(body).hexdigest().encode()
    factory = hashlib.sha256(original).hexdigest() == FACTORY
    if not managed:
        try:
            probe(host, port)
            return "Existing trusted HTTPS endpoint verified."
        except ConnectionRefusedError:
            pass
        except ssl.SSLCertVerificationError as error:
            # Replace only the pinned factory configuration when it serves
            # an untrusted default localhost certificate.
            if not factory:
                raise ValueError("Existing TLS listener retained. Check its certificate: " + str(error)) from error
        except (OSError, ValueError) as error:
            raise ValueError("Existing TLS listener retained. Check its certificate: " + str(error)) from error
        if not factory:
            raise ValueError("Administrator-managed ssl.conf retained. Verify the requested HTTPS listener.")
    cert, key = certificate(host, san)
    desired = render(host, port, cert, key)
    if original != desired:
        if factory:
            backup = CONFIG.with_name("ssl.conf.icct-original")
            if not backup.exists():
                replace_file(backup, original, 0o600)
        replace_file(CONFIG, desired, 0o644)
    reloaded = False
    port_added = False
    try:
        security_files(host, repair=True)
        subprocess.run(["httpd", "-t"], check=True)
        port_added = http_port(port, repair=True)
        if port_added:
            http_port(port)
        subprocess.run(["systemctl", "reload", "httpd"], check=True)
        reloaded = True
        for attempt in range(12):
            try:
                probe(host, port, cert)
                break
            except (OSError, ValueError):
                if attempt == 11:
                    raise
                time.sleep(0.5)
    except Exception:
        if port_added:
            subprocess.run(["semanage", "port", "-d", "-p", "tcp", str(port)], check=False)
        if original != desired:
            replace_file(CONFIG, original, 0o644)
            if reloaded:
                subprocess.run(["systemctl", "reload", "httpd"], check=True)
        raise
    fingerprint = hashlib.sha256(ssl.PEM_cert_to_DER_cert(cert.read_text())).hexdigest()
    message = f"Verified {origin} locally. Self-signed certificate {cert}, SHA256 {fingerprint}. Client trust is separate."
    print(message, flush=True)
    return message
