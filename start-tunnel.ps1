# start-tunnel.ps1
# Tries multiple SSH tunnel providers, auto-updates Joomla live_site, restarts on disconnect.
# Priority: pinggy.io (port 443)  →  localhost.run (port 22)  →  serveo.net (port 22)
# Usage: Set-ExecutionPolicy -Scope Process -ExecutionPolicy Bypass; .\start-tunnel.ps1

$ConfigFile = "C:\xampp\htdocs\joomla\configuration.php"
$JoomlaDir  = "joomla"

# Locate the SSH binary (prefer the built-in Windows OpenSSH)
$SshBin = @(
    "$env:SystemRoot\System32\OpenSSH\ssh.exe",
    "$env:ProgramFiles\Git\usr\bin\ssh.exe"
) | Where-Object { Test-Path $_ } | Select-Object -First 1
if (-not $SshBin) { $SshBin = 'ssh' }

# -----------------------------------------------------------------------
# Providers — tried in order on every connect / reconnect
# -----------------------------------------------------------------------
$Providers = @(
    @{
        Name    = 'pinggy.io  (port 443)'
        Exe     = $SshBin
        Args    = '-p 443 -o StrictHostKeyChecking=no -o BatchMode=yes -o ServerAliveInterval=30 -o ServerAliveCountMax=3 -R0:localhost:80 a.pinggy.io'
        Pattern = 'https?://([a-z0-9\-]+\.a\.pinggy\.(?:link|io))'
    },
    @{
        Name    = 'localhost.run  (port 22)'
        Exe     = $SshBin
        Args    = '-o StrictHostKeyChecking=no -o ServerAliveInterval=30 -o ServerAliveCountMax=3 -R 80:localhost:80 nokey@localhost.run'
        Pattern = 'https://([a-z0-9]+\.lhr\.life)'
    },
    @{
        Name    = 'serveo.net  (port 22)'
        Exe     = $SshBin
        Args    = '-o StrictHostKeyChecking=no -o ServerAliveInterval=30 -o ServerAliveCountMax=3 -R 80:localhost:80 serveo.net'
        Pattern = 'https://([a-z0-9\-]+\.serveo\.net)'
    }
)

function Set-LiveSite([string]$url) {
    $v = "$url/$JoomlaDir"
    (Get-Content $ConfigFile) -replace 'public \$live_site = ''.*?''', "public `$live_site = '$v'" |
        Set-Content $ConfigFile
    Write-Host "  live_site  →  $v" -ForegroundColor Green
}

Write-Host ""
Write-Host "  Paymenthood dev tunnel  (Ctrl+C to stop)" -ForegroundColor Cyan
Write-Host "  SSH: $SshBin" -ForegroundColor DarkGray
Write-Host ""

$providerIdx = 0

while ($true) {
    $p       = $Providers[$providerIdx]
    $outFile = [System.IO.Path]::GetTempFileName()
    $errFile = [System.IO.Path]::GetTempFileName()

    Write-Host "[$(Get-Date -Format HH:mm:ss)] Connecting via $($p.Name)..." -ForegroundColor DarkCyan

    $proc = Start-Process $p.Exe `
        -ArgumentList $p.Args `
        -RedirectStandardOutput $outFile `
        -RedirectStandardError  $errFile `
        -NoNewWindow -PassThru

    # Wait up to 30 s for a tunnel URL to appear in stdout/stderr
    $deadline  = (Get-Date).AddSeconds(30)
    $tunnelUrl = $null

    while ((Get-Date) -lt $deadline -and -not $proc.HasExited) {
        Start-Sleep -Milliseconds 500
        foreach ($f in $outFile, $errFile) {
            $text = Get-Content $f -Raw -ErrorAction SilentlyContinue
            if ($text -match $p.Pattern) {
                $tunnelUrl = "https://$($Matches[1])"
                break
            }
        }
        if ($tunnelUrl) { break }
    }

    if ($tunnelUrl) {
        Set-LiveSite $tunnelUrl
        Write-Host "[$(Get-Date -Format HH:mm:ss)] ACTIVE  $tunnelUrl" -ForegroundColor Yellow
        Write-Host ""

        # Tunnel is up — wait until the process dies
        $providerIdx = 0        # reset: prefer pinggy again on next reconnect
        $proc.WaitForExit()
        $code = $proc.ExitCode
        Write-Host "[$(Get-Date -Format HH:mm:ss)] Disconnected (exit $code). Reconnecting in 3 s..." -ForegroundColor DarkRed
        Start-Sleep 3
    } else {
        Write-Host "[$(Get-Date -Format HH:mm:ss)] No URL from $($p.Name) - trying next provider." -ForegroundColor Red
        if (-not $proc.HasExited) { $proc.Kill() }
        $proc.WaitForExit()
        $providerIdx = ($providerIdx + 1) % $Providers.Count
        Start-Sleep 2
    }

    Remove-Item $outFile, $errFile -ErrorAction SilentlyContinue
}
