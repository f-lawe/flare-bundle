# Testing strategy

## Principle

The bundle is tested through scenarios rather than through isolated tests for every method. A scenario starts with a Symfony configuration, builds the bundle services, drives the public integration points, and checks the observable result.

The main integration points are:

- the bundle extension and the compiled Symfony `ContainerBuilder`;
- the public `flare` service;
- Symfony's event dispatcher and `HttpKernel` for HTTP requests;
- the payloads produced by the real Spatie Flare client.

Code coverage helps find branches that no scenario reaches and acts as a regression guard through the **75% minimum line-coverage threshold enforced in CI**. It is not a target to maximize: scenarios should be chosen for the observable behavior they verify, not solely to increase the percentage. A focused test is appropriate when a branch cannot be exercised realistically through an external scenario.

## Test harness

`tests/Support/BundleTestCase.php` builds a real container and loads the bundle extension. The extension is loaded manually so the test can replace the `Sender` definition before compilation. The replacement is public and shared, which ensures that Flare's runtime service locator and the test use the same instance.

The harness also registers a public `EventDispatcher` and uses Symfony's `RegisterListenersPass` to connect the bundle's tagged event subscribers. The HTTP scenario uses a real `HttpKernel` and `ControllerResolver`; it does not call subscriber methods directly.

`tests/Support/RecordingSender.php` is the only test double. It implements Spatie's `Sender` interface, records the endpoint, entity type, and payload, and returns a successful response. Tests therefore do not need a Flare account, an API key, or network access. The Spatie client, recorders, exporters, and bundle services remain real.

Tests that instantiate or boot Flare run in a separate PHP process with global-state preservation disabled. Flare can register exception handlers, VarDumper handlers, and shutdown callbacks; process isolation prevents those global effects from leaking into other tests.

## Deterministic scenarios

Scenarios use the smallest configuration that exercises the behavior being tested. In particular:

- `use_defaults: false` avoids unrelated recorders;
- `sampling.strategy: always` makes trace generation deterministic;
- `subtasks: never` selects the normal HTTP lifecycle;
- `disable_api_queue: true` sends the generated payload during the scenario instead of waiting for a later queue flush.

Assertions focus on stable behavior: response status, payload entity type, endpoint, span names, and selected attributes. They do not compare complete payloads, generated trace and span IDs, timestamps, or the total number of spans. OpenTelemetry attributes are read through a small test helper that converts their `key`/`value` representation into scalar values.

## Initial scenarios

The first test suite contains three test methods:

1. **Default configuration** compiles the container and resolves the public `flare` service. With the default empty key, the provider is disabled, so this is a runtime wiring smoke test, not a test of enabled recorders.
2. **Missing or empty key** uses a data provider for an omitted key, an empty string, and a whitespace-only string. Reporting returns `null`, logging is accepted, and the recording sender receives nothing.
3. **Successful main HTTP request** uses a fake key, request collection, always-on sampling, and the normal lifecycle. A routing listener at priority 32 supplies the route and controller between the bundle's routing listeners. The test checks the response, one trace payload, and the request/route/response attributes.

The data provider means that PHPUnit reports more executions than there are test methods.

## Adding scenarios

Add a new integration test using the existing harness:

1. Choose the smallest bundle configuration that reaches the desired behavior.
2. Build the container and replace only the network sender.
3. Drive the appropriate external interface, such as `HttpKernel`, the event dispatcher, or the public `flare` service.
4. Assert stable observables through `RecordingSender` or the public Flare API.
5. Isolate the test in a separate process when it instantiates or boots Flare.

Future scenarios can cover HTTP errors and subrequests, Console commands, Messenger dispatch and worker outcomes, log levels, sampling rules, and long-running processes. The HTTP exception scenario is intentionally left for the next increment.

## Commands

Install dependencies and run the checks from the project root:

```bash
composer install
composer run test
composer run analyse
composer run check
```

`composer run test` runs PHPUnit using `phpunit.xml.dist`. `composer run analyse` runs PHPStan at level 10 for `src/`, `config/` and `tests/`; `composer run check` checks formatting and Composer normalization.

## Coverage report

Run the following command with Xdebug or PCOV enabled to generate a Cobertura XML report:

```bash
composer run test:coverage
```

The report is written to `build/coverage/cobertura.xml`, which is ignored by Git. The dedicated `.github/workflows/code-coverage.yaml` workflow installs PCOV and runs this command on pushes and pull requests targeting `master`, as well as on manual dispatches.

The workflow sets up .NET 10 and uses **ReportGenerator 5.6.3** to generate a Markdown job summary directly from the Cobertura file. No additional Composer package is required. ReportGenerator enforces the line-coverage threshold with:

```yaml
customSettings: minimumCoverageThresholds:lineCoverage=75;maximumDecimalPlacesForCoverageQuotas=2
```

The check fails below **75%**. The threshold was raised from 45% after the suite reached **77.40%** of the lines in `src/` (339/438 lines). To prevent merging, mark the `PHPUnit coverage` check as required in the branch protection rules.

After PHPUnit creates the Cobertura report, the workflow uploads it directly to Codecov with `codecov/codecov-action@v5`. The explicit `files` input and `disable_search` ensure that only `build/coverage/cobertura.xml` is uploaded, and `fail_ci_if_error: true` makes upload failures fail the CI job. The pull request number is passed explicitly so internal pull request uploads are associated with the correct report. A direct link to the tested commit's report is also added to the CI job summary. No coverage artifact or secondary publication workflow is required.

Codecov associates each upload with the tested commit. On a pull request, it compares the head commit with the base commit, creates or updates a coverage comment, publishes coverage checks, and provides a detailed report in its web interface. Pushes to `master` provide the base report and update the default-branch report and badge linked from the README. Both base and head reports are needed for a complete comparison. The available comment fields and checks depend on the Codecov plan.

The comment configuration uses `require_base: false` and `hide_project_coverage: false`, allowing even the initial integration pull request to receive a comment with direct links to its Codecov report. A base report is still required for comparison metrics.

The root `codecov.yml` enables the `codecov/project` check on pull requests with `target: auto` and `threshold: 1%`. It compares project coverage with the base commit using this 1% threshold. This complements the absolute 75% threshold enforced by ReportGenerator; it does not replace it. Project coverage checks are unavailable for organizations on Codecov's Team plan.

ReportGenerator still generates the Markdown job summary and enforces the **75% line-coverage threshold**. Its final enforcement step preserves a failed `PHPUnit coverage` check. The Codecov upload runs before ReportGenerator, so the report is submitted even when the coverage threshold fails.

Before the first upload, enable the repository in Codecov and install its GitHub integration. Add the repository upload token as the `CODECOV_TOKEN` GitHub Actions secret. Fork pull requests do not receive this secret, so the repository's Codecov tokenless upload policy must permit those contributions. GitHub Pages, the `pages-content` storage branch, artifact retention, and custom badge generation are no longer used for coverage publication.
