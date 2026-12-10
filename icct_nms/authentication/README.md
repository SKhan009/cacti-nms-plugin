# Authentication

The User Setting → Authentication menu opens the plugin form. It uses the installed Cacti authentication settings catalog, realm 15 (Settings), native setting names, and CSRF protection. It does not change authentication configuration until Save is submitted.

The form provides the native General, Special Users, password complexity, account locking, Web Basic and LDAP sections. Method, LDAP search mode and group membership controls determine which sections are visible. Hidden fields retain their configured values. LDAP passwords are never rendered; blank password and confirmation fields preserve the saved secret.

Saves validate all fields before writing, check for concurrent changes, and use a transaction. Selecting a template account disables it, and Web Basic saves clear authentication cookies, matching Cacti. Native update hooks and data-collector settings replication run after local success. Replication failures are reported in the success notice. Save/Discard/Stay protects navigation from unsaved edits.

Run rollback-only backend and render checks:

```sh
sudo -u apache php plugins/icct_nms/authentication/tests/integration.php /var/www/html/cacti
```
