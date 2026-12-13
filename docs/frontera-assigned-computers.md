# Assigned computers and remote access

The optional assigned-computers preview and separate connection flow are disabled by default. The preview checks current eligibility and does not create a session. The separate session option allows an eligible signed-in employee to request a connection to an assigned computer. These changes introduce no migration or live configuration. A real employee session, acceptance and rollout remain unverified.

**Your devices** shows the preview only for an eligible customer owner, admin or staff member with a current customer binding. Assignment and device eligibility are checked again for the signed-in customer. A selection is short-lived, single-use and protected against cross-site requests. When sessions are off, **Check access** reports eligibility without connecting. When sessions are enabled, **Connect** starts the separate connection flow. Revoked or expired assignments and changed access end the attempt or session.

The connection page loads the viewer before sending its JSON connection request. Viewer loading has a four-second bound. The connection and subsequent progress checks have an eight-second freshness bound. Failure, cancellation or leaving the page runs cleanup once. If the viewer cannot load, return to **Your devices** and try again. The page offers **Cancel connection** while waiting and **Stop session** after the viewer opens. Only a matching endpoint receipt confirms that a session ended. Missing or invalid confirmation is reported as unconfirmed, and cancelling a pending request does not claim that a remote session ended.

## Synthetic checks

From the repository root, use PHP CLI and Node.js. Install the locked test dependencies with `npm ci --prefix tools/shots` and the Playwright Chromium browser with `npx --prefix tools/shots playwright install chromium`. The browser fixtures use synthetic data, intercepted requests and a simulated viewer. They do not need customer data or a live service.

```sh
php app/tests/portal_add_computer_test.php
node --test app/tests/portal_frontera_browser_test.mjs app/tests/portal_frontera_sessions_browser_test.mjs
```

The PHP fixture includes assignment role, scope, validation and rendering cases. The browser fixtures cover the device preview, desktop and phone layouts, connection startup, failure, cancellation, Stop and expiry. `app/tests/portal_devices_mysql_test.php` additionally exercises the controller and binding lifecycle with a disposable synthetic MySQL database. It requires explicit test-server opt-in and must use an isolated server.

A separate optional cross-application fixture requires matching Frontera and Milepost test sources, a built viewer, Go, Playwright Chromium and PHP CLI with PDO SQLite, mbstring, cURL and OpenSSL. Its default uses a loopback transport seam. From the Milepost checkout, run `node portal/tests/frontera_wfh_browser_test.mjs "<Frontera server directory>" "<Safeharbor app directory>"`. Set `MP_FRONTERA_TEST_RELAY=1` for the optional relay mode and unset it afterward. That mode exercises separate synthetic origins and loopback TURN, including assignment, typing, fullscreen, host-confirmed Stop and assignment removal. Both modes use synthetic identities and a test document. They do not establish a live employee connection or customer acceptance.
