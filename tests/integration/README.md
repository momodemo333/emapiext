# Integration tests

HTTP scenarios run against a real Dolibarr instance. They are not shipped in the release zip.

- `run.php` runs on any machine with PHP and the curl extension. It calls the REST API and a few pages of the interface.
- `tool.php` runs inside the instance (it loads Dolibarr): it enables the modules the scenarios need, creates the test users and their API keys, flips a few constants, and cleans everything at the end.

```bash
php tests/integration/run.php \
  --url=https://dolibarr.example.com \
  --tool="docker exec -u www-data <web container> php /var/www/html/custom/emapiext/tests/integration/tool.php"
```

Options:

- `--shared`: for an instance used by other people. No other module is enabled, no invoice is validated, the upload setting is not touched; the scenarios that need them are reported as `SKIP`.
- `--no-validate`: the validated, paid and abandoned test invoices get their status straight in the database, so that no trigger of another module runs and no invoice number is taken.
- `--keep-module`: leave emapiext enabled at the end.

What the run does to the instance:

- e-mails are disabled for the duration of the run (`MAIN_DISABLE_ALL_MAILS`), then restored;
- the modules the scenarios need are enabled, then disabled again. Disabling a module leaves its default constants, scheduled jobs and document models behind: on an instance that must come back exactly as it was, save and restore those tables around the run;
- every object is created with the prefix `TEST-APIEXT` (third parties, projects, users `TEST-APIEXT-admin`, `-limited`, `-sub`, `-external`…) and deleted at the end;
- without `--shared`, validated invoices are created: use a test instance, invoice numbers are not given back.

If a run is interrupted, `tool.php cleanup` removes what is left.

The exit code is 0 when no check failed. The last line gives the totals:

```
RESULT 23.0.2: 468 passed, 0 failed, 7 skipped, 0 PHP error(s) in answers
```
