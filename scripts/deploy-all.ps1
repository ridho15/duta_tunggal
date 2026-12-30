<#
.SYNOPSIS
    Multi-tenant auto-deploy via SSH (Opsi A — reuse ops/deploy.sh) untuk main + 5 branch tenant.
    Konfigurasi server dibaca dari .deploy.servers.json (di-ignore git; contoh: scripts/deploy.servers.example.json).

.EXAMPLE
    # Cek koneksi, branch, perubahan lokal & migration pending (read-only, tanpa deploy):
    .\scripts\deploy-all.ps1 -CheckOnly

    # Deploy semua target (konfirmasi y/N bila ada migration pending):
    .\scripts\deploy-all.ps1

    # Deploy target tertentu saja:
    .\scripts\deploy-all.ps1 -Targets main,kenari12
    .\scripts\deploy-all.ps1 -Targets lima5c,medalin,nepelindo,toko178 -ConfirmMigrate
#>
[CmdletBinding()]
param(
    [string[]]$Targets = @('all'),
    [string]$ConfigPath = '.\.deploy.servers.json',
    [switch]$CheckOnly,
    [switch]$SkipBackup,
    [switch]$ConfirmMigrate,
    [switch]$SkipOriginSyncCheck
)

$ErrorActionPreference = 'Stop'
$RepoRoot = Resolve-Path (Join-Path $PSScriptRoot '..')
Push-Location $RepoRoot

$askPassFiles = @()
$prevAskPass = $env:SSH_ASKPASS
$prevAskPassReq = $env:SSH_ASKPASS_REQUIRE
$prevDisplay = $env:DISPLAY
$prevPassEnv = $env:DT_DEPLOY_PASSPHRASE

