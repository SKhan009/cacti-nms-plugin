# Plugin login screen

The `custom_login` hook replaces Cacti's login presentation after native authentication processing. The main entry point is `plugins/icct_nms/login/controllers/login.php`; unauthenticated requests to the Cacti backend enter through this page. The plugin's authentication-refresh adapter uses the same entry point.

The form retains native field names, CSRF protection, login extension hooks, LDAP/domain choices, remember-me handling, and native account validation. Successful logins retain the existing user/group landing policy. Revisiting the login URL with the browser-referrer policy uses the plugin dashboard policy to avoid returning to the login page indefinitely. Cacti core files are not modified.

The login page uses local plugin logos, fonts, CSS, and JavaScript. Disabling the plugin restores Cacti's native login presentation.

## Verification

`python3 icct_nms/login/tests/http_integration.py` checks the deployed project VM through localhost port 8080 and SSH alias `cacti-rhel9`. It creates a temporary account with dashboard access and removes that account in `finally`; native login audit records remain. Checks cover the main entry point, invalid CSRF tokens, invalid passwords, successful dashboard redirects, signed-in visits, and logout.
