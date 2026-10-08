[CmdletBinding()]
param(
    [ValidateSet('start', 'stop', 'status', 'logs', 'wpcli', 'test')]
    [string]$Action = 'start',
    [ValidateSet('single', 'subdirectory', 'subdomain')]
    [string]$Mode = 'single',
    [string[]]$WpArgs = @(),
    [ValidateSet('automated', 'single', 'subdirectory', 'subdomain', 'all')]
    [string]$TestMode = 'automated',
    [switch]$KeepEnvironment
)

$ErrorActionPreference = 'Stop'
        $previousErrorActionPreference = $ErrorActionPreference
        $ErrorActionPreference = 'SilentlyContinue'
        try {
            $null = & docker @composeArguments @Arguments 2>&1
        }
        finally {
            $ErrorActionPreference = $previousErrorActionPreference
        }
$RepositoryRoot = Split-Path -Parent $PSScriptRoot
$DockerDirectory = Join-Path $PSScriptRoot 'docker'

function Get-Environment {
    switch ($Mode) {
        'single' {
            return @{
                Project = 'penn-onetrust-single'
                Port = 8081
                Url = 'http://localhost:8081'
                Files = @('docker-compose.yml', 'docker-compose.single-site.yml')
                Network = $false
            }
        }
        'subdirectory' {
            return @{
                Project = 'penn-onetrust-subdirectory'
                Port = 8080
                Url = 'http://localhost:8080'
                Files = @('docker-compose.yml')
                Network = $true
            }
        }
        'subdomain' {
            return @{
                Project = 'penn-onetrust-subdomain'
                Port = 8082
                Url = 'http://penn-onetrust.lvh.me:8082'
                Files = @('docker-compose.yml', 'docker-compose.subdomain.yml')
                Network = $true
            }
        }
    }
}

function Invoke-Compose {
    param(
        [hashtable]$Environment,
        [string[]]$Arguments,
        [switch]$AllowFailure,
        [switch]$Quiet
    )

    $composeArguments = @('compose', '-p', $Environment.Project)
    foreach ($file in $Environment.Files) {
        $composeArguments += @('-f', (Join-Path $DockerDirectory $file))
    }
    if ($Quiet) {
        $previousErrorActionPreference = $ErrorActionPreference
        $ErrorActionPreference = 'SilentlyContinue'
        try {
            $null = & docker @composeArguments @Arguments 2>&1
        }
        finally {
            $ErrorActionPreference = $previousErrorActionPreference
        }
    }
    else {
        & docker @composeArguments @Arguments
    }
    if ($LASTEXITCODE -ne 0) {
        if ($AllowFailure) {
            return $false
        }
        throw "Docker Compose failed with exit code $LASTEXITCODE."
    }

    return $true
}

function Invoke-WpCli {
    param([hashtable]$Environment, [string[]]$Arguments)

    [void](Invoke-Compose -Environment $Environment -Arguments (@('run', '--rm', 'wpcli') + $Arguments))
}

function Test-WpCommand {
    param([hashtable]$Environment, [string[]]$Arguments)

    return Invoke-Compose -Environment $Environment -Arguments (@('run', '--rm', 'wpcli') + $Arguments) -AllowFailure -Quiet
}

function Start-Environment {
    param([hashtable]$Environment)

    [void](Invoke-Compose -Environment $Environment -Arguments @('up', '-d', '--wait'))

    if (-not (Test-WpCommand -Environment $Environment -Arguments @('core', 'is-installed'))) {
        if ($Mode -eq 'subdomain') {
            Invoke-WpCli -Environment $Environment -Arguments @('core', 'multisite-install', "--url=$($Environment.Url)", '--subdomains', '--title=Penn OneTrust Local', '--admin_user=admin', '--admin_password=local-password', '--admin_email=admin@example.test', '--skip-email')
        }
        else {
            Invoke-WpCli -Environment $Environment -Arguments @('core', 'install', "--url=$($Environment.Url)", '--title=Penn OneTrust Local', '--admin_user=admin', '--admin_password=local-password', '--admin_email=admin@example.test', '--skip-email')
        }
    }

    if ($Mode -eq 'subdirectory' -and -not (Test-WpCommand -Environment $Environment -Arguments @('core', 'is-installed', '--network'))) {
        Invoke-WpCli -Environment $Environment -Arguments @('core', 'multisite-convert', '--title=Penn OneTrust Local', '--base=/')
        [void](Invoke-Compose -Environment $Environment -Arguments @('restart', 'wordpress', 'nginx'))
    }

    $activationArguments = @('plugin', 'is-active', 'penn-onetrust')
    if ($Environment.Network) {
        $activationArguments += '--network'
    }
    if (-not (Test-WpCommand -Environment $Environment -Arguments $activationArguments)) {
        $activationArguments[1] = 'activate'
        Invoke-WpCli -Environment $Environment -Arguments $activationArguments
    }

    Write-Host "Ready: $($Environment.Url)/wp-admin/" -ForegroundColor Green
    Write-Host 'Local administrator: admin / local-password' -ForegroundColor Yellow
}

$environment = Get-Environment

switch ($Action) {
    'start' { Start-Environment -Environment $environment }
    'stop' { [void](Invoke-Compose -Environment $environment -Arguments @('--profile', 'tools', 'down', '-v', '--remove-orphans')) }
    'status' { [void](Invoke-Compose -Environment $environment -Arguments @('ps')) }
    'logs' { [void](Invoke-Compose -Environment $environment -Arguments @('logs', '-f', 'wordpress', 'nginx')) }
    'wpcli' {
        if ($WpArgs.Count -eq 0) {
            throw "Specify a WP-CLI command with -WpArgs, for example: -WpArgs @('plugin', 'list')"
        }
        Invoke-WpCli -Environment $environment -Arguments $WpArgs
    }
    'test' {
        $testArguments = @('-NoProfile', '-ExecutionPolicy', 'Bypass', '-File', (Join-Path $RepositoryRoot 'tests/run-tests.ps1'), '-Mode', $TestMode)
        if ($KeepEnvironment) {
            $testArguments += '-KeepEnvironment'
        }
        & powershell @testArguments
        if ($LASTEXITCODE -ne 0) {
            throw "Test runner failed with exit code $LASTEXITCODE."
        }
    }
}