try {
    # 0. Muat env lokal opsional (.deploy.env, di-ignore git) tanpa menimpa env var yang sudah diset
    $localEnv = @{}
    $deployEnvPath = Join-Path $RepoRoot '.deploy.env'
    if (Test-Path $deployEnvPath) {
        foreach ($line in Get-Content $deployEnvPath) {
            if ($line -match '^\s*#' -or $line -match '^\s*$') { continue }
            if ($line -match '^\s*([^=]+?)\s*=\s*(.*)\s*$') {
                $localEnv[$Matches[1].Trim()] = $Matches[2].Trim().Trim('"').Trim("'")
            }
        }
    }

    # 1. Pastikan config server ada dan tidak tracked di git
    if (-not (Test-Path $ConfigPath)) {
        throw "File konfigurasi server tidak ditemukan: $ConfigPath (salin dari scripts\deploy.servers.example.json)."
    }
    $trackedSecrets = git ls-files id_rsa id_rsa.pub .deploy.env .deploy.servers.json
    if ($trackedSecrets) {
        throw "BAHAYA: file sensitif terdeteksi tracked di Git: $trackedSecrets. Hapus dari index dulu."
    }

    $parsedServers = Get-Content -Raw $ConfigPath | ConvertFrom-Json
    $allServers = @($parsedServers | ForEach-Object { $_ })
    if ($allServers.Count -eq 0) {
        throw "Daftar server di $ConfigPath kosong."
    }

    # 2. Normalisasi argumen -Targets (dukung "main,kenari12" maupun @('main','kenari12'))
    $requested = @()
    foreach ($t in $Targets) {
        foreach ($part in ($t -split ',')) {
            $name = $part.Trim()
            if ($name) { $requested += $name.ToLowerInvariant() }
        }
    }
    if ($requested -contains 'all') {
        $selected = $allServers
    } else {
        $selected = @($allServers | Where-Object { $requested -contains $_.name.ToLowerInvariant() })
        $knownNames = @($allServers | ForEach-Object { $_.name.ToLowerInvariant() })
        $unknown = @($requested | Where-Object { $knownNames -notcontains $_ })
        if ($unknown.Count -gt 0) {
            throw "Target tidak dikenal: $($unknown -join ', '). Pilihan valid: all, $($knownNames -join ', ')."
        }
    }

    # 3. Pastikan semua branch lokal yang akan di-deploy sudah sinkron dengan origin (kecuali -SkipOriginSyncCheck / -CheckOnly)
    if (-not $CheckOnly -and -not $SkipOriginSyncCheck) {
        Write-Host "[local] Memeriksa sinkronisasi origin untuk $($selected.Count) branch..." -ForegroundColor Cyan
        git fetch --quiet origin
        if ($LASTEXITCODE -ne 0) { throw "git fetch origin gagal." }
        foreach ($srv in $selected) {
            $b = $srv.branch
            $localRef = (git rev-parse --verify "refs/heads/$b" 2>$null)
            $remoteRef = (git rev-parse --verify "refs/remotes/origin/$b" 2>$null)
            if (-not $remoteRef) {
                throw "Branch origin/$b tidak ditemukan. Push branch $b ke origin terlebih dahulu."
            }
            if ($localRef -and $localRef.Trim() -ne $remoteRef.Trim()) {
                throw "Branch lokal '$b' ($($localRef.Substring(0,8))) tidak sama dengan origin/$b ($($remoteRef.Substring(0,8))). Push/pull dulu sebelum deploy."
            }
        }
        Write-Host "[local] Semua branch target sinkron dengan origin." -ForegroundColor Green
    }

    $deployScriptPath = Join-Path $RepoRoot 'ops\deploy.sh'
    if (-not (Test-Path $deployScriptPath)) {
        throw "ops\deploy.sh tidak ditemukan."
    }
    $deployScriptRaw = Get-Content -Raw $deployScriptPath

    $askPassMap = @{}
    function Use-ServerAuth {
        param($Srv)
        $envName = if ($Srv.passphraseEnv) { [string]$Srv.passphraseEnv } else { 'DEPLOY_SSH_PASSPHRASE' }
        $pass = [Environment]::GetEnvironmentVariable($envName)
        if (-not $pass -and $localEnv.ContainsKey($envName)) {
            $pass = $localEnv[$envName]
        }
        if ($pass) {
            if (-not $askPassMap.ContainsKey($envName)) {
                $f = Join-Path $env:TEMP ("dt_askpass_{0}.cmd" -f [guid]::NewGuid().ToString('N'))
                Set-Content -Path $f -Value "@echo off`r`necho %DT_DEPLOY_PASSPHRASE%" -Encoding Ascii
                $askPassMap[$envName] = $f
                $script:askPassFiles += $f
            }
            $env:DT_DEPLOY_PASSPHRASE = $pass
            $env:SSH_ASKPASS = $askPassMap[$envName]
            $env:SSH_ASKPASS_REQUIRE = 'force'
            $env:DISPLAY = '1'
        } else {
            Remove-Item Env:\DT_DEPLOY_PASSPHRASE, Env:\SSH_ASKPASS, Env:\SSH_ASKPASS_REQUIRE -ErrorAction SilentlyContinue
        }
    }

    function Get-SshArgs {
        param($Srv)
        $keyPath = if ($Srv.keyPath) { [string]$Srv.keyPath } else { '.\id_rsa' }
        if (-not (Test-Path $keyPath)) {
            throw "SSH key '$keyPath' untuk target '$($Srv.name)' tidak ditemukan."
        }
        $port = if ($Srv.port) { [int]$Srv.port } else { 65002 }
        $args = @(
            '-i', $keyPath,
            '-p', "$port",
            '-o', 'IdentitiesOnly=yes',
            '-o', 'ConnectTimeout=12',
            '-o', 'StrictHostKeyChecking=accept-new'
        )
        if ($Srv.ciphers) { $args += @('-o', "Ciphers=$($Srv.ciphers)") }
        if ($Srv.macs) { $args += @('-o', "MACs=$($Srv.macs)") }
        return ,$args
    }

    $results = @()
    foreach ($srv in $selected) {
        $label = "$($srv.name) ($($srv.domain))"
        Write-Host "`n==================== $label ====================" -ForegroundColor Cyan
        $sshOk = $false
        $status = 'FAILED'
        $detail = ''

        try {
            $sshArgs = Get-SshArgs -Srv $srv
            Use-ServerAuth -Srv $srv
            $target = "$($srv.user)@$($srv.host)"
            $rPath = [string]$srv.remotePath
            $branch = [string]$srv.branch
            $phpBin = if ($srv.php) { [string]$srv.php } else { '/opt/alt/php84/usr/bin/php' }
            $composerBin = if ($srv.composer) { [string]$srv.composer } else { 'composer' }
            $ignoreTbls = if ($srv.ignoreTables) { [string]$srv.ignoreTables } else { 'legacy_transaction_archives transaction_archives' }

            # Pre-flight read-only check di server (gunakan single-quote escape aman)
            $qPath = $rPath -replace "'", "'\\''"
            $qBranch = $branch -replace "'", "'\\''"
            $qPhp = $phpBin -replace "'", "'\\''"
            $checkCmd = "hostname && cd '$qPath' && test -f artisan && echo BRANCH=`$(git rev-parse --abbrev-ref HEAD) && echo HEAD=`$(git rev-parse --short HEAD) && echo PHP=`$('$qPhp' -r 'echo PHP_VERSION;' 2>/dev/null || echo MISSING) && echo '---DIRTY---' && git status --porcelain --untracked-files=no -- ':!.htaccess' ':!public/.htaccess' && echo '---FETCH---' && git fetch --quiet origin '$qBranch' && echo TARGET=`$(git rev-parse --short origin/'$qBranch') && echo '---NEW_MIGRATIONS---' && git diff --name-only HEAD..origin/'$qBranch' -- database/migrations/ && echo '---PENDING---' && '$qPhp' artisan migrate:status --pending 2>&1 || true"

            $checkLines = & ssh @sshArgs $target $checkCmd 2>&1
            $checkRc = $LASTEXITCODE
            if ($checkRc -ne 0) {
                $errMsg = ($checkLines | Out-String).Trim()
                if ($errMsg -match 'Permission denied') {
                    $detail = "SSH ditolak (key .\id_rsa.pub belum didaftarkan di $($srv.user)@$($srv.host))"
                } else {
                    $detail = "Pre-flight gagal (exit $checkRc): " + ((($errMsg -split "`r?`n") | Select-Object -Last 2) -join ' | ')
                }
                Write-Host "[ERROR] $detail" -ForegroundColor Red
                $results += [pscustomobject]@{ Target = $srv.name; Domain = $srv.domain; Status = 'FAIL'; Detail = $detail }
                continue
            }

            $raw = ($checkLines | Out-String)
            $sshOk = $true
            $srvHost = ($raw -split "`r?`n")[0].Trim()
            $srvBranch = if ($raw -match 'BRANCH=(\S+)') { $Matches[1] } else { '?' }
            $srvHead = if ($raw -match 'HEAD=(\S+)') { $Matches[1] } else { '?' }
            $srvTarget = if ($raw -match 'TARGET=(\S+)') { $Matches[1] } else { '?' }
            $srvPhp = if ($raw -match 'PHP=(\S+)') { $Matches[1] } else { '?' }

            $dirtyBlock = if ($raw -match '(?s)---DIRTY---\r?\n(.*?)\r?\n---FETCH---') { $Matches[1].Trim() } else { '' }
            $newMigBlock = if ($raw -match '(?s)---NEW_MIGRATIONS---\r?\n(.*?)\r?\n---PENDING---') { $Matches[1].Trim() } else { '' }
            $pendingBlock = if ($raw -match '(?s)---PENDING---\r?\n(.*)$') { $Matches[1].Trim() } else { '' }
            $hasPending = ($newMigBlock -ne '') -or ($pendingBlock -and $pendingBlock -notmatch 'No pending migrations')

            Write-Host "  Host      : $srvHost ($target)"
            Write-Host "  Path      : $rPath"
            Write-Host "  Branch    : $srvBranch  (expected: $branch)"
            Write-Host "  Commit    : $srvHead -> $srvTarget"
            Write-Host "  PHP       : $srvPhp ($phpBin)"
            Write-Host "  Dirty     : $(if ($dirtyBlock) { 'YA (' + (($dirtyBlock -split "`r?`n").Count) + ' file)' } else { 'bersih' })"
            Write-Host "  Migration : $(if ($hasPending) { 'ADA PENDING/BARU' } else { 'tidak ada pending' })"

            if ($dirtyBlock) {
                Write-Host "  File berubah di server:" -ForegroundColor Yellow
                $dirtyBlock -split "`r?`n" | ForEach-Object { Write-Host "    $_" -ForegroundColor Yellow }
            }
            if ($newMigBlock) {
                Write-Host "  Migration baru:" -ForegroundColor Yellow
                $newMigBlock -split "`r?`n" | ForEach-Object { Write-Host "    $_" -ForegroundColor Yellow }
            }
            if ($pendingBlock -and $pendingBlock -notmatch 'No pending migrations') {
                Write-Host "  Status pending:" -ForegroundColor Yellow
                Write-Host "    $pendingBlock" -ForegroundColor Yellow
            }

            if ($CheckOnly) {
                $note = if ($srvBranch -ne $branch) { "branch mismatch" }
                        elseif ($dirtyBlock) { "dirty files on server" }
                        elseif ($srvHead -eq $srvTarget) { "up-to-date ($srvHead)" }
                        else { "$srvHead -> $srvTarget" }
                $results += [pscustomobject]@{ Target = $srv.name; Domain = $srv.domain; Status = 'READY'; Detail = $note }
                continue
            }

            if ($srvBranch -ne $branch) {
                $detail = "Branch server '$srvBranch' != '$branch' (dibatalkan demi keamanan)"
                Write-Host "[SKIP] $detail" -ForegroundColor Red
                $results += [pscustomobject]@{ Target = $srv.name; Domain = $srv.domain; Status = 'SKIP'; Detail = $detail }
                continue
            }

            if ($dirtyBlock) {
                $detail = "Ada file tracked berubah di server (commit/stash manual dulu)"
                Write-Host "[SKIP] $detail" -ForegroundColor Yellow
                $results += [pscustomobject]@{ Target = $srv.name; Domain = $srv.domain; Status = 'SKIP'; Detail = $detail }
                continue
            }

            $runMigrate = '0'
            if ($hasPending) {
                if ($ConfirmMigrate) {
                    $runMigrate = '1'
                } else {
                    $ans = (Read-Host "[$($srv.name)] Jalankan migrate --force di produksi? (y/N)").Trim().ToLowerInvariant()
                    if ($ans -in @('y', 'ya', 'yes')) {
                        $runMigrate = '1'
                    } else {
                        $detail = "Dibatalkan user (ada migration belum dikonfirmasi)"
                        Write-Host "[SKIP] $detail" -ForegroundColor Yellow
                        $results += [pscustomobject]@{ Target = $srv.name; Domain = $srv.domain; Status = 'SKIP'; Detail = $detail }
                        continue
                    }
                }
            }

            $skipVal = if ($SkipBackup) { '1' } else { '0' }
            $qComp = $composerBin -replace "'", "'\\''"
            $qIgn = $ignoreTbls -replace "'", "'\\''"
            $remoteCmd = "LC_ALL=C sed '1s/^\xEF\xBB\xBF//' | tr -d '\r' | APP_DIR='$qPath' BRANCH='$qBranch' DEPLOY_PHP='$qPhp' DEPLOY_COMPOSER='$qComp' DEPLOY_SKIP_BACKUP='$skipVal' DEPLOY_RUN_MIGRATE='$runMigrate' DEPLOY_DUMP_IGNORE_TABLES='$qIgn' bash -s"

            Write-Host "[$($srv.name)] Menjalankan ops/deploy.sh..." -ForegroundColor Cyan
            $deployScriptRaw | & ssh @sshArgs $target $remoteCmd
            if ($LASTEXITCODE -ne 0) {
                $detail = "ops/deploy.sh gagal (exit $LASTEXITCODE)"
                Write-Host "[FAIL] $detail" -ForegroundColor Red
                $results += [pscustomobject]@{ Target = $srv.name; Domain = $srv.domain; Status = 'FAIL'; Detail = $detail }
                continue
            }

            $results += [pscustomobject]@{ Target = $srv.name; Domain = $srv.domain; Status = 'OK'; Detail = "$srvHead -> $srvTarget (migrate=$runMigrate)" }
        }
        catch {
            $detail = $_.Exception.Message
            Write-Host "[FAIL] $detail" -ForegroundColor Red
            $results += [pscustomobject]@{ Target = $srv.name; Domain = $srv.domain; Status = 'FAIL'; Detail = $detail }
        }
    }

    Write-Host "`n==================== RINGKASAN ====================" -ForegroundColor Cyan
    $results | Format-Table -AutoSize
    $failedCount = @($results | Where-Object { $_.Status -eq 'FAIL' }).Count
    if ($failedCount -gt 0) {
        exit 1
    }
}
finally {
    foreach ($f in $askPassFiles) {
        if ($f -and (Test-Path $f)) { Remove-Item -Force $f -ErrorAction SilentlyContinue }
    }
    $env:SSH_ASKPASS = $prevAskPass
    $env:SSH_ASKPASS_REQUIRE = $prevAskPassReq
    $env:DISPLAY = $prevDisplay
    $env:DT_DEPLOY_PASSPHRASE = $prevPassEnv
    Pop-Location
}
