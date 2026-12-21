"""RHEL system RPM/DNF bridge; compatible with the RHEL 8 platform Python."""
import json
import sys


def apply_transaction(action, names, files, target, step, preview=False):
    import dnf

    # The sack contains the installed RPM database and verified local media only.
    # Reject upgrades, obsoletes and dependency removals before applying a transaction.
    with dnf.Base() as base:
        base.conf.plugins = False
        base.conf.install_weak_deps = False
        base.conf.clean_requirements_on_remove = False
        base.fill_sack(load_system_repo=True, load_available_repos=False)
        installed_names = {pkg.name for pkg in base.sack.query().installed()}
        if action == "install":
            candidates = base.add_remote_rpms([str(path) for path in files])
            protected = [pkg for pkg in candidates if pkg.name in installed_names]
            if protected:
                base.sack.add_excludes(protected)
            for name in names:
                matches = [pkg for pkg in candidates if pkg.name == name and pkg.name not in installed_names
                           and pkg.arch in (target["arch"], "noarch")]
                if len(matches) != 1:
                    raise ValueError("Expected one matching local RPM for " + name + ".")
                base.package_install(matches[0])
        else:
            for package in base.sack.query().installed().filter(name=list(names)):
                base.package_remove(package)
        base.resolve(allow_erasing=False)
        adding = {pkg.name for pkg in base.transaction.install_set}
        removing = {pkg.name for pkg in base.transaction.remove_set}
        if action == "install" and (removing or adding & installed_names or not set(names) <= adding):
            raise ValueError("Installation would replace existing packages or omit a requested package.")
        if action == "uninstall" and (adding or removing != set(names)):
            other = sorted(adding | (removing - set(names)))
            raise ValueError(
                "Removal would also change these RPMs: " + ", ".join(other)
                if other else "The installed RPM selection changed. Review removal again."
            )
        planned = sorted(adding if action == "install" else removing)
        step("Transaction checked for changes to existing packages.", "Affected RPMs: " + ", ".join(planned))
        if not preview:
            base.do_transaction()


if __name__ == "__main__":
    payload = json.load(sys.stdin)
    if payload["operation"] == "compare":
        import rpm
        print(rpm.labelCompare(tuple(payload["left"]), tuple(payload["right"])))
    elif payload["operation"] == "transaction":
        messages = []
        apply_transaction(payload["action"], payload["names"], payload["files"],
                          payload["target"], lambda *lines: messages.extend(lines),
                          preview=payload["preview"])
        print(json.dumps(messages))
    else:
        raise ValueError("Unsupported RPM bridge operation.")
