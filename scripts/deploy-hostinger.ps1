param(
    [switch]$Full,
    [switch]$IncludeVendor,
    [switch]$ApplyTickFix,
    [switch]$SkipBuild
)

$ErrorActionPreference = 'Stop'

$ProjectRoot = Split-Path -Parent $PSScriptRoot
$ConfigPath = Join-Path $ProjectRoot 'deploy.config.ps1'
$ExampleConfigPath = Join-Path $PSScriptRoot 'deploy.config.example.ps1'
$EnvProductionPath = Join-Path $ProjectRoot '.env.production'
$LastCommitFile = Join-Path $ProjectRoot '.deploy.last_commit'
$TempStage = Join-Path $ProjectRoot '.deploy_tmp'
$ZipPath = Join-Path $ProjectRoot '.deploy_tmp_pkg.zip'

function Assert-CommandAvailable {
    param([string]$Name)
    if (-not (Get-Command $Name -ErrorAction SilentlyContinue)) {
        throw "Required command '$Name' was not found in PATH."
    }
}

function Assert-PaperTradingSafety {
    param([string]$EnvFile)
    if (-not (Test-Path $EnvFile)) {
        throw "Missing .env.production at $EnvFile"
    }

    $lines = Get-Content $EnvFile
    $paperOnly = ($lines | Where-Object { $_ -match '^TRADING_PAPER_ONLY=' } | Select-Object -Last 1)
    $realEnabled = ($lines | Where-Object { $_ -match '^TRADING_REAL_ENABLED=' } | Select-Object -Last 1)

    if ($paperOnly -ne 'TRADING_PAPER_ONLY=true') {
        throw "SAFETY ABORT: .env.production must keep TRADING_PAPER_ONLY=true."
    }
    if ($realEnabled -ne 'TRADING_REAL_ENABLED=false') {
        throw "SAFETY ABORT: .env.production must keep TRADING_REAL_ENABLED=false."
    }
}

function Ensure-ConfigFile {
    if (-not (Test-Path $ConfigPath)) {
        Copy-Item $ExampleConfigPath $ConfigPath -Force
        Write-Host ""
        Write-Host "[SETUP REQUIRED] Created deploy.config.ps1 from template:" -ForegroundColor Yellow
        Write-Host "  $ConfigPath" -ForegroundColor Cyan
        Write-Host ""
        Write-Host "Open deploy.config.ps1 once, choose Mode ('ssh' or 'ftps'), paste your" -ForegroundColor Yellow
        Write-Host "Hostinger SSH IP (or FTP credentials from hPanel), save, and run again." -ForegroundColor Yellow
        Start-Process notepad.exe $ConfigPath
        exit 1
    }

    $cfg = & $ConfigPath
    if ($cfg.Mode -eq 'ssh' -and ($cfg.SshHost -like 'YOUR_*' -or [string]::IsNullOrWhiteSpace($cfg.SshHost))) {
        throw "Update SshHost in deploy.config.ps1 (from Hostinger hPanel -> Advanced -> SSH Access) or switch Mode to 'ftps'."
    }
    if ($cfg.Mode -eq 'ftps' -and ($cfg.FtpHost -like 'YOUR_*' -or $cfg.FtpPassword -like 'YOUR_*')) {
        throw "Update FtpHost, FtpUser, and FtpPassword in deploy.config.ps1 (from Hostinger hPanel -> Files -> FTP Accounts)."
    }

    return $cfg
}

function Invoke-ViteBuildIfNeeded {
    if ($SkipBuild) {
        Write-Host "[1/5] Skipping Vite build (-SkipBuild)." -ForegroundColor DarkGray
        return
    }

    if (-not (Test-Path (Join-Path $ProjectRoot 'node_modules'))) {
        Write-Host "[1/5] Installing npm dependencies..." -ForegroundColor Cyan
        & npm.cmd install
        if ($LASTEXITCODE -ne 0) {
            throw "npm install failed."
        }
    }

    Write-Host "[1/5] Building frontend assets (npm run build)..." -ForegroundColor Cyan
    & npm.cmd run build
    if ($LASTEXITCODE -ne 0) {
        throw "npm run build failed."
    }
}

