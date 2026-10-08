[CmdletBinding()]
param(
    [ValidateSet('automated', 'single', 'subdirectory', 'subdomain', 'all', 'manual')]
    [string]$Mode = 'automated',
    [switch]$KeepEnvironment,
    [int]$SingleSitePort = 18081,
    [int]$SubdirectoryPort = 18080,
    [int]$SubdomainPort = 18082,
    [string]$ReportDirectory = ''
)

$ErrorActionPreference = 'Stop'
$PSNativeCommandUseErrorActionPreference = $false
$RepositoryRoot = Split-Path -Parent $PSScriptRoot
$DevelopmentDirectory = Join-Path $RepositoryRoot 'dev'
$DockerDirectory = Join-Path $DevelopmentDirectory 'docker'
$PluginHeaderPath = Join-Path $RepositoryRoot 'plugin/penn-onetrust.php'
$PluginVersionMatch = Select-String -Path $PluginHeaderPath -Pattern '^\s*\*\s*Version:\s*(?<version>\S+)' | Select-Object -First 1
$PluginVersion = if ($PluginVersionMatch) { $PluginVersionMatch.Matches[0].Groups['version'].Value } else { 'unknown' }
if ([string]::IsNullOrWhiteSpace($ReportDirectory)) {
    $ReportDirectory = Join-Path $PSScriptRoot 'reports'
}
$RunStartedAt = Get-Date
$ReportEntries = [System.Collections.Generic.List[object]]::new()
$script:RunFailed = $false

function Get-CheckName {
    param([string[]]$Command)

    $commandText = $Command -join ' '
    if ($commandText -match 'composer test') { return 'PHPUnit regression suite' }
    if ($commandText -match 'php -l') { return 'PHP syntax validation' }
    if ($commandText -match 'git .*diff --check') { return 'Git whitespace validation' }
    if ($commandText -match ' core install ') { return 'WordPress single-site installation' }
    if ($commandText -match ' multisite-install ') { return 'WordPress subdomain-network installation' }
    if ($commandText -match ' multisite-convert ') { return 'WordPress subdirectory-network conversion' }
    if ($commandText -match ' plugin activate ') { return 'Plugin activation' }
    if ($commandText -match ' plugin is-active ') { return 'Plugin activation assertion' }
    if ($commandText -match ' site create ') { return 'Child-site provisioning' }
    if ($commandText -match ' restart ') { return 'Web-service restart' }
    if ($commandText -match ' up -d --wait') { return 'Docker environment readiness' }
    if ($commandText -match ' down -v ') { return 'Docker environment cleanup' }
    if ($commandText -match '^curl\.exe ') { return 'HTTP route assertion' }
    return $commandText
}

function Add-ReportEntry {
    param(
        [string]$Check,
        [string]$Status,
        [datetime]$StartedAt,
        [datetime]$FinishedAt,
        [string]$Command,
        [string]$Result,
        [string]$Output
    )

    $ReportEntries.Add([PSCustomObject]@{
        Check = $Check
        Status = $Status
        StartedAt = $StartedAt.ToString('o')
        FinishedAt = $FinishedAt.ToString('o')
        DurationSeconds = [Math]::Round(($FinishedAt - $StartedAt).TotalSeconds, 2)
        Command = $Command
        Result = $Result
        Output = $Output
    })
}

function Get-PHPUnitTestSteps {
    param(
        [string]$Output,
        [string]$Status,
        [datetime]$StartedAt,
        [datetime]$FinishedAt
    )

    $steps = [System.Collections.Generic.List[object]]::new()
    $currentSuite = ''
    foreach ($line in ($Output -split "`r?`n")) {
        if ($line -match '^(?<suite>.+) \(PennOnetrust\\Tests\\.+\)$') {
            $currentSuite = $Matches.suite.Trim()
            continue
        }

        if ($currentSuite -and $line -match '^\s+\S+\s+(?<test>[A-Z].+)$') {
            $steps.Add([PSCustomObject]@{
                Check = "PHPUnit: $currentSuite - $($Matches.test.Trim())"
                Status = $Status
                StartedAt = $StartedAt.ToString('o')
                FinishedAt = $FinishedAt.ToString('o')
                DurationSeconds = [Math]::Round(($FinishedAt - $StartedAt).TotalSeconds, 2)
                Command = 'composer test -- --testdox'
                Result = if ($Status -eq 'PASS') { 'Test passed' } else { 'Test did not pass' }
                Output = $Matches.test.Trim()
            })
        }
    }

    return $steps
}

