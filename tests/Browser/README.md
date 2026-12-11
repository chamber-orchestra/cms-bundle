# Browser regression (dev/test only)

Real browser check of the list forms (toggle, copy) against the real front end (`src/Resources/assets/entry/cms.js` -> `forms.js` -> `component/form`), the real list
template and the real `AbstractCrudController` (CSRF, redirect back). Nothing here is part of the package; no global install is needed.

**Pre-release step** (not part of `composer test`: it needs docker, a network with PostgreSQL and a PHP 8.5 image): `composer browser-test`, or `sh tests/Browser/run.sh`.
It builds the front end (node container), starts the PHP server on a throw-away database (dropped at the end), runs chromium (puppeteer-core in the node container, no global install)
through the checks below, in both modes (with and without JavaScript), and exits non-zero when one fails. Settings (environment): `CMS_BROWSER_NET`, `CMS_BROWSER_PHP_IMAGE`,
`CMS_BROWSER_DB_HOST`, `CMS_BROWSER_DB_USER`, `CMS_BROWSER_DB_PASS`, `CMS_BROWSER_DB`. The opt-out rule for every template form is also checked without a browser by `tests/Unit/Twig/FormsOptOutTest.php`.

Endpoints: `GET /reset` (schema + one row), `GET /articles` (the list), `GET /state` (JSON: rows and one `hits` line per POST that reached toggle/copy), `POST /articles/{id}/toggle|copy`.
The page keeps `window.__errs` (errors, unhandled rejections, `console.error`).

Checks (reset, open `/articles`, wait for the form chunk, then click):
1. toggle button: `hits` has exactly one `toggle` line, the page is reloaded by the browser, the icon matches `rows[0].enabled`, `window.__errs` is empty
   (before the fix: `Cannot read properties of undefined (reading 'status')`, the icon stale).
2. copy button: one `copy` line, `rows` has 2 entries and the list shows both.
3. set `_token` of a form to a wrong value, click: the answer is 403, `rows` unchanged.
4. without JavaScript the forms are the same native POSTs (the component skips `data-type="manual"` forms), so 1-3 hold.