function New-CleanStage {
    param([bool]$WithVendor)

    if (Test-Path $TempStage) {
        Remove-Item $TempStage -Recurse -Force
    }
    if (Test-Path $ZipPath) {
        Remove-Item $ZipPath -Force
    }

    New-Item -ItemType Directory -Path $TempStage -Force | Out-Null

    $dirs = @('app', 'config', 'public', 'resources', 'routes')
    if ($WithVendor -or $Full) {
        $dirs += 'vendor'
    }

    foreach ($dir in $dirs) {
        $src = Join-Path $ProjectRoot $dir
        if (Test-Path $src) {
            & robocopy $src (Join-Path $TempStage $dir) /E /NFL /NDL /NJH /NJS /NC /NS | Out-Null
            if ($LASTEXITCODE -ge 8) {
                throw "robocopy failed for directory $dir with exit code $LASTEXITCODE."
            }
        }
    }

    foreach ($sub in @('factories', 'migrations', 'seeders')) {
        $src = Join-Path (Join-Path $ProjectRoot 'database') $sub
        if (Test-Path $src) {
            & robocopy $src (Join-Path $TempStage "database\$sub") /E /NFL /NDL /NJH /NJS /NC /NS | Out-Null
            if ($LASTEXITCODE -ge 8) {
                throw "robocopy failed for database\$sub with exit code $LASTEXITCODE."
            }
        }
    }

    & robocopy (Join-Path $ProjectRoot 'bootstrap') (Join-Path $TempStage 'bootstrap') /E /XF 'config.php' 'routes-*.php' 'events.php' /NFL /NDL /NJH /NJS /NC /NS | Out-Null
    if ($LASTEXITCODE -ge 8) {
        throw "robocopy failed for bootstrap with exit code $LASTEXITCODE."
    }

    foreach ($sd in @(
        'storage\app\private',
        'storage\app\public',
        'storage\framework\cache\data',
        'storage\framework\sessions',
        'storage\framework\testing',
        'storage\framework\views',
        'storage\logs'
    )) {
        $targetDir = Join-Path $TempStage $sd
        New-Item -ItemType Directory -Path $targetDir -Force | Out-Null
        $gi = Join-Path (Join-Path $ProjectRoot $sd) '.gitignore'
        if (Test-Path $gi) {
            Copy-Item $gi (Join-Path $targetDir '.gitignore') -Force
        }
    }

    foreach ($rootFile in @('.htaccess', 'artisan', 'composer.json', 'composer.lock', 'package.json', 'vite.config.js')) {
        $srcFile = Join-Path $ProjectRoot $rootFile
        if (Test-Path $srcFile) {
            Copy-Item $srcFile (Join-Path $TempStage $rootFile) -Force
        }
    }

    # Always reflect latest .env.production -> .env on server
    Copy-Item $EnvProductionPath (Join-Path $TempStage '.env') -Force
}