function Invoke-CommandChecked {
    param(
        [string[]]$Command,
        [string]$Check = (Get-CheckName -Command $Command)
    )

    $startedAt = Get-Date
    Write-Host "`n[RUN] $Check" -ForegroundColor Cyan
    Write-Host "> $($Command -join ' ')"
    $previousErrorActionPreference = $ErrorActionPreference
    $ErrorActionPreference = 'Continue'
    try {
        $commandArguments = $Command[1..($Command.Count - 1)]
        $output = & $Command[0] @commandArguments 2>&1
        $exitCode = $LASTEXITCODE
    }
    finally {
        $ErrorActionPreference = $previousErrorActionPreference
    }
    $output | ForEach-Object { Write-Host $_ }
    $finishedAt = Get-Date
    $outputText = ($output | ForEach-Object { $_.ToString() }) -join [Environment]::NewLine
    $result = "Exit code $exitCode"

    if ($outputText -match 'OK \((?<tests>\d+) tests, (?<assertions>\d+) assertions\)') {
        $result = "$($Matches.tests) tests and $($Matches.assertions) assertions passed"
    }

    $status = if ($exitCode -eq 0) { 'PASS' } else { 'FAIL' }
    Add-ReportEntry -Check $Check -Status $status -StartedAt $startedAt -FinishedAt $finishedAt -Command ($Command -join ' ') -Result $result -Output $outputText
    if ($Check -eq 'PHPUnit regression suite') {
        foreach ($step in (Get-PHPUnitTestSteps -Output $outputText -Status $status -StartedAt $startedAt -FinishedAt $finishedAt)) {
            $ReportEntries.Add($step)
        }
    }
    Write-Host "[$status] $Check - $result" -ForegroundColor $(if ($status -eq 'PASS') { 'Green' } else { 'Red' })

    if ($exitCode -ne 0) {
        throw "$Check failed with exit code $exitCode."
    }
}

function Write-TestReport {
    param([bool]$Failed)

    $finishedAt = Get-Date
    New-Item -ItemType Directory -Force -Path $ReportDirectory | Out-Null
    $timestamp = $RunStartedAt.ToString('yyyyMMdd-HHmmss')
    $jsonReportPath = Join-Path $ReportDirectory "test-report-$timestamp.json"
    $overallStatus = if ($Failed) { 'FAIL' } else { 'PASS' }
    [PSCustomObject]@{
        ReportName = 'Penn OneTrust Plugin Test Report'
        PluginVersion = $PluginVersion
        StartedAt = $RunStartedAt.ToString('o')
        FinishedAt = $finishedAt.ToString('o')
        OverallStatus = $overallStatus
        Checks = $ReportEntries
    } | ConvertTo-Json -Depth 5 | Set-Content -Path $jsonReportPath -Encoding utf8

    Write-Host "`nDetailed JSON report: $jsonReportPath" -ForegroundColor Yellow
    Write-Host "Overall status: $overallStatus" -ForegroundColor $(if ($Failed) { 'Red' } else { 'Green' })
}

function Invoke-Compose {
    param([string[]]$Arguments)

    Invoke-CommandChecked -Command (@('docker', 'compose') + $Arguments)
}

function Invoke-HttpCheck {
    param([string]$Url)

    Invoke-CommandChecked -Check "HTTP route assertion: $Url" -Command @('curl.exe', '--fail', '--location', '--silent', '--show-error', '--output', 'NUL', $Url)
}

function Invoke-AutomatedChecks {
    Invoke-CommandChecked -Check 'Composer dependency installation' -Command @('docker', 'run', '--rm', '-v', "${RepositoryRoot}:/workspace", '-w', '/workspace/dev', 'composer:2', 'composer', 'install', '--no-interaction', '--no-progress')
    Invoke-CommandChecked -Check 'PHPUnit regression suite' -Command @('docker', 'run', '--rm', '-v', "${RepositoryRoot}:/workspace", '-w', '/workspace/dev', 'composer:2', 'composer', 'test', '--', '--testdox')
    Invoke-CommandChecked -Check 'PHP syntax validation' -Command @('docker', 'run', '--rm', '-v', "${RepositoryRoot}:/workspace", '-w', '/workspace', 'php:8.3-cli', 'sh', '-lc', 'php -l plugin/penn-onetrust.php && php -l plugin/includes/admin.php && php -l plugin/includes/network-admin.php && find plugin/includes/embed -name \*.php -print0 | xargs -0 -n1 php -l')
    Invoke-CommandChecked -Check 'Git whitespace validation' -Command @('git', '-c', 'core.whitespace=cr-at-eol', 'diff', '--check')
}

function Invoke-SingleSiteSmokeTest {
    $compose = @('-p', 'penn-onetrust-test-single', '-f', (Join-Path $DockerDirectory 'docker-compose.yml'), '-f', (Join-Path $DockerDirectory 'docker-compose.single-site.yml'))
    $env:PENN_ONETRUST_SINGLE_PORT = $SingleSitePort
    Invoke-Compose ($compose + @('down', '-v', '--remove-orphans'))
    try {
        Invoke-Compose ($compose + @('up', '-d', '--wait'))
        Invoke-Compose ($compose + @('run', '--rm', 'wpcli', 'core', 'install', "--url=http://localhost:$SingleSitePort", '--title=Penn OneTrust Single Site', '--admin_user=admin', '--admin_password=local-password', '--admin_email=admin@example.test', '--skip-email'))
        Invoke-Compose ($compose + @('run', '--rm', 'wpcli', 'plugin', 'activate', 'penn-onetrust'))
        Invoke-Compose ($compose + @('run', '--rm', 'wpcli', 'plugin', 'is-active', 'penn-onetrust'))
        Invoke-HttpCheck "http://localhost:$SingleSitePort"
    }
    finally {
        if (-not $KeepEnvironment) {
            Invoke-Compose ($compose + @('down', '-v', '--remove-orphans'))
        }
        Remove-Item Env:PENN_ONETRUST_SINGLE_PORT -ErrorAction SilentlyContinue
    }
}

