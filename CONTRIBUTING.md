# Contributing to emAPI Extended

Thanks for your interest! Bug reports, new endpoints and pull requests are welcome.

- **Bugs**: open an issue with your Dolibarr and PHP versions, the request sent (method, route, body without secrets), the answer received and the answer you expected. No API key and no customer data, please.
- **A core route that is broken or fixed on some version**: name the Dolibarr versions you checked. The registry in `class/emapiextregistry.class.php` decides what is exposed on each version, and its matrix is unit-tested.
- **Pull requests**: one topic per PR; follow the Dolibarr coding style (tabs, `dol_include_once`, never a hard-coded `/custom/` path); keep the code valid for PHP 7.4 and Dolibarr 18; add or update tests.

Rules of the module worth knowing before writing code:

- In the API class, every public method becomes a route: helpers are private or live in a service class.
- A route never accepts a file path from the client, and always checks the permission of the core module **and** the access to the object (entity, third party of an external user).
- A *fix* endpoint is only exposed on the versions where the core route is broken.

Before submitting:

```bash
make test    # unit tests and php -l, under PHP 7.4 (Docker) and the local PHP
```

The HTTP scenarios of `tests/integration/` run against a test Dolibarr instance (see its README); they create their own data and delete it.

Version bumps touch three places together: `$this->version` in `core/modules/modEmapiext.class.php`, `EmapiextRegistry::MODULE_VERSION`, and `CHANGELOG.md`. `make build-release` refuses to build when the first two differ.

By contributing, you agree that your contribution is licensed under the GPL-3.0-or-later.
