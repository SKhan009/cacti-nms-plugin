# Plugin section permissions

Users and User Groups share the ICCT NMS Section Permissions matrix. Each of the twelve menu sections has View and Edit grants stored as native Cacti plugin realms. Edit includes View. Direct user grants and grants inherited from enabled groups combine using Cacti's native authorization logic.

These grants restrict plugin access in addition to existing Cacti realms, device/graph restrictions and the legacy plugin entry permission. They do not grant core Cacti rights. Users administering plugin users still need the Cacti Users/Groups realm, for example.

Setup registers stable `icct_permission_<section>_<view|edit>.php` virtual realms. On first registration only, existing users/groups with the corresponding legacy entry realm receive both grants, preserving their current effective access; existing core write checks remain in place. Later setup runs never restore revoked section grants.

All authenticated plugin controllers use `shared/services/auth.php`. The common guard rejects unauthorized page reads and writes before a controller handles them. Non-GET requests require Edit except explicitly read-only fault reads and Chat attachment downloads/read receipts. SSH requires Edit even for GET. Shared topology write routes derive the section from their actual operation, not an attacker-selected tab. Existing CSRF, object access, and management checks remain authoritative.

Navigation hides unavailable sections. View-only pages disable mutation controls; Device Management uses its existing read-only mode. Browser controls are presentation only: direct POST requests are independently denied by the server. The dashboard login option also respects Dashboard access.

Validation:

```sh
php plugins/icct_nms/shared/tests/section_permissions.php
sudo -u apache php plugins/icct_nms/shared/tests/section_permissions_integration.php /var/www/html/cacti
```

The native integration checks create temporary accounts/groups inside a transaction and roll back all changes.

The Plugin Permissions section includes **View Cacti Backend** in both account editors. It controls the plugin header shortcut and also requires native Console Access. Direct Cacti browser pages also require this grant, checked by the config_insert hook before controller execution. Native Cacti realms still apply. Login, logout, own profile/password changes and graph-data endpoints remain available under their native checks. CLI and remote poller requests are unaffected. Enabled group grants are additive. On first registration, existing Console Access grants initialize shortcut visibility; later upgrades preserve administrator choices.

Submenu View/Edit grants cover Automation / Networks and Discovered Devices; Configuration / Widget Configuration, Topology Configuration and General Diagnosis; MIB Repository / MIB Files; and Settings / Installation Checks. Each requires the matching parent access. New submenu grants copy the parent’s respective View/Edit grants once, preserving existing choices. Dashboard layout/widget saves require Widget Configuration Edit.
