# Test Suite

This folder contains every test artifact for the plugin:

- `run-tests.ps1`: PowerShell runner for Windows.
- `run-tests.sh`: Bash runner for macOS, Linux, and WSL.
- `MANUAL_TESTS.md`: browser, accessibility, failure-recovery, and deployment gates that cannot be asserted reliably by a shell smoke test.
- `*.php`: PHPUnit regression tests and their WordPress test shim.

## Automated Runners

Both runners always execute PHPUnit, PHP syntax checks, and `git diff --check`. Use a mode to add an isolated Docker smoke deployment:

| Mode | Additional automated work | Local URL |
| --- | --- | --- |
| `automated` | Unit, lint, and diff checks only | None |
| `single` | Provisions, activates, and checks a single WordPress site | `http://localhost:18081` |
| `subdirectory` | Converts WordPress to a subdirectory network, activates the plugin network-wide, creates `video-lab`, and checks both routes | `http://localhost:18080/video-lab/` |
| `subdomain` | Provisions a subdomain network, activates the plugin network-wide, creates `video-lab`, and checks both hostnames | `http://video-lab.penn-onetrust.lvh.me:18082` |
| `all` | Runs every mode in sequence | All of the above |
| `manual` | Prints the location of the manual checklist without provisioning anything | None |

The smoke environments are removed after a successful or failed run. Add `-KeepEnvironment` or `--keep-environment` when you need to inspect an environment in a browser.

The runners default to ports `18081`, `18080`, and `18082` so they do not collide with the normal local Compose environments on `8081`, `8080`, and `8082`. Override `PENN_ONETRUST_SINGLE_PORT`, `PENN_ONETRUST_SUBDIRECTORY_PORT`, or `PENN_ONETRUST_SUBDOMAIN_PORT` for Bash; use `-SingleSitePort`, `-SubdirectoryPort`, or `-SubdomainPort` for PowerShell.

### PowerShell

```powershell
./tests/run-tests.ps1
./tests/run-tests.ps1 -Mode single
./tests/run-tests.ps1 -Mode subdirectory -KeepEnvironment
./tests/run-tests.ps1 -Mode subdomain
./tests/run-tests.ps1 -Mode all
./tests/run-tests.ps1 -Mode manual
```

### Bash

```sh
chmod +x tests/run-tests.sh
./tests/run-tests.sh
./tests/run-tests.sh --mode single
./tests/run-tests.sh --mode subdirectory --keep-environment
./tests/run-tests.sh --mode subdomain
./tests/run-tests.sh --mode all
./tests/run-tests.sh --mode manual
```

The runners use `local-password` only for disposable local administrators. They must never be pointed at a production WordPress installation.

## PowerShell Reports

Every PowerShell run writes one detailed, timestamped JSON report after it completes, including when a check fails. By default, it is saved in `tests/reports/`:

- `test-report-YYYYMMDD-HHMMSS.json`: complete test record for review, automation, or archival.

The report records the plugin version read from `plugin/penn-onetrust.php`, the overall result, every command that ran, start and finish times, duration, pass/fail status, captured command output, PHPUnit's test and assertion totals, and a separate step for each PHPUnit TestDox test. The runner prints the report path at the end of the prompt output. `tests/reports/` is generated locally and ignored by Git.

Add `-ReportDirectory <path>` to save the reports elsewhere.

```powershell
./tests/run-tests.ps1 -Mode all
Get-ChildItem ./tests/reports
Get-Content ./tests/reports/test-report-YYYYMMDD-HHMMSS.json | ConvertFrom-Json
```

## Installable Plugin

The complete installable plugin is [../plugin/](../plugin/). It is already isolated from Git metadata, tests, Docker, Composer, and other development tooling. Copy that folder directly into `wp-content/plugins/`, or create a ZIP of the `plugin/` folder with the operating system's normal compression tool before using WordPress's **Upload Plugin** flow.