function Deploy-ViaSsh {
    param([hashtable]$Cfg)

    Assert-CommandAvailable 'scp.exe'
    Assert-CommandAvailable 'ssh.exe'
    $tarExe = "$env:SystemRoot\System32\tar.exe"
    if (-not (Test-Path $tarExe)) {
        throw "tar.exe not found at $tarExe"
    }

    Write-Host "[2/5] Staging production files and .env..." -ForegroundColor Cyan
    New-CleanStage -WithVendor:($IncludeVendor -or $Full)

    Write-Host "[3/5] Packing POSIX-compatible deploy archive..." -ForegroundColor Cyan
    & $tarExe -a -c -f $ZipPath -C $TempStage .
    if ($LASTEXITCODE -ne 0) {
        throw "Failed to create archive $ZipPath."
    }

    $sizeMb = [math]::Round(((Get-Item $ZipPath).Length / 1MB), 2)
    Write-Host "      Archive ready ($sizeMb MB)." -ForegroundColor DarkGray

    $remoteZip = "$($Cfg.RemotePath.TrimEnd('/'))/.deploy_tmp_pkg.zip"
    $remoteTarget = "$($Cfg.SshUser)@$($Cfg.SshHost):$remoteZip"
    $sshOpts = @('-o', 'StrictHostKeyChecking=accept-new')
    if (-not [string]::IsNullOrWhiteSpace($Cfg.SshKeyPath) -and (Test-Path $Cfg.SshKeyPath)) {
        $sshOpts += @('-i', $Cfg.SshKeyPath)
    }

    Write-Host "[4/5] Uploading and extracting on Hostinger via SSH..." -ForegroundColor Cyan
    & scp.exe @sshOpts -P $Cfg.SshPort $ZipPath $remoteTarget
    if ($LASTEXITCODE -ne 0) {
        throw "scp upload failed. Verify SSH Access & SSH key/password in Hostinger hPanel."
    }

    $phpBin = if ([string]::IsNullOrWhiteSpace($Cfg.RemotePhpBin)) { '/opt/alt/php84/usr/bin/php' } else { $Cfg.RemotePhpBin }
    $remoteCmd = "cd $($Cfg.RemotePath) && unzip -oq .deploy_tmp_pkg.zip -d $($Cfg.RemotePath) && rm -f .deploy_tmp_pkg.zip && $phpBin artisan optimize:clear"
    if ($ApplyTickFix) {
        $remoteCmd += " && $phpBin artisan migrate --force --path=database/migrations/2026_12_18_000003_add_tick_history_to_instruments.php"
        $remoteCmd += " && $phpBin artisan trading:verify-ticks --apply && $phpBin artisan trading:verify-ticks && $phpBin artisan queue:restart"
    }
    & ssh.exe @sshOpts -p $Cfg.SshPort "$($Cfg.SshUser)@$($Cfg.SshHost)" $remoteCmd
    if ($LASTEXITCODE -ne 0) {
        throw "Remote extraction or artisan optimize:clear failed."
    }
}

