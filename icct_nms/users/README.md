# Users

Plugin-owned presentation of Cacti User Management, available through **User Setting → Users**.

Eight steps follow Cacti's order: General, Permissions, Group Membership, Graph Permissions,
Device Permissions, Template Permissions, Tree Permissions, and User Settings. Cacti's configured
graph authorization mode controls whether Device or Template Permissions appears.

The module reads and writes Cacti's existing user tables. Shared metadata, field validation,
permission catalogs and table pagination come from the User Groups module; no new schema is needed.
The shared User Groups stylesheet keeps tables, switches and fixed step navigation consistent.

POST requests require User Administration (realm 1) and a valid CSRF token. Editor saves check
an optimistic revision inside a transaction. Passwords are never rendered or logged, blank passwords
preserve the existing hash, and new local passwords must pass Cacti's password rules. Native Cacti
copy/delete/enable/disable functions preserve associated hooks and session/cache cleanup.
Current-login, administrator, guest and template account restrictions are checked server-side.

List row actions include Edit, Delete, Enable, Disable, Copy, and Copy permissions from another user.
Copying permissions uses Cacti's overwrite behavior while preserving login identity/password.
Actions have confirmations; form navigation supports Save and leave, Discard, or Stay.
Refresh/close uses the browser's standard unsaved-changes warning.

## Validation

Run on the Cacti host:

```sh
php users/tests/integration.php /var/www/html/cacti
```

Integration writes use temporary accounts inside a transaction and always roll back. Tests cover
password preservation, duplicate validation, group membership, all four permission-policy types,
settings/view rendering, copying, deletion and current-account protection.
