<#
.SYNOPSIS
    Auto-deploy Duta Tunggal ERP ke server produksi via SSH (key id_rsa).
    Wajib push ke branch main terlebih dahulu sebelum deploy dijalankan.
#>
[CmdletBinding()]
param(
    [string]$HostName = '194.163.41.117',
    [int]$Port = 65002,
    [string]$User = 'n1605981',
    [string]$Branch = 'main',
    [string]$RemotePath = 'public_html/duta_tunggal',
    [string]$KeyPath = '.\id_rsa',
    [string]$DeployPhp = '/opt/alt/php84/usr/bin/php',
    [string]$DeployComposer = 'composer',
    [switch]$SkipBackup
)

$ErrorActionPreference = 'Stop'
$RepoRoot = Resolve-Path (Join-Path $PSScriptRoot '..')
Push-Location $RepoRoot

$askPassFile = $null
$prevAskPass = $env:SSH_ASKPASS
$prevAskPassReq = $env:SSH_ASKPASS_REQUIRE
$prevDisplay = $env:DISPLAY
$prevPassEnv = $env:DT_DEPLOY_PASSPHRASE

try {
    # 0. Muat konfigurasi lokal opsional (.deploy.env, di-ignore git)
    $deployEnvPath = Join-Path $RepoRoot '.deploy.env'
    $passphrase = $env:DEPLOY_SSH_PASSPHRASE
    if (Test-Path $deployEnvPath) {
        foreach ($line in Get-Content $deployEnvPath) {
            if ($line -match '^\s*#' -or $line -match '^\s*$') { continue }
            if ($line -match '^\s*([^=]+?)\s*=\s*(.*)\s*$') {
                $k = $Matches[1].Trim()
                $v = $Matches[2].Trim().Trim('"').Trim("'")
                if ($k -eq 'DEPLOY_SSH_PASSPHRASE' -and -not $passphrase) { $passphrase = $v }
                elseif ($k -eq 'DEPLOY_HOST' -and -not $PSBoundParameters.ContainsKey('HostName')) { $HostName = $v }
                elseif ($k -eq 'DEPLOY_PORT' -and -not $PSBoundParameters.ContainsKey('Port')) { $Port = [int]$v }
                elseif ($k -eq 'DEPLOY_USER' -and -not $PSBoundParameters.ContainsKey('User')) { $User = $v }
                elseif ($k -eq 'DEPLOY_PATH' -and -not $PSBoundParameters.ContainsKey('RemotePath')) { $RemotePath = $v }
                elseif ($k -eq 'DEPLOY_PHP' -and -not $PSBoundParameters.ContainsKey('DeployPhp')) { $DeployPhp = $v }
                elseif ($k -eq 'DEPLOY_COMPOSER' -and -not $PSBoundParameters.ContainsKey('DeployComposer')) { $DeployComposer = $v }
            }
        }
    }

    # 1. Pastikan id_rsa ada & tidak pernah masuk git
    if (-not (Test-Path $KeyPath)) {
        throw "File SSH key tidak ditemukan: $KeyPath"
    }
    $trackedKey = git ls-files id_rsa id_rsa.pub
    if ($trackedKey) {
        throw "BAHAYA: id_rsa/id_rsa.pub terdeteksi tracked di Git! Hapus dari index dulu (git rm --cached id_rsa id_rsa.pub)."
    }

    # 2. Pastikan di branch target & working tree bersih
    $currentBranch = (git rev-parse --abbrev-ref HEAD).Trim()
    if ($currentBranch -ne $Branch) {
        throw "Branch aktif '$currentBranch' bukan '$Branch'. Pindah ke branch '$Branch' terlebih dahulu."
    }

    $dirty = git status --porcelain
    if ($dirty) {
        git status --short
        throw "Masih ada perubahan yang belum di-commit. Commit semua perubahan dulu sebelum deploy."
    }

    # 3. Syarat wajib: push ke origin/<branch> terlebih dahulu
    Write-Host "[local] Memastikan branch '$Branch' sudah ter-push ke origin..." -ForegroundColor Cyan
    git push origin $Branch
    if ($LASTEXITCODE -ne 0) {
        throw "git push origin $Branch gagal. Deploy dibatalkan."
    }

    git fetch --quiet origin $Branch
    $localHead = (git rev-parse HEAD).Trim()
    $remoteHead = (git rev-parse "origin/$Branch").Trim()
    if ($localHead -ne $remoteHead) {
        throw "HEAD lokal ($localHead) tidak sama dengan origin/$Branch ($remoteHead). Deploy dibatalkan."
    }
    Write-Host "[local] Git sinkron dengan origin/$Branch ($($localHead.Substring(0,7)))." -ForegroundColor Green

    # 4. Siapkan SSH_ASKPASS sementara jika passphrase diset di .deploy.env / env var
    if ($passphrase) {
        $askPassFile = Join-Path $env:TEMP ("dt_askpass_{0}.cmd" -f [guid]::NewGuid().ToString('N'))
        Set-Content -Path $askPassFile -Value "@echo off`r`necho %DT_DEPLOY_PASSPHRASE%" -Encoding Ascii
        $env:DT_DEPLOY_PASSPHRASE = $passphrase
        $env:SSH_ASKPASS = $askPassFile
        $env:SSH_ASKPASS_REQUIRE = 'force'
        $env:DISPLAY = '1'
    }

    $skipVal = if ($SkipBackup) { '1' } else { '0' }
    $remoteCmd = "tr -d '\r' | APP_DIR='$RemotePath' BRANCH='$Branch' DEPLOY_PHP='$DeployPhp' DEPLOY_COMPOSER='$DeployComposer' DEPLOY_SKIP_BACKUP='$skipVal' bash -s"

    Write-Host "[local] Menjalankan deploy ke ${User}@${HostName}:${Port} ($RemotePath)..." -ForegroundColor Cyan
    Get-Content -Raw (Join-Path $RepoRoot 'ops\deploy.sh') | & ssh -i $KeyPath -p $Port -o IdentitiesOnly=yes -o StrictHostKeyChecking=accept-new "${User}@${HostName}" $remoteCmd
    if ($LASTEXITCODE -ne 0) {
        throw "Deploy di server gagal (exit code $LASTEXITCODE)."
    }

    Write-Host "[local] Auto-deploy selesai." -ForegroundColor Green
}
finally {
    if ($askPassFile -and (Test-Path $askPassFile)) {
        Remove-Item -Force $askPassFile -ErrorAction SilentlyContinue
    }
    $env:SSH_ASKPASS = $prevAskPass
    $env:SSH_ASKPASS_REQUIRE = $prevAskPassReq
    $env:DISPLAY = $prevDisplay
    $env:DT_DEPLOY_PASSPHRASE = $prevPassEnv
    Pop-Location
}
