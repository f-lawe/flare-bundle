# Flare Bundle — Agent Guide

## Project overview

- PHP >= 8.3 Symfony bundle that reports errors, logs, and traces to Flare.
- Supports Symfony 7 and 8.
- PSR-4 namespace: `Flawe\FlareBundle\`, mapped to `src/`.
- Bundle configuration and service definitions live in `config/`.
- Public documentation is in `README.md`; user-facing changes are recorded in `CHANGELOG.md`.
- CI is defined in `.github/workflows/pr-checks.yaml`.

## Setup and validation

Install dependencies:

```bash
composer install
```

Run the same checks as CI before completing a change:

```bash
composer validate --strict
composer run test
composer run analyse
composer run check
```

- `composer run test` runs the PHPUnit integration scenarios in `tests/`; see the [testing strategy](docs/testing.md).
- `composer run test:coverage` generates `build/coverage/cobertura.xml` and requires Xdebug or PCOV. The dedicated Code Coverage workflow uploads the report to Codecov for branch reports and linked pull request comments, and checks project coverage against the base with a 1% threshold, while ReportGenerator checks the absolute 75% line-coverage minimum and writes the CI summary.
- `composer run analyse` runs PHPStan at level 10 on `src/`, `config/` and `tests/`.
- `composer run check` checks PHP CS Fixer formatting and `composer.json` normalization.
- `composer run fix` automatically fixes formatting and normalizes Composer files; review its changes carefully.

## Coding conventions

- Add `declare(strict_types=1);` to every PHP file.
- Follow PSR-4 autoloading and existing namespace/directory structures.
- Follow `.php-cs-fixer.dist.php`; do not manually bypass its rules.
- Follow `.editorconfig`: 4-space indentation, UTF-8, LF endings, and a final newline.
- Keep code compatible with PHP 8.3 and Symfony 7/8.
- Prefer focused changes and avoid reformatting unrelated files.
- Do not edit `vendor/`, `.php-cs-fixer.cache`, or other generated files.

## Architecture and compatibility

- Preserve the existing public API unless a breaking change is explicitly requested.
- Keep bundle configuration in `config/definition.php` and service wiring in `config/services.php`.
- Console, Messenger, and Monolog integrations are optional; their absence must not break the bundle.
- An empty or missing Flare key disables Flare without throwing an error.
- Preserve existing behavior for error reporting, logging, sampling, Messenger tracing, and long-running processes unless intentionally changing it.
- Avoid introducing required dependencies without updating `composer.json` and documenting the impact.
- See [Flare service containers](docs/architecture/flare-containers.md) for the discovery/runtime registration flow and Symfony ownership rules.

## Documentation and security

- Update `README.md` when configuration, usage, or public behavior changes.
- Update `CHANGELOG.md` for notable user-facing changes.
- Never commit Flare API keys, `.env` files containing secrets, credentials, or tokens.
- Report validation failures honestly, including any checks that could not be run.
