# Standalone regressions

Run these commands in this directory on a Linux test host with PHP CLI, Python 3, Node.js 22 and npm. The PHP checks use ctype, filter, mbstring, DOM and pcntl. Use an isolated checkout without production configuration or offline media for the installer tests.

```sh
npm ci
npm run install:browser
npm test
```

To use an existing compatible Chromium executable, set `CHROMIUM_PATH` to its absolute path and omit the browser download. Run `npm run test:browser` to check only the two browser fixtures. They use local markup and do not log in to a live Cacti instance.

Playwright is a development dependency. Neither Node.js nor Chromium is required by the installed plugin. Live database integration tests require a separate disposable Cacti database.
