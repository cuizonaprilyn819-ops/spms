param(
    [ValidateRange(1024, 65535)]
    [int]$Port = 8891,
    [string]$PhpPath,
    [switch]$NoMovWorker,
    [switch]$MovWorkerOnly
)

$ErrorActionPreference = 'Stop'
$repoPath = Split-Path $PSScriptRoot -Parent
$environmentPath = Join-Path $repoPath '.env'
if (-not (Test-Path -LiteralPath $environmentPath)) {
    throw 'Configure the local database in .env before starting SPMS.'
}

# Read only enough configuration to recognize this workstation's local runtime.
# Never execute .env content or print its credentials.
$connectionSettings = @{}
foreach ($line in Get-Content -LiteralPath $environmentPath) {
    if ($line -match '^\s*(DB_CONNECTION|DB_HOST|DB_PORT)\s*=\s*(.*?)\s*$') {
        $connectionSettings[$Matches[1]] = $Matches[2].Trim('"').Trim("'")
    }
}
foreach ($name in @('DB_CONNECTION', 'DB_HOST', 'DB_PORT')) {
    $runtimeValue = [Environment]::GetEnvironmentVariable($name)
    if ($null -ne $runtimeValue) { $connectionSettings[$name] = $runtimeValue }
}

$phpCandidates = if ($PhpPath) { @($PhpPath) } else {
    $workspaceRuntimes = Get-ChildItem -LiteralPath (Join-Path $repoPath 'tmp') -Directory -Filter 'php-*' -ErrorAction SilentlyContinue |
        Where-Object { $_.Name -match '^php-\d+\.\d+\.\d+$' } |
        Sort-Object { [version] $_.Name.Substring(4) } -Descending |
        ForEach-Object { Join-Path $_.FullName 'php.exe' }
    @((Get-Command php.exe -All -ErrorAction SilentlyContinue | Select-Object -ExpandProperty Source)) +
        @($workspaceRuntimes) + @('C:\xampp\php\php.exe')
}
$phpExecutable = $null
$driverOptions = @()
$needsPgsql = $connectionSettings['DB_CONNECTION'] -eq 'pgsql'
function Test-SpmsPhpRuntime {
    param([string]$Executable, [bool]$NeedsPgsql, [switch]$LoadPgsql)
    # Windows PowerShell treats native stderr as an error record. A broken
    # candidate must be rejected without preventing the next runtime probe.
    $ErrorActionPreference = 'Continue'
    $probeOptions = @()
    if ($LoadPgsql) { $probeOptions = @('-d', 'extension=pdo_pgsql') }
    $probe = 'exit(PHP_VERSION_ID >= 80200 && (! $argv[1] || extension_loaded(''pdo_pgsql'')) ? 0 : 1);'
    $null = & $Executable @probeOptions -r $probe ([int]$NeedsPgsql) 2>&1
    return $LASTEXITCODE -eq 0
}
foreach ($candidate in ($phpCandidates | Select-Object -Unique)) {
    if (-not (Test-Path -LiteralPath $candidate -PathType Leaf)) { continue }
    # Probe the actual PHP process. A failed extension load is only a warning,
    # so checking the process exit code alone is not enough.
    if (Test-SpmsPhpRuntime -Executable $candidate -NeedsPgsql $needsPgsql) {
        $phpExecutable = $candidate
        break
    }
    if ($needsPgsql) {
        if (Test-SpmsPhpRuntime -Executable $candidate -NeedsPgsql $true -LoadPgsql) {
            $phpExecutable = $candidate
            $driverOptions = @('-d', 'extension=pdo_pgsql')
            break
        }
    }
}
if (-not $phpExecutable) {
    throw 'No compatible PHP runtime found. Use PHP 8.2+ with pdo_pgsql installed, for example: .\serve.ps1 -PhpPath C:\xampp\php\php.exe'
}
$phpOptions = @('-d', 'upload_max_filesize=20M', '-d', 'post_max_size=40M', '-d', 'max_input_vars=30000', '-d', 'memory_limit=512M', '-d', 'max_execution_time=300')
$phpOptions += $driverOptions
function Test-SpmsWebp {
    param([switch]$LoadGd)
    $ErrorActionPreference = 'Continue'
    $options = @($driverOptions)
    if ($LoadGd) { $options += @('-d', 'extension=gd') }
    $null = & $phpExecutable @options -r 'exit(function_exists(''imagewebp'') ? 0 : 1);' 2>&1
    return $LASTEXITCODE -eq 0
}
if (-not (Test-SpmsWebp)) {
    if (Test-SpmsWebp -LoadGd) { $phpOptions += @('-d', 'extension=gd') }
    else { Write-Warning 'PHP GD/WebP is unavailable. MOV originals remain available; enable GD for smaller previews.' }
}
# Keep compiled PHP code between local web requests. Always check timestamps
# so a saved edit is picked up without restarting the development server.
$webOptions = @($phpOptions)
function Test-SpmsOpcache {
    param([string[]]$Options)
    $ErrorActionPreference = 'Continue'
    $null = & $phpExecutable @Options -r 'exit(function_exists(''opcache_get_status'') && opcache_get_status(false) ? 0 : 1);' 2>&1
    return $LASTEXITCODE -eq 0
}
$cacheOptions = @('-d', 'opcache.enable_cli=1', '-d', 'opcache.enable=1', '-d', 'opcache.validate_timestamps=1', '-d', 'opcache.revalidate_freq=0')
if (Test-SpmsOpcache -Options $cacheOptions) {
    $webOptions += $cacheOptions
} elseif (Test-SpmsOpcache -Options (@('-d', 'zend_extension=opcache') + $cacheOptions)) {
    $webOptions += @('-d', 'zend_extension=opcache') + $cacheOptions
}
Write-Host "PHP runtime: $phpExecutable"