function Invoke-SubdirectorySmokeTest {
    $compose = @('-p', 'penn-onetrust-test-subdirectory', '-f', (Join-Path $DockerDirectory 'docker-compose.yml'))
    $env:PENN_ONETRUST_SUBDIRECTORY_PORT = $SubdirectoryPort
    Invoke-Compose ($compose + @('down', '-v', '--remove-orphans'))
    try {
        Invoke-Compose ($compose + @('up', '-d', '--wait'))
        Invoke-Compose ($compose + @('run', '--rm', 'wpcli', 'core', 'install', "--url=http://localhost:$SubdirectoryPort", '--title=Penn OneTrust Subdirectory Network', '--admin_user=admin', '--admin_password=local-password', '--admin_email=admin@example.test', '--skip-email'))
        Invoke-Compose ($compose + @('run', '--rm', 'wpcli', 'core', 'multisite-convert', '--title=Penn OneTrust Subdirectory Network', '--base=/'))
        Invoke-Compose ($compose + @('restart', 'wordpress', 'nginx'))
        Invoke-Compose ($compose + @('run', '--rm', 'wpcli', 'plugin', 'activate', 'penn-onetrust', '--network'))
        Invoke-Compose ($compose + @('run', '--rm', 'wpcli', 'site', 'create', '--slug=video-lab', '--title=Video Lab'))
        Invoke-Compose ($compose + @('run', '--rm', 'wpcli', 'plugin', 'is-active', 'penn-onetrust', '--network'))
        Invoke-HttpCheck "http://localhost:$SubdirectoryPort"
        Invoke-HttpCheck "http://localhost:$SubdirectoryPort/video-lab/"
    }
    finally {
        if (-not $KeepEnvironment) {
            Invoke-Compose ($compose + @('down', '-v', '--remove-orphans'))
        }
        Remove-Item Env:PENN_ONETRUST_SUBDIRECTORY_PORT -ErrorAction SilentlyContinue
    }
}

function Invoke-SubdomainSmokeTest {
    $compose = @('-p', 'penn-onetrust-test-subdomain', '-f', (Join-Path $DockerDirectory 'docker-compose.yml'), '-f', (Join-Path $DockerDirectory 'docker-compose.subdomain.yml'))
    $env:PENN_ONETRUST_SUBDOMAIN_PORT = $SubdomainPort
    Invoke-Compose ($compose + @('down', '-v', '--remove-orphans'))
    try {
        Invoke-Compose ($compose + @('up', '-d', '--wait'))
        Invoke-Compose ($compose + @('run', '--rm', 'wpcli', 'core', 'multisite-install', "--url=http://penn-onetrust.lvh.me:$SubdomainPort", '--subdomains', '--title=Penn OneTrust Subdomain Network', '--admin_user=admin', '--admin_password=local-password', '--admin_email=admin@example.test', '--skip-email'))
        Invoke-Compose ($compose + @('run', '--rm', 'wpcli', 'plugin', 'activate', 'penn-onetrust', '--network'))
        Invoke-Compose ($compose + @('run', '--rm', 'wpcli', 'site', 'create', '--slug=video-lab', '--title=Video Lab'))
        Invoke-Compose ($compose + @('run', '--rm', 'wpcli', 'plugin', 'is-active', 'penn-onetrust', '--network'))
        Invoke-HttpCheck "http://penn-onetrust.lvh.me:$SubdomainPort"
        Invoke-HttpCheck "http://video-lab.penn-onetrust.lvh.me:$SubdomainPort"
    }
    finally {
        if (-not $KeepEnvironment) {
            Invoke-Compose ($compose + @('down', '-v', '--remove-orphans'))
        }
        Remove-Item Env:PENN_ONETRUST_SUBDOMAIN_PORT -ErrorAction SilentlyContinue
    }
}

Push-Location $RepositoryRoot
try {
    if ($Mode -eq 'manual') {
        Write-Host 'Run the browser and deployment gates in tests/MANUAL_TESTS.md.'
        $now = Get-Date
        Add-ReportEntry -Check 'Manual test guidance' -Status 'PASS' -StartedAt $now -FinishedAt $now -Command 'Open tests/MANUAL_TESTS.md' -Result 'Manual checklist location displayed' -Output 'Run the browser and deployment gates in tests/MANUAL_TESTS.md.'
        exit 0
    }
    Invoke-AutomatedChecks
    if ($Mode -in @('single', 'all')) { Invoke-SingleSiteSmokeTest }
    if ($Mode -in @('subdirectory', 'all')) { Invoke-SubdirectorySmokeTest }
    if ($Mode -in @('subdomain', 'all')) { Invoke-SubdomainSmokeTest }
}
catch {
    $script:RunFailed = $true
    throw
}
finally {
    Write-TestReport -Failed $script:RunFailed
    Pop-Location
}