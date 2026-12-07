# Changelog

## 1.0.1 — 2026-12-07

- A disabled emapiext no longer answers: every route, `GET /emapiext/status` included, now returns 501 `Module emapiext is disabled` while the module is off. The core loads the API file of a module from the URL without checking that the module is enabled, so until now the endpoints kept working after the module was disabled, as long as its files were present.

## 1.0.0 — 2026-12-04

First version, for Dolibarr 18.0 to 25.0 and PHP 7.4 or later.

- Time spent: `GET /emapiext/timespent`, `GET /emapiext/timespent/{id}`, `POST /emapiext/timespent`, `PUT /emapiext/timespent/{id}` (only the fields sent change, the invoice link is kept), `setinvoiced` and `setnotinvoiced` for one line or a batch of up to 500 lines.
- Documents: `POST /emapiext/documents/build` and `POST /emapiext/documents/attach` for 13 kinds of objects, with the write permission and the access rule of each object.
- Leave: `GET /emapiext/holidays/types` and `GET /emapiext/holidays/balances`.
- Fixes: `PUT /emapiext/users/{id}/signature` (Dolibarr 20+, the core strips the HTML) and `DELETE /emapiext/tickets/{id}` (Dolibarr 20 to 24, the core route crashes).
- `GET /emapiext/status` and a setup page showing which endpoints are exposed on the running version, with a per-endpoint override.