$runtimePath = Join-Path $env:LOCALAPPDATA 'SPMS'
$pgData = Join-Path $runtimePath 'data-postgresql17'
$pgCtl = Join-Path $runtimePath 'postgresql17/pgsql/bin/pg_ctl.exe'
if ($connectionSettings['DB_CONNECTION'] -eq 'pgsql' -and
    $connectionSettings['DB_HOST'] -eq '127.0.0.1' -and
    $connectionSettings['DB_PORT'] -eq '55437' -and
    (Test-Path -LiteralPath (Join-Path $pgData 'PG_VERSION')) -and
    (Test-Path -LiteralPath $pgCtl)) {
    & $pgCtl -D $pgData status *> $null
    if ($LASTEXITCODE -ne 0) {
        & $pgCtl -D $pgData -l (Join-Path $runtimePath 'postgresql.log') start -w -t 20
        if ($LASTEXITCODE -ne 0) {
            throw 'Local PostgreSQL could not start. See the SPMS PostgreSQL log.'
        }
    }
}

$env:APP_ENV = 'local'
$env:APP_URL = "http://127.0.0.1:$Port"
$portProbe = [System.Net.Sockets.TcpListener]::new([System.Net.IPAddress]::Loopback, $Port)
try {
    $portProbe.ExclusiveAddressUse = $true
    $portProbe.Start()
} catch [System.Net.Sockets.SocketException] {
    if ($_.Exception.SocketErrorCode -eq [System.Net.Sockets.SocketError]::AddressAlreadyInUse) {
        $runningPage = $null
        try {
            $runningPage = Invoke-WebRequest -UseBasicParsing -Uri "http://127.0.0.1:$Port/login" -TimeoutSec 5 -MaximumRedirection 0
        } catch {
            # An occupied port may belong to another application or an unresponsive server.
        }
        if ($runningPage.StatusCode -eq 200 -and $runningPage.Content -match '<title>SLSU SPMS</title>' -and $runningPage.Content -match '/images/logoslsu\.png') {
            Write-Host "SPMS is already running at http://127.0.0.1:$Port."
            return
        }
        throw "Port $Port is already in use. Stop the existing local server before restarting SPMS, or choose another port with -Port."
    }
    throw
} finally {
    $portProbe.Stop()
}
# Warm the Blade paths used by Laravel's view finder before the first click.
Write-Host 'Preparing SPMS page templates...'
& $phpExecutable @webOptions (Join-Path $PSScriptRoot 'warm-views.php')
if ($LASTEXITCODE -ne 0) {
    Write-Warning 'Could not prepare all templates. Laravel will compile them on request.'
}
$publicPath = Join-Path $repoPath 'public'
$routerPath = Join-Path $repoPath 'scripts/local-router.php'
$movWorker = $null
$serverProcess = $null
$relayProcess = $null
$logDirectory = Join-Path $repoPath 'storage/logs'
$artisanPath = '"' + (Join-Path $repoPath 'artisan') + '"'
$queues = if ($MovWorkerOnly) { 'mov-processing' } else { 'mov-processing,target-assistance' }
$workerArgs = @($phpOptions) + @('-d', 'max_execution_time=0', $artisanPath, 'queue:work', 'mov-processing', "--queue=$queues", '--sleep=2', '--tries=1', '--timeout=600', '--memory=384')
function Start-SpmsMovWorker {
    $process = Start-Process -FilePath $phpExecutable -ArgumentList $workerArgs -WorkingDirectory $repoPath -WindowStyle Hidden -RedirectStandardOutput (Join-Path $logDirectory "mov-worker-$Port.log") -RedirectStandardError (Join-Path $logDirectory "mov-worker-$Port-error.log") -PassThru
    Write-Host "Background worker started for $queues (PID $($process.Id))."
    return $process
}
Push-Location $publicPath
try {
    $backendPort = $Port
    $python = Get-Command python.exe -ErrorAction SilentlyContinue
    if ($python -and $python.Source -notlike '*\Microsoft\WindowsApps\*') {
        $listener = [System.Net.Sockets.TcpListener]::new([System.Net.IPAddress]::Loopback, 0)
        try {
            $listener.Start()
            $backendPort = $listener.LocalEndpoint.Port
        } finally {
            $listener.Stop()
        }
        $relayPath = '"' + (Join-Path $PSScriptRoot 'local-http-relay.py') + '"'
        $relayArgs = @($relayPath, $Port, $backendPort)
        $relayProcess = Start-Process -FilePath $python.Source -ArgumentList $relayArgs -WorkingDirectory $repoPath -WindowStyle Hidden -RedirectStandardError (Join-Path $logDirectory "local-relay-$Port-error.log") -PassThru
        if ($relayProcess.WaitForExit(500)) { throw "Local HTTP relay could not start. Check storage/logs/local-relay-$Port-error.log." }
    }

    $serverArgs = @($webOptions) + @('-S', "127.0.0.1:$backendPort", '-t', ('"' + $publicPath + '"'), ('"' + $routerPath + '"'))
    $serverProcess = Start-Process -FilePath $phpExecutable -ArgumentList $serverArgs -WorkingDirectory $publicPath -WindowStyle Hidden -RedirectStandardOutput (Join-Path $logDirectory "local-server-$Port.log") -RedirectStandardError (Join-Path $logDirectory "local-server-$Port-error.log") -PassThru
    if ($serverProcess.WaitForExit(500)) { throw "Local server could not start. Check storage/logs/local-server-$Port-error.log." }
    Write-Host "SPMS: http://127.0.0.1:$Port (server PID $($serverProcess.Id)). Keep this terminal open; Ctrl+C stops the server and worker."
    if (-not $NoMovWorker) {
        $movWorker = Start-SpmsMovWorker
    }
    $nextWorkerStart = Get-Date
    $restartDelay = 2
    while (-not $serverProcess.WaitForExit(2000)) {
        if ($relayProcess -and $relayProcess.HasExited) { throw "Local HTTP relay stopped. Check storage/logs/local-relay-$Port-error.log." }
        if ($NoMovWorker) { continue }
        if ($movWorker) { $movWorker.Refresh() }
        if ($movWorker -and -not $movWorker.HasExited) {
            if (((Get-Date) - $movWorker.StartTime).TotalSeconds -ge 60) { $restartDelay = 2 }
            continue
        }
        if ($movWorker) {
            Write-Warning "MOV worker stopped. Restarting in $restartDelay seconds; check storage/logs/mov-worker-$Port-error.log if this repeats."
            $movWorker.Dispose()
            $movWorker = $null
            $nextWorkerStart = (Get-Date).AddSeconds($restartDelay)
            $restartDelay = [Math]::Min(30, $restartDelay * 2)
        }
        if ((Get-Date) -ge $nextWorkerStart) {
            try { $movWorker = Start-SpmsMovWorker }
            catch {
                Write-Warning 'MOV worker could not restart. Check its runtime and log files.'
                $nextWorkerStart = (Get-Date).AddSeconds(30)
            }
        }
    }
} finally {
    foreach ($child in @($movWorker, $serverProcess, $relayProcess)) {
        if ($child) {
            if (-not $child.HasExited) { Stop-Process -Id $child.Id -ErrorAction SilentlyContinue }
            $child.Dispose()
        }
    }
    Pop-Location
}
