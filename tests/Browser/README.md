# Browser regression (dev/test only)

Real browser check of the list forms (toggle, copy) against the real front end (`src/Resources/assets/entry/cms.js` -> `forms.js` -> `component/form`), the real list
template and the real `AbstractCrudController` (CSRF, redirect back). Nothing here is part of the package; no global install is needed.

```
# 1. build the front end (node container, packages go to tests/Browser/node_modules)
docker run --rm -v "$PWD":/b -w /b/tests/Browser node:24-alpine sh -c 'npm install --no-audit --no-fund && npx vite build'
# 2. a throw-away database, then the server (php container, port 8099)
docker run -d --name cms-browser -p 127.0.0.1:8099:8099 -v "$PWD":/b -w /b --network <net-with-postgres> \
  -e 'CMS_BUNDLE_TEST_DB_URL=postgresql://user:pass@db:5432/<db>?serverVersion=18&charset=utf8' <php-8.5-image> php -S 0.0.0.0:8099 tests/Browser/server.php
```

Endpoints: `GET /reset` (schema + one row), `GET /articles` (the list), `GET /state` (JSON: rows and one `hits` line per POST that reached toggle/copy), `POST /articles/{id}/toggle|copy`.
The page keeps `window.__errs` (errors, unhandled rejections, `console.error`).

Checks (reset, open `/articles`, wait for the form chunk, then click):
1. toggle button: `hits` has exactly one `toggle` line, the page is reloaded by the browser, the icon matches `rows[0].enabled`, `window.__errs` is empty
   (before the fix: `Cannot read properties of undefined (reading 'status')`, the icon stale).
2. copy button: one `copy` line, `rows` has 2 entries and the list shows both.
3. set `_token` of a form to a wrong value, click: the answer is 403, `rows` unchanged.
4. without JavaScript the forms are the same native POSTs (the component skips `data-type="manual"` forms), so 1-3 hold.
