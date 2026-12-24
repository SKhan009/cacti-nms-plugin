"""Install missing requirements from verified local RPMs without replacing Cacti's packages."""
from pathlib import Path


def install_missing(files, names, target, preview=False):
    try:
        import dnf
    except ImportError as error:
        raise ValueError('Use the RHEL system Python (/usr/bin/python3) with python3-dnf installed.') from error

    paths = [Path(path).resolve(strict=True) for path in files]
    if not paths or any(not path.is_file() or path.suffix != '.rpm' for path in paths):
        raise ValueError('Verified local RPM files are required.')
    with dnf.Base() as base:
        base.conf.plugins = False
        base.conf.install_weak_deps = False
        base.conf.clean_requirements_on_remove = False
        # Never read repository configuration or download metadata/packages.
        base.fill_sack(load_system_repo=True, load_available_repos=False)
        installed_rpms = list(base.sack.query().installed())
        installed_names = {pkg.name for pkg in installed_rpms}
        installed = {pkg.name for pkg in installed_rpms
                     if pkg.arch in (target['arch'], 'noarch')}
        missing = sorted(set(names) - installed)
        if not missing:
            print('Required packages already installed; reusing existing dependencies.', flush=True)
            return []
        candidates = base.add_remote_rpms([str(path) for path in paths])
        # Do not give the solver alternative versions of already installed RPMs.
        # Post-resolution checks alone reject otherwise valid missing-only plans.
        protected = [pkg for pkg in candidates if pkg.name in installed_names]
        if protected:
            base.sack.add_excludes(protected)
        for name in missing:
            matches = [pkg for pkg in candidates if pkg.name == name and pkg.name not in installed_names
                       and pkg.arch in (target['arch'], 'noarch')]
            if len(matches) != 1:
                raise ValueError('Expected one compatible bundled RPM for ' + name + '.')
            base.package_install(matches[0])
        try:
            base.resolve(allow_erasing=False)
        except dnf.exceptions.DepsolveError as error:
            raise ValueError("Cannot satisfy the offline RPM requirements on this machine: "
                             + str(error)) from error
        adding = {pkg.name for pkg in base.transaction.install_set}
        removing = {pkg.name for pkg in base.transaction.remove_set}
        # Covers upgrades, downgrades, obsoletes, reinstalls and parallel versions.
        replaced = removing | (adding & installed_names)
        if replaced:
            raise ValueError('Offline dependencies would replace installed packages: ' +
                             ', '.join(sorted(replaced)) +
                             '. Rebuild compatible media; existing Cacti packages were preserved.')
        if not set(missing) <= adding:
            raise ValueError('The offline transaction omitted a required package.')
        planned = sorted(adding)
        print('Missing packages and dependencies: ' + ', '.join(planned), flush=True)
        if not preview:
            base.do_transaction()
            # Query a fresh RPM database, not the pre-transaction sack.
            with dnf.Base() as check:
                check.conf.plugins = False
                check.fill_sack(load_system_repo=True, load_available_repos=False)
                present = {pkg.name for pkg in check.sack.query().installed()
                           if pkg.arch in (target["arch"], "noarch")}
            absent = set(names) - present
            if absent:
                raise ValueError("Required RPMs missing after installation: " + ", ".join(sorted(absent)))
            print(f"Verified {len(set(names))} required RPMs on this host.", flush=True)
        return planned
