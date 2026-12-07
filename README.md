# emAPI Extended (emapiext)

[![License: GPL v3](https://img.shields.io/badge/license-GPL%20v3-blue.svg)](LICENSE)
[![Dolibarr](https://img.shields.io/badge/Dolibarr-18%20to%2025-263c5c.svg)](https://www.dolibarr.org)
[![PHP](https://img.shields.io/badge/PHP-%E2%89%A5%207.4-777bb4.svg)](https://www.php.net)
[![Latest release](https://img.shields.io/github/v/release/momodemo333/emapiext)](https://github.com/momodemo333/emapiext/releases/latest)

Extra REST API endpoints for Dolibarr 18 to 25: the routes the core API lacks, plus temporary fixes for core routes that are broken on some versions.

*Version française : [README.fr.md](README.fr.md).*

- **Time spent**: list, read, create, update without losing fields, and link lines to an invoice (one by one or in batches).
- **Documents**: generate the PDF of an object and attach a file to an object, by element name and id, with the right checks of the object.
- **Leave**: leave types and balances.
- **Fixes**: HTML signature of a user (Dolibarr 20+), deletion of a ticket (Dolibarr 20 to 24).

No SQL table, no menu, no permission of its own: the module only adds routes under `/emapiext/` and reuses the permissions of the core modules.

## Requirements

- Dolibarr 18.0 to 25.0, PHP 7.4 or later.
- The core module **API REST** enabled (emapiext depends on it), and an API key for the calling user.

## Installation

1. Download `module_emapiext-x.y.z.zip` from the [latest release](https://github.com/momodemo333/emapiext/releases/latest) and unzip it in the `custom/` directory of Dolibarr (or deploy it from *Home > Setup > Modules > Deploy external module*).
2. Enable **emAPI Extended** in *Home > Setup > Modules*.
3. The routes appear in the API explorer (`/api/index.php/explorer`) under `emapiext`.

## Endpoints

All routes are under `/api/index.php/emapiext/` and authenticate like the core API (`DOLAPIKEY` header).

| Key | Route | Kind | Permission |
|---|---|---|---|
| `status` | `GET /status` | addition | any authenticated user |
| `timespent.list` | `GET /timespent` | addition | `projet/lire` |
| `timespent.get` | `GET /timespent/{id}` | addition | `projet/lire` |
| `timespent.create` | `POST /timespent` | addition | `projet/creer` |
| `timespent.update` | `PUT /timespent/{id}` | addition | `projet/creer` |
| `timespent.setinvoiced` | `POST /timespent/{id}/setinvoiced` | addition | `projet/creer` + `facture/lire` + `facture/creer` |
| `timespent.setnotinvoiced` | `POST /timespent/{id}/setnotinvoiced` | addition | `projet/creer`, and `facture/creer` when the line is linked |
| `timespent.setinvoiced.batch` | `POST /timespent/setinvoiced` | addition | `projet/creer` + `facture/lire` + `facture/creer` |
| `timespent.setnotinvoiced.batch` | `POST /timespent/setnotinvoiced` | addition | `projet/creer`, and `facture/creer` when a line is linked |
| `documents.build` | `POST /documents/build` | addition | write permission of the element (table below) |
| `documents.attach` | `POST /documents/attach` | addition | write permission of the element (table below) |
| `holidays.types` | `GET /holidays/types` | addition | `holiday/read` |
| `holidays.balances` | `GET /holidays/balances` | addition | `holiday/read` (`holiday/readall` for everybody) |
| `users.signature` | `PUT /users/{id}/signature` | fix | administrator, or `user/user/creer`, or oneself with `user/self/creer` |
| `tickets.delete` | `DELETE /tickets/{id}` | fix | `ticket/delete` |

As with the core API, an administrator has no implicit permission: the calling user must hold the permissions listed.
On top of the permission, every route checks the access to the object itself (entity, third party of an external user, private projects).

### Which endpoints are exposed on which version

`GET /emapiext/status` gives the exact state on your instance. By default:

| Endpoint | 18 | 19 | 20 | 21 | 22 | 23 | 24 | 25 |
|---|---|---|---|---|---|---|---|---|
| the 13 additions | yes | yes | yes | yes | yes | yes | yes | yes |
| `users.signature` | 501 | 501 | yes | yes | yes | yes | yes | yes |
| `tickets.delete` | 501 | 501 | yes | yes | yes | yes | yes | 501 |

A *fix* endpoint is only exposed on the versions where the core route is broken. Elsewhere it answers `501 Not Implemented` with a message naming the core route to use, for instance `Not exposed on Dolibarr 25.0.0: fixed in core, use DELETE /tickets/{id}`:

- `PUT /users/{id}` of the core strips the HTML of the signature from Dolibarr 20 on; in 18 and 19 it keeps it, so the fix is not needed there.
- `DELETE /tickets/{id}` of the core crashes (`Call to undefined function dol_is_dir()`) from Dolibarr 20 to 24; it works in 18 and 19 and is fixed in 25.

An administrator can force each endpoint on or off in the setup page of the module (*Automatic* / *Always active* / *Always inactive*). A disabled endpoint answers `501 Disabled by administrator`.

## Time spent

A line is always returned in this shape:

```json
{
  "id": 349, "task_id": 303, "project_id": 39, "thirdparty_id": 538,
  "date": "2026-11-06", "datehour": "2026-11-06 12:00:00", "with_hour": 0,
  "duration": 1800, "user_id": 25, "product_id": 41, "note": "…",
  "invoice_id": null, "invoice_line_id": null
}
```

`duration` is in seconds. A line without hour (`with_hour` 0) is stored at 12:00.

```bash
# List (filters: project_id, task_id, user_id, invoiced=0|1, date_start, date_end, limit ≤ 500, page)
curl -H "DOLAPIKEY: $KEY" "$URL/api/index.php/emapiext/timespent?project_id=39&invoiced=0&date_start=2026-11-01&date_end=2026-11-30"

# Create
curl -X POST -H "DOLAPIKEY: $KEY" -H "Content-Type: application/json" \
  -d '{"task_id": 303, "date": "2026-11-05 09:30:00", "duration": 2700, "note": "Workshop", "product_id": 41}' \
  "$URL/api/index.php/emapiext/timespent"

# Update: only the fields sent change
curl -X PUT -H "DOLAPIKEY: $KEY" -H "Content-Type: application/json" \
  -d '{"duration": 3600}' "$URL/api/index.php/emapiext/timespent/349"

# Link to an invoice (invoice_line_id and force are optional)
curl -X POST -H "DOLAPIKEY: $KEY" -H "Content-Type: application/json" \
  -d '{"invoice_id": 935, "invoice_line_id": 2107}' "$URL/api/index.php/emapiext/timespent/349/setinvoiced"

# Batch: all or nothing, up to 500 ids
curl -X POST -H "DOLAPIKEY: $KEY" -H "Content-Type: application/json" \
  -d '{"ids": [349, 350, 351], "invoice_id": 935}' "$URL/api/index.php/emapiext/timespent/setinvoiced"
```

Rules:

- The note is stored as plain text: HTML tags are removed, as the screens of Dolibarr do.
- `PUT` refuses a line that is already invoiced (`409`); unlink it first with `setnotinvoiced`.
- `setinvoiced` accepts a draft, validated or paid invoice; it refuses an abandoned invoice (`409`), an invoice of another entity (`403`), a line already linked to another invoice (`409`) and, unless `force` is 1, an invoice whose third party is not the one of the project (`409`). A project without third party is accepted.
- A batch that fails on one id changes nothing; the message names the id.

### Why not the core route?

`PUT /tasks/{id}/timespent/{timespent_id}` of the core rewrites the whole line: on Dolibarr 18 to 25, calling it on a line linked to an invoice **erases the invoice link** (`invoice_id` and `invoice_line_id` come back empty), and the note, the product and the user of the line are overwritten when they are not sent. The erased link was observed on the eight versions (18.0.8, 19.0.4, 20.0.4, 21.0.1, 22.0.4, 23.0.2, 24.0.0-beta, 25.0.0-beta): see the integration test "core PUT … on an invoiced line". `PUT /emapiext/timespent/{id}` only changes the fields sent and never touches the link.

## Documents

```bash
# Generate the PDF of an object (model and langcode optional; return_content=1 to get the file in base64)
curl -X POST -H "DOLAPIKEY: $KEY" -H "Content-Type: application/json" \
  -d '{"element": "supplier_invoice", "id": 12, "return_content": 1}' "$URL/api/index.php/emapiext/documents/build"

# Attach a file to an object
curl -X POST -H "DOLAPIKEY: $KEY" -H "Content-Type: application/json" \
  -d "{\"element\": \"thirdparty\", \"id\": 538, \"filename\": \"contract.pdf\", \"content_base64\": \"$(base64 -w0 contract.pdf)\"}" \
  "$URL/api/index.php/emapiext/documents/attach"
```

Both answer with `modulepart` and `relative_path`, the two values `GET /documents/download` of the core expects.

| `element` | Write permission checked | `build` | `attach` |
|---|---|---|---|
| `invoice` | `facture/creer` | yes | yes |
| `supplier_invoice` | `fournisseur/facture/creer` or `supplier_invoice/creer` | yes | yes |
| `order` | `commande/creer` | yes | yes |
| `supplier_order` | `fournisseur/commande/creer` or `supplier_order/creer` | yes | yes |
| `proposal` | `propal/creer` | yes | yes |
| `supplier_proposal` | `supplier_proposal/creer` | yes | yes |
| `contract` | `contrat/creer` | yes | yes |
| `intervention` | `ficheinter/creer` | yes | yes |
| `shipment` | `expedition/creer` | yes | yes |
| `expensereport` | `expensereport/creer`, and the report must be one's own or of a subordinate (or `expensereport/writeall_advance`) | yes | yes |
| `project` | `projet/creer`, and write access to the project (an external user: projects of its own third party only) | yes | yes |
| `ticket` | `ticket/write` | from Dolibarr 20 | yes |
| `thirdparty` | `societe/creer` | no (`400`) | yes |

Notes:

- The file goes to the directory the core uses for the object, so it shows up in the *Linked files* tab, and it is indexed like an upload made from the interface.
- `build` uses the model asked, else the model of the object, else the default model of the module. When the default constant names a model that is not enabled, the first enabled model is used. A model name with a path is refused: ODT templates are used only when they are the model of the object or the default one.
- `attach` refuses names with a path, and the extensions `.php`, `.phar`, `.phtml`, `.htaccess` and `.user.ini` (`400`). Like the core, it adds `.noexe` to files a web server could execute. An existing file is refused (`409`) unless `overwrite` is 1.
- Sizes: `attach` follows the upload limit of the instance (`MAIN_UPLOAD_DOC`; `403` when uploads are disabled, `413` over the limit). `build` with `return_content` refuses files over 10 MB (`413`; constant `EMAPIEXT_BUILD_MAX_CONTENT_SIZE`, in bytes).
- The core never grants `societe/creer` to an external user, so an external user cannot attach a file to a third party, even its own.

## Leave

```bash
curl -H "DOLAPIKEY: $KEY" "$URL/api/index.php/emapiext/holidays/types"            # active=1 (default), 0 or -1 for all
curl -H "DOLAPIKEY: $KEY" "$URL/api/index.php/emapiext/holidays/balances?user_id=12"  # user_id and type_id optional
```

Without `holiday/readall`, a user only sees its own balances and those of its subordinates; an external user is refused.

## Fixes

```bash
# Signature with HTML kept (scripts and event handlers removed), Dolibarr 20+
curl -X PUT -H "DOLAPIKEY: $KEY" -H "Content-Type: application/json" \
  -d '{"signature": "<p>Regards,<br><a href=\"https://example.com\">Example</a></p>"}' \
  "$URL/api/index.php/emapiext/users/12/signature"

# Delete a ticket, Dolibarr 20 to 24
curl -X DELETE -H "DOLAPIKEY: $KEY" "$URL/api/index.php/emapiext/tickets/6"
```

## Errors

`400` invalid parameter (an id that is not a positive integer, a bad date, an unknown element, a module that is not enabled…), `401` bad API key, `403` missing permission or object out of reach, `404` object not found, `409` conflict (line already invoiced, file already there…), `413` file too large, `501` endpoint not exposed on this version or disabled by the administrator.

Refusals (`403`, `409`) and writes are logged in the Dolibarr log with the `[EMAPIEXT]` prefix.

## Tests

```bash
make test    # unit tests and php -l, under PHP 7.4 (Docker) and the local PHP
```

The HTTP integration scenarios are in `tests/integration/` (see its README): they run against a real instance, create their own data prefixed `TEST-APIEXT` and delete it.

## Roadmap

Planned for 1.1: the expense report and leave routes that older versions of the core lack (lines, validate, approve, pay…), and `documents/list` and `documents/download` by element and id.

Open points, as they stand in 1.0.0:

- `user_id` is free when creating or updating a line: a user with `projet/creer` can record time for any user of the entity.
- `GET /emapiext/status` gives the PHP and Dolibarr versions to any authenticated user, external users included.
- `documents/attach` asks for the write permission of the object, like the screens; it does not ask for `ecm/upload`, which the core `POST /documents/upload` also requires.
- A date refused by a timesheet rule of the instance answers `500` with the message of the core.

## Contributing and security

Issues and pull requests are welcome: see [CONTRIBUTING.md](CONTRIBUTING.md). Security reports: see [SECURITY.md](SECURITY.md).

## License and author

GPL-3.0-or-later. See [LICENSE](LICENSE).

**Morgan Demoulin — [E-dem](https://www.e-dem.com/en/produits/emapiext)**, Dolibarr integrator. Commercial support, installation and custom development are available through E-dem.
