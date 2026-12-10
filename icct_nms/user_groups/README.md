# User Groups

The **User Groups** menu uses the plugin's own Carbon-style templates and the same
shared shell, form controls, help tooltips and stepper conventions as Add Device.
It does not embed, include or restyle Cacti's administration page.

## Structure

| Location | Responsibility |
| --- | --- |
| `controllers/user_groups.php` | Authentication, User Administration permission, CSRF, request dispatch and redirects |
| `services/metadata.php` | Core settings, realm catalog, step definitions and installed schema limits |
| `services/repository.php` | Cacti table reads, revision fingerprints, filtering and pagination |
| `services/mutations.php` | Validated transactional writes, copy/delete and permission cache invalidation |
| `services/view.php` | Display values, prepared field choices and navigation URLs |
| `templates/` | Page, stepper, fields, permission sections, tables and shared POST context |
| `css/groups.css` | Module-scoped layout using shared plugin styling |
| `js/groups.js` | Selection, unsaved-change warning and bulk confirmation |
| `tests/integration.php` | Rollback-only integration checks against an installed Cacti test VM |

Templates do not query the database. Services do not emit HTML. Field names and
SQL identifiers are code-owned; submitted values use prepared statements.
Comments explain the Cacti integration boundaries and preservation rules.

## Supported workflow

The stepper exposes General, Members, Permissions, Graph Permissions, Device
Permissions, Template Permissions, Tree Permissions and User Settings. Device or
Template steps follow Cacti's configured graph authorization method. A group must
be created before dependent steps can be edited.

Lists include search, row counts, sortable columns, pagination, template filters
where applicable, membership/exception filters and selection actions. Group
operations include create, edit, copy, enable, disable and delete. The top toolbar
uses labelled outline icons; each group has edit/delete icons. Copy naming appears
in a dialog instead of a permanent form below the table. Copies retain
permissions and settings without assigning members.

The realm catalog includes core roles, external links, installed plugin realms
and remaining legacy realms. User settings and their help text come from the
installed `$settings_user` definitions, including metadata additions by plugins.
Font settings follow Cacti's font configuration. Arbitrary third-party hooks that
print native Cacti HTML are not executed by these templates; custom UI extensions
must supply metadata or their own plugin templates.

## Cacti integration

The module uses the existing `user_auth_group`, `user_auth_group_members`,
`user_auth_group_realm`, `user_auth_group_perms` and `settings_user_group` tables.
It requires Cacti User Administration realm 1, not the inventory management realm.
No new authentication database or duplicate group storage is introduced.

General saves retain the core `user_group_admin_setup_sql_save` hook and
`sql_save()`. Graph permission explanations use `get_policy_join_select()` and
`get_permission_string()`. Changes invalidate core permissions through
`reset_group_perms()` and `reset_user_perms()`, including removed members.

Policy 1 means default allow, with exceptions denied. Policy 2 means default deny,
with exceptions granted. Grant/revoke actions translate into these existing core
exception rules. A disabled group does not grant permissions; displayed policies
remain editable configuration.

A revision fingerprint rejects stale editor submissions. Transactions protect
multi-table writes. Unrendered settings and unknown stored extension realms are
preserved. Group names respect the installed database column length (20 characters
on the tested VM), preventing silent database truncation.

## Validation and deployment

Run on a test installation as the Cacti service account:

```sh
php plugins/icct_nms/user_groups/tests/integration.php /var/www/html/cacti
```

The test creates disabled temporary groups inside a transaction and rolls back all
test writes. Tests are CLI-only. Browser checks cover step navigation, settings
saves, tooltips and the shared layout. The module needs no new writable directory:
source files are root-owned mode 0644, directories 0755, with the installation's
normal SELinux contexts.

Plugin registration removes the obsolete preview `page_head` adapter. Deployments
upgrading that preview should remove `services/native_bridge.php`, `js/native.js`,
`js/shell.js`, `css/native.css` and `css/shell.css` from this module only.