function Get-FtpsUploadFiles {
    $allowedPrefixes = @('app/', 'bootstrap/', 'config/', 'database/factories/', 'database/migrations/', 'database/seeders/', 'public/', 'resources/', 'routes/')
    $allowedRootFiles = @('.htaccess', 'artisan', 'composer.json', 'composer.lock', 'package.json', 'vite.config.js')
    $files = New-Object System.Collections.Generic.HashSet[string] ([System.StringComparer]::OrdinalIgnoreCase)

    if (-not $Full -and (Get-Command 'git.exe' -ErrorAction SilentlyContinue) -and (Test-Path $LastCommitFile)) {
        $lastCommit = (Get-Content $LastCommitFile -Raw).Trim()
        if ($lastCommit) {
            $changed = & git.exe -C $ProjectRoot diff --name-only $lastCommit HEAD 2>$null
            $dirty = & git.exe -C $ProjectRoot status --porcelain 2>$null | ForEach-Object {
                if ($_.Length -gt 3) { $_.Substring(3).Trim('"') }
            }
            foreach ($rel in @($changed) + @($dirty)) {
                if (-not $rel) { continue }
                $norm = $rel.Replace('\', '/')
                $isAllowed = ($allowedRootFiles -contains $norm)
                if (-not $isAllowed) {
                    foreach ($p in $allowedPrefixes) {
                        if ($norm.StartsWith($p)) { $isAllowed = $true; break }
                    }
                }
                if ($isAllowed -and (Test-Path (Join-Path $ProjectRoot $rel))) {
                    [void]$files.Add($norm)
                }
            }
        }
    }

    if ($files.Count -eq 0 -or $Full) {
        $scanDirs = @('app', 'config', 'resources', 'routes')
        if ($Full) { $scanDirs += @('bootstrap', 'database\migrations', 'database\seeders', 'database\factories') }
        foreach ($d in $scanDirs) {
            $fullDir = Join-Path $ProjectRoot $d
            if (Test-Path $fullDir) {
                Get-ChildItem $fullDir -Recurse -File | ForEach-Object {
                    $rel = $_.FullName.Substring($ProjectRoot.Length + 1).Replace('\', '/')
                    [void]$files.Add($rel)
                }
            }
        }
        foreach ($rf in $allowedRootFiles) {
            if (Test-Path (Join-Path $ProjectRoot $rf)) { [void]$files.Add($rf) }
        }
    }

    # Always upload fresh Vite build manifest & assets
    $buildDir = Join-Path $ProjectRoot 'public\build'
    if (Test-Path $buildDir) {
        Get-ChildItem $buildDir -Recurse -File | ForEach-Object {
            $rel = $_.FullName.Substring($ProjectRoot.Length + 1).Replace('\', '/')
            [void]$files.Add($rel)
        }
    }

    return @($files | Sort-Object)
}

function Deploy-ViaFtps {
    param([hashtable]$Cfg)

    Assert-CommandAvailable 'curl.exe'
    Write-Host "[2/5] Determining changed production files..." -ForegroundColor Cyan
    $relFiles = Get-FtpsUploadFiles
    Write-Host "      Files queued (+ .env): $($relFiles.Count + 1)" -ForegroundColor DarkGray

    $baseDir = $Cfg.FtpRemoteDir.TrimEnd('/')
    if ($baseDir -eq '/') { $baseDir = '' }

    $curlCommon = @('--silent', '--show-error', '--fail', '--ftp-create-dirs', '--user', "$($Cfg.FtpUser):$($Cfg.FtpPassword)")
    if ($Cfg.FtpUseTls) {
        $curlCommon += '--ssl-reqd'
    }

    Write-Host "[3/5] Uploading .env.production -> .env..." -ForegroundColor Cyan
    $envUrl = "ftp://$($Cfg.FtpHost):$($Cfg.FtpPort)$baseDir/.env"
    & curl.exe @curlCommon -T $EnvProductionPath $envUrl
    if ($LASTEXITCODE -ne 0) {
        throw "FTPS upload of .env failed. Verify FtpHost/FtpUser/FtpPassword/FtpRemoteDir in deploy.config.ps1."
    }

    Write-Host "[4/5] Uploading changed application & asset files..." -ForegroundColor Cyan
    $idx = 0
    foreach ($rel in $relFiles) {
        $idx++
        $localPath = Join-Path $ProjectRoot ($rel.Replace('/', '\'))
        $remoteUrl = "ftp://$($Cfg.FtpHost):$($Cfg.FtpPort)$baseDir/$rel"
        Write-Host ("      [{0}/{1}] {2}" -f $idx, $relFiles.Count, $rel) -ForegroundColor DarkGray
        & curl.exe @curlCommon -T $localPath $remoteUrl
        if ($LASTEXITCODE -ne 0) {
            throw "FTPS upload failed on $rel"
        }
    }
}

Push-Location $ProjectRoot
try {
    Assert-PaperTradingSafety -EnvFile $EnvProductionPath
    $cfg = Ensure-ConfigFile
    if ($ApplyTickFix -and $cfg.Mode -ne 'ssh') {
        throw 'Tick repair requires SSH to verify the migration and instrument master.'
    }

    Invoke-ViteBuildIfNeeded

    if ($cfg.Mode -eq 'ssh') {
        Deploy-ViaSsh -Cfg $cfg
    } elseif ($cfg.Mode -eq 'ftps') {
        Deploy-ViaFtps -Cfg $cfg
    } else {
        throw "Unsupported deploy Mode '$($cfg.Mode)'. Use 'ssh' or 'ftps'."
    }

    Write-Host "[5/5] Checking live URL: $($cfg.HealthCheckUrl)..." -ForegroundColor Cyan
    $status = & curl.exe -sS -o NUL -w "%{http_code}" $cfg.HealthCheckUrl
    Write-Host "      HTTP Status: $status" -ForegroundColor Green
    if ($LASTEXITCODE -ne 0 -or [int]$status -ge 400 -or [int]$status -lt 200) {
        throw "Live health check returned HTTP $status."
    }
    if (Get-Command 'git.exe' -ErrorAction SilentlyContinue) {
        $head = (& git.exe -C $ProjectRoot rev-parse HEAD 2>$null)
        if ($head) {
            Set-Content -Path $LastCommitFile -Value $head.Trim() -NoNewline
        }
    }
} finally {
    if (Test-Path $TempStage) { Remove-Item $TempStage -Recurse -Force -ErrorAction SilentlyContinue }
    if (Test-Path $ZipPath) { Remove-Item $ZipPath -Force -ErrorAction SilentlyContinue }
    Pop-Location
}
