# Development

This folder contains local-only tooling. It is not part of the installable plugin. The runtime plugin is [../plugin/](../plugin/) and is mounted read-only into each local WordPress container at `wp-content/plugins/penn-onetrust`.

## Prerequisites

- Docker Desktop with Compose v2
- PowerShell, Bash, or a terminal capable of running Docker commands

All example commands below start at [docker/](docker/).

```powershell
Set-Location ./dev/docker
```

## Local WordPress Containers

The standard stack has MariaDB 11.4, WordPress PHP-FPM 8.3, Nginx, and an on-demand WP-CLI utility container. Changes made in `plugin/` are immediately visible in the container mount; restart the relevant service only when a cached asset or PHP opcode cache requires it.

| Installation mode | Compose files | URL | Use case |
| --- | --- | --- | --- |
| Subdirectory-ready | `docker-compose.yml` | `http://localhost:8080` | Default local stack; enable multisite after installation when needed. |
| Single site | `docker-compose.yml` + `docker-compose.single-site.yml` | `http://localhost:8081` | Single-site administration and footer behavior. |
| Subdomain network | `docker-compose.yml` + `docker-compose.subdomain.yml` | `http://penn-onetrust.lvh.me:8082` | Multisite subdomain behavior; `lvh.me` resolves locally. |

### Start a Single Site

```powershell
docker compose -p penn-onetrust-single -f docker-compose.yml -f docker-compose.single-site.yml up -d --wait
docker compose -p penn-onetrust-single -f docker-compose.yml -f docker-compose.single-site.yml run --rm wpcli core install --url=http://localhost:8081 --title="Penn OneTrust Local" --admin_user=admin --admin_password=local-password --admin_email=admin@example.test --skip-email
docker compose -p penn-onetrust-single -f docker-compose.yml -f docker-compose.single-site.yml run --rm wpcli plugin activate penn-onetrust
```

Open `http://localhost:8081/wp-admin/` and sign in as `admin` with `local-password`. These credentials are for disposable local containers only.

### Start the Default Stack

```powershell
docker compose -p penn-onetrust-subdirectory up -d --wait
docker compose -p penn-onetrust-subdirectory run --rm wpcli core install --url=http://localhost:8080 --title="Penn OneTrust Local" --admin_user=admin --admin_password=local-password --admin_email=admin@example.test --skip-email
docker compose -p penn-onetrust-subdirectory run --rm wpcli plugin activate penn-onetrust
```

Use this stack for normal development or convert it to a subdirectory network with the automated test runner described below.

### Start a Subdomain Network

```powershell
docker compose -p penn-onetrust-subdomain -f docker-compose.yml -f docker-compose.subdomain.yml up -d --wait
docker compose -p penn-onetrust-subdomain -f docker-compose.yml -f docker-compose.subdomain.yml run --rm wpcli core multisite-install --url=http://penn-onetrust.lvh.me:8082 --subdomains --title="Penn OneTrust Local" --admin_user=admin --admin_password=local-password --admin_email=admin@example.test --skip-email
docker compose -p penn-onetrust-subdomain -f docker-compose.yml -f docker-compose.subdomain.yml run --rm wpcli plugin activate penn-onetrust --network
```

Create a development site when needed:

```powershell
docker compose -p penn-onetrust-subdomain -f docker-compose.yml -f docker-compose.subdomain.yml run --rm wpcli site create --slug=video-lab --title="Video Lab"
```

The additional site is available at `http://video-lab.penn-onetrust.lvh.me:8082`.

## Container Operations

Use the same `-p` and `-f` arguments as the stack you started.

```powershell
docker compose -p penn-onetrust-single -f docker-compose.yml -f docker-compose.single-site.yml ps
docker compose -p penn-onetrust-single -f docker-compose.yml -f docker-compose.single-site.yml logs -f wordpress nginx
docker compose -p penn-onetrust-single -f docker-compose.yml -f docker-compose.single-site.yml run --rm wpcli plugin status penn-onetrust
docker compose -p penn-onetrust-single -f docker-compose.yml -f docker-compose.single-site.yml down -v --remove-orphans
```

`down -v` removes the local MariaDB and WordPress volumes for that named project. It does not modify the source mounted from `plugin/`.

## Automated Checks

Run PHPUnit alone from this directory:

```powershell
composer install
composer test
```

Use the runners in [../tests/README.md](../tests/README.md) for an isolated Docker smoke test. Their `single`, `subdirectory`, and `subdomain` modes create and remove separate environments on ports `18081`, `18080`, and `18082`. Add `-KeepEnvironment` to inspect an automated environment in the browser after the assertions finish.

## Development Scripts

Use the paired scripts instead of entering Compose arguments manually. They start an idempotent environment: containers are started, WordPress is installed if needed, multisite is configured for the selected network mode, and Penn OneTrust is activated.

```powershell
./dev/penn-onetrust-dev.ps1 -Mode single
./dev/penn-onetrust-dev.ps1 -Action status -Mode single
./dev/penn-onetrust-dev.ps1 -Action logs -Mode subdomain
./dev/penn-onetrust-dev.ps1 -Action wpcli -Mode single -WpArgs @('plugin', 'list')
./dev/penn-onetrust-dev.ps1 -Action stop -Mode single
./dev/penn-onetrust-dev.ps1 -Action test -TestMode all -KeepEnvironment
```

```sh
chmod +x dev/penn-onetrust-dev.sh
./dev/penn-onetrust-dev.sh --mode single
./dev/penn-onetrust-dev.sh --action status --mode single
./dev/penn-onetrust-dev.sh --action logs --mode subdomain
./dev/penn-onetrust-dev.sh --action wpcli --mode single -- plugin list
./dev/penn-onetrust-dev.sh --action stop --mode single
./dev/penn-onetrust-dev.sh --action test --test-mode all --keep-environment
```

`stop` removes the named environment and its local volumes. `wpcli` accepts any WP-CLI command; the PowerShell form accepts its arguments through `-WpArgs`, while the Bash form places them after `--`.