<#
 =============================================================================
  OCS INVENTORY PLUGINS - winget_manager
  Executor wrapper: runs a winget action (upgrade_all / install /
  upgrade_pkg) on behalf of an OCS deployment package. Shipped inside each
  generated deployment zip as winget_updater.ps1; parameters are injected
  via -param values (docs/SPEC.md section 3), the template itself never
  needs placeholder editing.
  GPLv2 (c) winget_manager contributors
  Runs as SYSTEM; winget is resolved via the Winget-AutoUpdate method
  (https://github.com/Romanitho/Winget-AutoUpdate): direct invocation of the
  newest winget.exe under C:\Program Files\WindowsApps - the documented
  workaround for winget failing as SYSTEM with 0xC0000135.
  This wrapper creates NO Windows scheduled task and never reboots.
 =============================================================================
 #>

param(
    [Parameter(Mandatory = $true)][ValidateSet('upgrade_all', 'install', 'upgrade_pkg')][string]$Mode,
    [string]$PkgId = '',
    [ValidateSet('machine', 'user')][string]$Scope = 'machine',
    [string]$KillProcesses = '',      # CSV of process names, e.g. "pdf24-Printer.exe,ms-teams.exe"
    [int]$Notify = 0,                # informational; user notification is handled by the OCS deployment NOTIFY_USER setting
    [long]$JobId = 0,
    # Hard wall-clock budget (seconds) for the winget invocation.
    [int]$TimeoutSec = 1800
)

# ============================================================================
# Preferences / script state
# ============================================================================
$ErrorActionPreference = 'Stop'    # everything is wrapped in try/catch below
$Script:LogDir         = Join-Path $env:ProgramData 'OCSInventory-Agent\winget\log'
$Script:RunStamp       = (Get-Date).ToString('yyyyMMdd_HHmmss')
$Script:RunLogPath     = Join-Path $Script:LogDir ("winget_updater_{0}.log" -f $Script:RunStamp)
$Script:HistoryLogPath = Join-Path $Script:LogDir 'winget_updater_history.log'

# ============================================================================
# Winget exit-code map (EXTENSIBLE - add rows here).
# Lookup key = uppercase hex form '0x%08X'. winget reports unsigned codes as
# negative int32 values; they are converted with
#   [uint32]($code -band 0xFFFFFFFF)
# before lookup, so the hex key is authoritative and matches any notation.
# ============================================================================
$Script:WingetExitCodeMap = @(
    # 0x00000000 (0) - operation completed successfully
    [pscustomobject]@{ Hex = '0x00000000'; Result = 'SUCCESS'; Meaning = 'OK' },
    # 0x8A15002B (int32 -1978335189) - no applicable upgrade found
    [pscustomobject]@{ Hex = '0x8A15002B'; Result = 'SUCCESS'; Meaning = 'No applicable upgrade found (already up to date)' },
    # 0x00000BC2 (3010 decimal, returned by installers) - success, reboot required
    [pscustomobject]@{ Hex = '0x00000BC2'; Result = 'SUCCESS'; Meaning = 'OK, reboot required (exit code 3010)' },
    # 0x8A15002C (int32 -1978335188) - package Id not found in the source
    [pscustomobject]@{ Hex = '0x8A15002C'; Result = 'FAILURE'; Meaning = 'Package Id not found in the winget source' },
    # 0x8A15002F (int32 -1978335185) - download / installer failure
    [pscustomobject]@{ Hex = '0x8A15002F'; Result = 'FAILURE'; Meaning = 'Installer download or execution failed' },
    # 0x8A150109 (int32 -1978334967) - msstore source error (msstore is never used by this plugin)
    [pscustomobject]@{ Hex = '0x8A150109'; Result = 'FAILURE'; Meaning = 'msstore source error (msstore must not be used)' },
    # 0x8A150044 (int32 -1978335164) - installer requires UI / blocked
    [pscustomobject]@{ Hex = '0x8A150044'; Result = 'FAILURE'; Meaning = 'Installer requires UI interaction or is blocked' },
    # Compatibility aliases for the decimal values documented alongside the
    # hex codes in docs (kept so either notation resolves to the same result).
    [pscustomobject]@{ Hex = '0x8ACFD92B'; Result = 'SUCCESS'; Meaning = 'No applicable upgrade found (alias of 0x8A15002B)' },
    [pscustomobject]@{ Hex = '0x8ACFD744'; Result = 'FAILURE'; Meaning = 'Installer requires UI interaction or is blocked (alias of 0x8A150044)' }
)
# Anything not listed above resolves to the default FAILURE entry below.

# ============================================================================
# Logging - per-run log file + append-mode history log; never throws.
# ============================================================================
function Write-Log {
    param([string]$Message)
    try {
        $ErrorActionPreference = 'Continue'
        $line = ('{0} [{1}] {2}' -f (Get-Date).ToString('yyyy-MM-dd HH:mm:ss'), $PID, $Message)
        if ($Script:RunLogPath) {
            Add-Content -LiteralPath $Script:RunLogPath -Value $line -Encoding UTF8 -ErrorAction SilentlyContinue
        }
    } catch { }
}

function Write-HistoryLog {
    param([string]$Message)
    try {
        $ErrorActionPreference = 'Continue'
        if ($Script:HistoryLogPath) {
            Add-Content -LiteralPath $Script:HistoryLogPath -Value $Message -Encoding UTF8 -ErrorAction SilentlyContinue
        }
    } catch { }
}

# ============================================================================
# Exit-code helpers
# ============================================================================
function Get-ExitCodeHex {
    # Negative int32 exit codes (e.g. -1978335189) become '0x8A15002B'.
    param([int]$Code)
    return ('0x{0:X8}' -f ([uint32]($Code -band 0xFFFFFFFF)))
}

function Resolve-WingetExitCode {
    # Returns a pscustomobject with Hex / Result ('SUCCESS'|'FAILURE') /
    # Meaning. Unknown codes resolve to the default FAILURE.
    param([int]$Code)
    $hex = Get-ExitCodeHex -Code $Code
    foreach ($entry in $Script:WingetExitCodeMap) {
        if ($entry.Hex -eq $hex) {
            return [pscustomobject]@{ Hex = $hex; Result = $entry.Result; Meaning = $entry.Meaning }
        }
    }
    return [pscustomobject]@{ Hex = $hex; Result = 'FAILURE'; Meaning = 'Unrecognized winget exit code' }
}

# ============================================================================
# Winget resolution (WAU method) - newest Microsoft.DesktopAppInstaller_*.
# ============================================================================
function Get-WingetCmd {
    $exePaths = @()

    # Method 1: enumerate Microsoft.DesktopAppInstaller_* directories.
    try {
        $searchDir = Join-Path $env:ProgramFiles 'WindowsApps\Microsoft.DesktopAppInstaller_*'
        $exePaths += @(Get-ChildItem -Path $searchDir -Directory -ErrorAction SilentlyContinue | ForEach-Object {
            Join-Path $_.FullName 'winget.exe'
        })
    } catch { }

    # Method 2: wildcard resolve directly to winget.exe (as SYSTEM the
    # WindowsApps ACLs are readable; this also catches odd layouts).
    try {
        $exePaths += @((Resolve-Path -Path (Join-Path $env:ProgramFiles 'WindowsApps\Microsoft.DesktopAppInstaller_*\winget.exe') -ErrorAction SilentlyContinue) | ForEach-Object {
            $_.Path
        })
    } catch { }

    $exePaths = @($exePaths | Where-Object { $_ } | Select-Object -Unique)
    if (@($exePaths).Count -eq 0) { return $null }

    $best = $null
    foreach ($p in $exePaths) {
        # Verify the file exists before considering it.
        if (-not (Test-Path -LiteralPath $p)) { continue }
        $ver = $null
        if ($p -match 'Microsoft\.DesktopAppInstaller_([^_\\]+)') {
            try { $ver = [version]$Matches[1] } catch { $ver = $null }
        }
        $isBetter = $false
        if ($null -eq $best) {
            $isBetter = $true
        } elseif (($null -ne $ver) -and ($null -eq $best.Version)) {
            $isBetter = $true
        } elseif (($null -ne $ver) -and ($null -ne $best.Version) -and ($ver -gt $best.Version)) {
            $isBetter = $true
        }
        if ($isBetter) {
            $best = [pscustomobject]@{ Path = $p; Version = $ver }
        }
    }
    if ($null -ne $best) { return $best.Path }
    return $null
}

# ============================================================================
# Captured-file reading - winget writes UTF-16 LE or UTF-8 (with or without
# BOM) depending on version; read raw bytes and detect the encoding.
# ============================================================================
function Read-CapturedText {
    param([string]$Path)
    try {
        if (-not (Test-Path -LiteralPath $Path)) { return '' }
        $bytes = [System.IO.File]::ReadAllBytes($Path)
        if ($null -eq $bytes) { return '' }
        if ($bytes.Length -eq 0) { return '' }
        # UTF-16 LE BOM (0xFF 0xFE)
        if ($bytes.Length -ge 2 -and $bytes[0] -eq 0xFF -and $bytes[1] -eq 0xFE) {
            return [System.Text.Encoding]::Unicode.GetString($bytes, 2, $bytes.Length - 2)
        }
        # UTF-16 BE BOM (0xFE 0xFF) - defensive, winget does not emit it.
        if ($bytes.Length -ge 2 -and $bytes[0] -eq 0xFE -and $bytes[1] -eq 0xFF) {
            return [System.Text.Encoding]::BigEndianUnicode.GetString($bytes, 2, $bytes.Length - 2)
        }
        # UTF-8 BOM (0xEF 0xBB 0xBF)
        if ($bytes.Length -ge 3 -and $bytes[0] -eq 0xEF -and $bytes[1] -eq 0xBB -and $bytes[2] -eq 0xBF) {
            return [System.Text.Encoding]::UTF8.GetString($bytes, 3, $bytes.Length - 3)
        }
        # Default: UTF-8 without BOM.
        return [System.Text.Encoding]::UTF8.GetString($bytes)
    } catch {
        return ''
    }
}

# ============================================================================
# Output sanitation - strip progress glyphs (box drawing / block elements /
# braille spinners), ANSI escape sequences and control characters so the
# logged tails stay readable.
# ============================================================================
function Get-CleanText {
    param([string]$Text)
    if ($null -eq $Text) { return '' }
    $t = $Text
    $t = $t -replace '\x1B\[[0-9;?]*[A-Za-z]', ''       # ANSI escape sequences
    $t = $t -replace '[\x00-\x08\x0B\x0C\x0E-\x1F]', ''  # control chars (keep TAB CR LF)
    $t = $t -replace '[\uFEFF\u200B\u200E\u200F\u00AD]', '' # BOM / zero-width / soft hyphen
    $t = $t -replace '[\u2500-\u257F]', ''                # box drawing (progress bars)
    $t = $t -replace '[\u2580-\u259F]', ''                # block elements (progress bars)
    $t = $t -replace '[\u2800-\u28FF]', ''                # braille spinner glyphs
    return $t
}

# ============================================================================
# Winget invocation with output capture and hard timeout (handles UTF-16).
# ============================================================================
function Invoke-WingetCapture {
    param([string]$WingetExe, [string[]]$WingetArgs, [int]$CallTimeoutSec)

    $result = [pscustomobject]@{ Output = ''; Error = ''; ExitCode = -1; TimedOut = $false; Started = $false }
    if ($null -eq $WingetExe -or -not $WingetExe) { return $result }
    if ($CallTimeoutSec -le 0) { $result.TimedOut = $true; return $result }

    $outFile = ''
    $errFile = ''
    $proc = $null
    try {
        $outFile = [System.IO.Path]::GetTempFileName()
        $errFile = [System.IO.Path]::GetTempFileName()

        # Quote arguments containing whitespace (none are expected, but be safe).
        $quoted = @()
        foreach ($a in $WingetArgs) {
            if ($a -match '\s') { $quoted += ('"' + $a + '"') } else { $quoted += $a }
        }

        $proc = Start-Process -FilePath $WingetExe -ArgumentList $quoted -RedirectStandardOutput $outFile -RedirectStandardError $errFile -WindowStyle Hidden -PassThru -ErrorAction Stop
        $result.Started = $true
        if (-not $proc.WaitForExit($CallTimeoutSec * 1000)) {
            $result.TimedOut = $true
            try { $proc.Kill() } catch { }
            try { $proc.WaitForExit() } catch { }
        } else {
            try { $result.ExitCode = $proc.ExitCode } catch { }
        }
    } catch {
        try { Write-Log ("Invoke-WingetCapture: start failed: " + $_.Exception.Message) } catch { }
    } finally {
        try { $result.Output = Read-CapturedText -Path $outFile } catch { }
        try { $result.Error = Read-CapturedText -Path $errFile } catch { }
        foreach ($f in @($outFile, $errFile)) {
            try {
                if ($f -and (Test-Path -LiteralPath $f)) {
                    [void](Remove-Item -LiteralPath $f -Force -ErrorAction SilentlyContinue)
                }
            } catch { }
        }
        if ($null -ne $proc) {
            try { $proc.Dispose() } catch { }
        }
    }
    return $result
}

# ============================================================================
# Log the last ~50 lines of a captured stream.
# ============================================================================
function Write-LogTail {
    param([string]$Label, [string]$Text)
    $lines = @()
    if ($Text) {
        $lines = @((Get-CleanText $Text) -split '\r?\n' | Where-Object { $_ })
    }
    $tail = @($lines | Select-Object -Last 50)
    Write-Log ("{0} tail ({1} lines):" -f $Label, $tail.Count)
    foreach ($l in $tail) {
        Write-Log ("  {0} | {1}" -f $Label, $l)
    }
    if ($tail.Count -eq 0) {
        Write-Log ("  {0} | <empty>" -f $Label)
    }
}

# ============================================================================
# Kill the processes named in the CSV (best effort, never fatal).
# ============================================================================
function Stop-ConfiguredProcesses {
    param([string]$ProcessCsv)
    if (-not $ProcessCsv) { return }
    foreach ($name in ($ProcessCsv -split ',')) {
        $procName = $name.Trim()
        if (-not $procName) { continue }
        $running = @(Get-Process -Name $procName -ErrorAction SilentlyContinue)
        if ($running.Count -gt 0) {
            try {
                Stop-Process -Name $procName -Force -ErrorAction SilentlyContinue
                Write-Log ("Killed process: " + $procName)
            } catch {
                Write-Log ("Failed to kill process " + $procName + ": " + $_.Exception.Message)
            }
        } else {
            Write-Log ("Process not running (no action): " + $procName)
        }
    }
}

# ============================================================================
# Argument builders.
# ============================================================================
function Get-CommonWingetArgs {
    # msstore must never be used: --source winget everywhere.
    return @('--accept-package-agreements', '--accept-source-agreements', '--disable-interactivity', '--source', 'winget')
}

function Get-WingetArgsForMode {
    param([string]$ModeName, [string]$PackageId, [string]$ScopeName)
    $common = Get-CommonWingetArgs
    switch ($ModeName) {
        'upgrade_all' {
            return @('upgrade', '--all', '--silent', '--include-unknown') + $common
        }
        'install' {
            return @('install', '--id', $PackageId, '--exact', '--silent', '--scope', $ScopeName) + $common
        }
        'upgrade_pkg' {
            return @('upgrade', '--id', $PackageId, '--exact', '--silent', '--include-unknown') + $common
        }
    }
    return $null
}

function Remove-ScopeArg {
    # Returns a copy of the argument list without '--scope <value>'.
    param([string[]]$WingetArgs)
    $newArgs = New-Object System.Collections.ArrayList
    $i = 0
    while ($i -lt $WingetArgs.Count) {
        if ($WingetArgs[$i] -eq '--scope') {
            $i = $i + 2   # skip the flag and its value
            continue
        }
        [void]$newArgs.Add($WingetArgs[$i])
        $i = $i + 1
    }
    return @($newArgs)
}

# ============================================================================
# MAIN - returns the wrapper exit code (0 success, 1 failure).
# ============================================================================
function Invoke-Main {
    # Ensure the log directory exists (never fatal).
    try {
        if (-not (Test-Path -LiteralPath $Script:LogDir)) {
            [void](New-Item -Path $Script:LogDir -ItemType Directory -Force -ErrorAction SilentlyContinue)
        }
    } catch { }

    Write-Log ('=' * 60)
    Write-Log ("winget_updater starting: Mode={0} PkgId={1} Scope={2} KillProcesses={3} Notify={4} JobId={5} TimeoutSec={6}" -f $Mode, $PkgId, $Scope, $KillProcesses, $Notify, $JobId, $TimeoutSec)

    # ---- Parameter validation ------------------------------------------------
    if (($Mode -eq 'install' -or $Mode -eq 'upgrade_pkg') -and -not $PkgId) {
        Write-Log "ERROR: Mode install/upgrade_pkg requires -PkgId"
        Write-HistoryLog ("{0} MODE={1} PKG_ID= JOB={2} RESULT=0xFFFFFFFF SUMMARY=parameter error: -PkgId missing" -f (Get-Date).ToString('yyyy-MM-dd HH:mm:ss'), $Mode, $JobId)
        return 1
    }

    # ---- Resolve winget (WAU method, direct invocation as SYSTEM) ------------
    $winget = Get-WingetCmd
    if ($null -eq $winget) {
        Write-Log 'ERROR: winget.exe not found (Microsoft.DesktopAppInstaller_* under C:\Program Files\WindowsApps); cannot run on this machine (LTSC/Server SKU without App Installer?)'
        Write-HistoryLog ("{0} MODE={1} PKG_ID={2} JOB={3} RESULT=0xFFFFFFFF SUMMARY=winget.exe not found" -f (Get-Date).ToString('yyyy-MM-dd HH:mm:ss'), $Mode, $PkgId, $JobId)
        return 1
    }
    Write-Log ("winget resolved: " + $winget)

    # ---- Kill configured processes --------------------------------------------
    Stop-ConfiguredProcesses -ProcessCsv $KillProcesses

    # ---- Run winget (install retries once without --scope) -------------------
    $wingetArgs = Get-WingetArgsForMode -ModeName $Mode -PackageId $PkgId -ScopeName $Scope
    if ($null -eq $wingetArgs) {
        Write-Log ("ERROR: unknown mode: " + $Mode)
        return 1
    }

    $attempt = 0
    $maxAttempts = 1
    if ($Mode -eq 'install') { $maxAttempts = 2 }

    $exitInfo = $null
    $timedOut = $false
    while ($true) {
        $attempt = $attempt + 1
        $cmdLine = ('"{0}" {1}' -f $winget, ($wingetArgs -join ' '))
        Write-Log ("attempt {0}/{1}, command line: {2}" -f $attempt, $maxAttempts, $cmdLine)

        $capture = Invoke-WingetCapture -WingetExe $winget -WingetArgs $wingetArgs -CallTimeoutSec $TimeoutSec

        if ($capture.TimedOut) {
            $timedOut = $true
            Write-Log ("winget timed out after {0} s and was killed" -f $TimeoutSec)
            # Log whatever was captured before the kill (partial progress).
            Write-LogTail -Label 'STDOUT' -Text $capture.Output
            Write-LogTail -Label 'STDERR' -Text $capture.Error
            break
        }
        if (-not $capture.Started) {
            Write-Log 'winget could not be started'
            Write-LogTail -Label 'STDOUT' -Text $capture.Output
            Write-LogTail -Label 'STDERR' -Text $capture.Error
            $exitInfo = [pscustomobject]@{ Hex = '0xFFFFFFFF'; Result = 'FAILURE'; Meaning = 'winget could not be started' }
            break
        }

        $exitInfo = Resolve-WingetExitCode -Code $capture.ExitCode
        Write-Log ("winget exit code: {0} ({1}) -> {2}: {3}" -f $capture.ExitCode, $exitInfo.Hex, $exitInfo.Result, $exitInfo.Meaning)

        # Log stdout / stderr tails for post-mortem.
        Write-LogTail -Label 'STDOUT' -Text $capture.Output
        Write-LogTail -Label 'STDERR' -Text $capture.Error

        if ($exitInfo.Result -eq 'SUCCESS') { break }

        # install only: if the run failed while --scope was present, retry once
        # without --scope (scope may not be applicable to this package).
        if ($Mode -eq 'install' -and $attempt -lt $maxAttempts) {
            $hasScope = $false
            foreach ($a in $wingetArgs) { if ($a -eq '--scope') { $hasScope = $true } }
            if ($hasScope) {
                Write-Log ("install failed with --scope {0}; retrying once without --scope" -f $Scope)
                $wingetArgs = Remove-ScopeArg -WingetArgs $wingetArgs
                continue
            }
        }
        break
    }

    if ($timedOut) {
        $exitInfo = [pscustomobject]@{ Hex = '0xFFFFFFFF'; Result = 'FAILURE'; Meaning = ("winget timed out after " + $TimeoutSec + " s") }
    }
    if ($null -eq $exitInfo) {
        $exitInfo = [pscustomobject]@{ Hex = '0xFFFFFFFF'; Result = 'FAILURE'; Meaning = 'no winget result' }
    }

    # ---- Result / exit code ---------------------------------------------------
    $summary = ("{0}{1} [{2}] winget exit code {3} ({4})" -f $Mode, $(if ($PkgId) { ' ' + $PkgId } else { '' }), $exitInfo.Result, $exitInfo.Hex, $exitInfo.Meaning)
    $wrapperExit = 1
    if ($exitInfo.Result -eq 'SUCCESS') { $wrapperExit = 0 }

    $resultLine = ("RESULT={0} SUMMARY={1}" -f $exitInfo.Hex, $summary)
    Write-Log $resultLine
    Write-HistoryLog ("{0} MODE={1} PKG_ID={2} JOB={3} {4}" -f (Get-Date).ToString('yyyy-MM-dd HH:mm:ss'), $Mode, $PkgId, $JobId, $resultLine)

    Write-Log ("winget_updater finished: {0}" -f $summary)
    return $wrapperExit
}

# ============================================================================
# Entry point
# ============================================================================
$wrapperExitCode = 1
try {
    $wrapperExitCode = Invoke-Main
} catch {
    try {
        Write-Log ("UNEXPECTED ERROR: " + $_.Exception.Message)
        Write-HistoryLog ("{0} MODE={1} PKG_ID={2} JOB={3} RESULT=0xFFFFFFFF SUMMARY=unexpected error: {4}" -f (Get-Date).ToString('yyyy-MM-dd HH:mm:ss'), $Mode, $PkgId, $JobId, $_.Exception.Message)
    } catch { }
    $wrapperExitCode = 1
}
exit $wrapperExitCode
