<#
 =============================================================================
  OCS INVENTORY PLUGINS - winget_manager
  Inventory collector: emits the WINGET_STATUS / WINGET_PACKAGES /
  WINGET_UPDATES XML sections (docs/SPEC.md section 1) on stdout, merged
  into the inventory XML by the OCS Windows agent.
  GPLv2 (c) winget_manager contributors
  Runs as SYSTEM; winget is resolved via the Winget-AutoUpdate method
  (https://github.com/Romanitho/Winget-AutoUpdate): direct invocation of the
  newest winget.exe under C:\Program Files\WindowsApps - the documented
  workaround for winget failing as SYSTEM with 0xC0000135.
 =============================================================================
 #>

param(
    # Overall wall-clock budget (seconds) for ALL winget invocations combined.
    # Soft target is 30 s per inventory; the default leaves headroom for slow
    # machines. Deploy with -TimeoutSec 30 for a strict budget.
    [int]$TimeoutSec = 60
)

# ============================================================================
# Preferences / script state
# ============================================================================
$ErrorActionPreference = 'Stop'    # everything is wrapped in try/catch below
$Script:LogDir  = Join-Path $env:ProgramData 'OCSInventory-Agent\winget\log'
$Script:LogFile = Join-Path $Script:LogDir 'winget_inventory.log'

# ============================================================================
# Logging - machine-local file only, never stdout, never throws.
# ============================================================================
function Write-Log {
    param([string]$Message)
    try {
        # This function must never propagate errors.
        $ErrorActionPreference = 'Continue'
        if (-not (Test-Path -LiteralPath $Script:LogDir)) {
            [void](New-Item -Path $Script:LogDir -ItemType Directory -Force -ErrorAction SilentlyContinue)
        }
        $line = ('{0} {1}' -f (Get-Date).ToString('yyyy-MM-dd HH:mm:ss'), $Message)
        Add-Content -LiteralPath $Script:LogFile -Value $line -Encoding UTF8 -ErrorAction SilentlyContinue
    } catch { }
}

# ============================================================================
# XML helpers
# ============================================================================
function Get-EscapedXml {
    # Escapes & < > " ' exactly as required by docs/SPEC.md section 1.
    param([string]$Value)
    if ($null -eq $Value) { return '' }
    return $Value.Replace('&', '&amp;').Replace('<', '&lt;').Replace('>', '&gt;').Replace('"', '&quot;').Replace("'", '&apos;')
}

function Get-XmlField {
    # Escapes a value and truncates the ESCAPED result to $MaxLength without
    # ever cutting inside an XML entity (so the emitted XML stays valid and
    # the server-side varchar(N) limits are respected).
    param([string]$Value, [int]$MaxLength)
    $escaped = Get-EscapedXml $Value
    if ($escaped.Length -le $MaxLength) { return $escaped }
    $cut = $escaped.Substring(0, $MaxLength)
    # If the cut landed inside an entity ("...&am"), drop the partial entity.
    $cut = $cut -replace '&[A-Za-z]{0,5}$', ''
    return $cut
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
# braille spinners), ANSI escape sequences, control characters, zero-width
# and BOM characters that winget mixes into redirected output.
# ============================================================================
function Get-CleanText {
    param([string]$Text)
    if ($null -eq $Text) { return '' }
    $t = $Text
    $t = $t -replace '\x1B\[[0-9;?]*[A-Za-z]', ''      # ANSI escape sequences
    $t = $t -replace '[\x00-\x08\x0B\x0C\x0E-\x1F]', '' # control chars (keep TAB CR LF)
    $t = $t -replace '[\uFEFF\u200B\u200E\u200F\u00AD]', '' # BOM / zero-width / soft hyphen
    $t = $t -replace '[\u2500-\u257F]', ''               # box drawing (progress bars)
    $t = $t -replace '[\u2580-\u259F]', ''               # block elements (progress bars)
    $t = $t -replace '[\u2800-\u28FF]', ''               # braille spinner glyphs
    return $t
}

# ============================================================================
# Winget invocation with output capture and hard timeout.
# Runs winget via Start-Process with -RedirectStandardOutput/-RedirectStandard
# Error to temp files (sidesteps console encoding issues) and enforces the
# timeout with WaitForExit($CallTimeoutSec * 1000); the process is killed on
# timeout.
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
        # Start-Process itself failed; caller sees Started=$false / empty output.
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
        if ($null -ne $proc) { try { $proc.Dispose() } catch { } }
    }
    return $result
}

# ============================================================================
# Best-effort winget version string (v1.8.1911 -> 1.8.1911).
# ============================================================================
function Get-WingetVersionString {
    param([string]$WingetExe, [int]$CallTimeoutSec)
    $capture = Invoke-WingetCapture -WingetExe $WingetExe -WingetArgs @('--version') -CallTimeoutSec $CallTimeoutSec
    if ($capture.TimedOut) {
        throw New-Object System.TimeoutException('winget --version timed out')
    }
    if (-not $capture.Started) { return '' }
    $text = Get-CleanText $capture.Output
    foreach ($line in ($text -split '\r?\n')) {
        $l = $line.Trim()
        if ($l) { return ($l -replace '^[Vv]', '') }
    }
    return ''
}

# ============================================================================
# Installed packages via "winget export" (JSON, robust UTF-8/UTF-16 read).
# ============================================================================
function Get-InstalledPackages {
    param([string]$WingetExe, [int]$CallTimeoutSec)
    $packages = @()
    $exportFile = [System.IO.Path]::GetTempFileName()
    try {
        $capture = Invoke-WingetCapture -WingetExe $WingetExe -WingetArgs @('export', '-o', $exportFile, '--accept-source-agreements', '--disable-interactivity', '--source', 'winget') -CallTimeoutSec $CallTimeoutSec
        if ($capture.TimedOut) {
            throw New-Object System.TimeoutException('winget export timed out')
        }
        try { Write-Log ("winget export exit code: " + $capture.ExitCode) } catch { }
        if (-not (Test-Path -LiteralPath $exportFile)) {
            try { Write-Log 'winget export produced no file' } catch { }
            return $packages
        }
        $raw = Read-CapturedText -Path $exportFile
        if (-not $raw) {
            try { Write-Log 'winget export file is empty' } catch { }
            return $packages
        }
        $json = $null
        try {
            $json = $raw | ConvertFrom-Json
        } catch {
            try { Write-Log ("winget export JSON parse failed: " + $_.Exception.Message) } catch { }
            return $packages
        }
        if ($null -eq $json -or $null -eq $json.Packages) {
            try { Write-Log 'winget export JSON contains no Packages array' } catch { }
            return $packages
        }
        foreach ($pkg in @($json.Packages)) {
            $id = ''
            $name = ''
            $version = ''
            if ($null -ne $pkg) {
                $id      = [string]$pkg.PackageIdentifier
                $name    = [string]$pkg.DisplayName
                $version = [string]$pkg.Version
            }
            if (-not $id) { continue }
            # winget export does not emit DisplayName (packages schema 2.0
            # carries PackageIdentifier + Version only): fall back to the id
            # so the NAME column is never empty.
            if (-not $name) { $name = $id }
            $packages += [pscustomobject]@{
                Id      = $id
                Name    = $name
                Version = $version
            }
        }
    } finally {
        try {
            if (Test-Path -LiteralPath $exportFile) {
                [void](Remove-Item -LiteralPath $exportFile -Force -ErrorAction SilentlyContinue)
            }
        } catch { }
    }
    return $packages
}

# ============================================================================
# Pending updates via "winget upgrade --include-unknown", parsed with REGEX
# (never fixed column offsets). Row shape (whitespace-separated columns):
#   Name Id Version Available [Source]
# The package Id is the token matching a dotted id pattern (winget source
# ids are always Publisher.Name); Available may be "Unknown". The optional
# trailing token is a source name (winget / msstore). The full-line anchor
# makes the token tiling unambiguous, and lazy matching on the name resolves
# names containing dotted or version-like tokens (e.g. "Microsoft Teams
# (work or school)" or ".NET 8.0.12 Runtime").
# ============================================================================
function Get-PendingUpdates {
    param([string]$WingetExe, [int]$CallTimeoutSec)
    $updates = @()

    $capture = Invoke-WingetCapture -WingetExe $WingetExe -WingetArgs @('upgrade', '--include-unknown', '--disable-interactivity', '--source', 'winget') -CallTimeoutSec $CallTimeoutSec
    if ($capture.TimedOut) {
        throw New-Object System.TimeoutException('winget upgrade timed out')
    }
    try { Write-Log ("winget upgrade exit code: " + $capture.ExitCode) } catch { }

    $text = Get-CleanText $capture.Output
    # Id must contain a dot; Version/Available must be single id/version tokens.
    $rowPattern = '^\s*(?<name>.+?)\s+(?<pkgid>[\w+.-]*\.[\w+.-]+)\s+(?<current>[\w+.-]+)\s+(?<available>[\w+.-]+)(?:\s+(?<source>\S+))?\s*$'

    foreach ($line in ($text -split '\r?\n')) {
        $l = $line.Trim()
        if (-not $l) { continue }
        # Separator lines (--- / box drawing residue).
        if ($l -match '^-{2,}$') { continue }
        # Header line(s) - English form; other locales are rejected by the
        # dotted-id requirement anyway.
        if ($l -match '^\s*Name\s+Id\s+Version\s+Available\b') { continue }
        # Trailing summary lines ("3 upgrades available." /
        # "N package(s) have version numbers that cannot be determined.").
        if ($l -match '^\d+\s+(upgrades?|packages?)\b') { continue }

        if ($l -match $rowPattern) {
            $id        = $Matches['pkgid']
            $name      = $Matches['name']
            $current   = $Matches['current']
            $available = $Matches['available']
            $isUnknown = 0
            if ($available -eq 'Unknown' -or $current -eq 'Unknown' -or -not $available) { $isUnknown = 1 }
            $updates += [pscustomobject]@{
                Id              = $id
                Name            = $name
                CurrentVersion  = $current
                AvailableVersion = $available
                IsUnknown       = $isUnknown
            }
        }
        # Lines that do not match the row shape are skipped silently.
    }
    return $updates
}

# ============================================================================
# Budget helper - remaining seconds of the overall $TimeoutSec wall clock.
# Used as the per-call cap so the whole script stays inside $TimeoutSec.
# ============================================================================
function Get-RemainingSeconds {
    param([datetime]$Start, [int]$BudgetSec)
    $r = [int]($BudgetSec - ((Get-Date) - $Start).TotalSeconds)
    if ($r -lt 0) { $r = 0 }
    return $r
}

# ============================================================================
# MAIN
# ============================================================================
$lastSeen     = (Get-Date).ToString('yyyy-MM-dd HH:mm:ss')
$supported    = 0
$wingetVersion = ''
$packageRows  = @()
$updateRows   = @()

try {
    Write-Log 'winget_manager collector run starting'

    $startTime = Get-Date

    $winget = Get-WingetCmd
    if ($null -eq $winget) {
        Write-Log 'winget.exe not found (Microsoft.DesktopAppInstaller_* under WindowsApps) - SUPPORTED=0'
    } else {
        Write-Log ("winget resolved: " + $winget)

        $supported = 1

        # Best-effort version (max 10 s of the budget). A timeout here means
        # winget is not usable as SYSTEM on this machine: degrade fully
        # (SUPPORTED=0) via the outer catch. Any other failure of --version
        # is non-fatal (empty version, SUPPORTED stays 1).
        $cap = [Math]::Min(10, (Get-RemainingSeconds -Start $startTime -BudgetSec $TimeoutSec))
        try {
            $wingetVersion = Get-WingetVersionString -WingetExe $winget -CallTimeoutSec $cap
        } catch [System.TimeoutException] {
            throw
        } catch {
            Write-Log ("winget --version failed: " + $_.Exception.Message)
            $wingetVersion = ''
        }
        Write-Log ("winget version: " + $wingetVersion)

        # Installed packages.
        $cap = Get-RemainingSeconds -Start $startTime -BudgetSec $TimeoutSec
        $packageRows = Get-InstalledPackages -WingetExe $winget -CallTimeoutSec $cap
        Write-Log ("installed packages found: " + @($packageRows).Count)

        # Pending updates.
        $cap = Get-RemainingSeconds -Start $startTime -BudgetSec $TimeoutSec
        $updateRows = Get-PendingUpdates -WingetExe $winget -CallTimeoutSec $cap
        Write-Log ("pending updates found: " + @($updateRows).Count)
    }
} catch {
    # ANY failure degrades to SUPPORTED=0 with empty sections; never break
    # the inventory.
    try { Write-Log ("collector error, degrading to SUPPORTED=0: " + $_.Exception.Message) } catch { }
    $supported    = 0
    $wingetVersion = ''
    $packageRows  = @()
    $updateRows   = @()
}

# ============================================================================
# XML emission - the ONLY stdout output of this script.
# ============================================================================
$xml = New-Object System.Text.StringBuilder

[void]$xml.AppendLine('<WINGET_STATUS>')
[void]$xml.AppendLine(('  <SUPPORTED>{0}</SUPPORTED>' -f $supported))
[void]$xml.AppendLine(('  <WINGET_VERSION>{0}</WINGET_VERSION>' -f (Get-XmlField -Value $wingetVersion -MaxLength 64)))
[void]$xml.AppendLine(('  <LAST_SEEN>{0}</LAST_SEEN>' -f $lastSeen))
[void]$xml.AppendLine('</WINGET_STATUS>')

if (@($packageRows).Count -gt 0) {
    foreach ($p in $packageRows) {
        [void]$xml.AppendLine('<WINGET_PACKAGES>')
        [void]$xml.AppendLine(('  <PKG_ID>{0}</PKG_ID>' -f (Get-XmlField -Value $p.Id -MaxLength 255)))
        [void]$xml.AppendLine(('  <NAME>{0}</NAME>' -f (Get-XmlField -Value $p.Name -MaxLength 255)))
        [void]$xml.AppendLine(('  <VERSION>{0}</VERSION>' -f (Get-XmlField -Value $p.Version -MaxLength 128)))
        [void]$xml.AppendLine(('  <LAST_SEEN>{0}</LAST_SEEN>' -f $lastSeen))
        [void]$xml.AppendLine('</WINGET_PACKAGES>')
    }
} else {
    [void]$xml.AppendLine('<WINGET_PACKAGES/>')
}

if (@($updateRows).Count -gt 0) {
    foreach ($u in $updateRows) {
        [void]$xml.AppendLine('<WINGET_UPDATES>')
        [void]$xml.AppendLine(('  <PKG_ID>{0}</PKG_ID>' -f (Get-XmlField -Value $u.Id -MaxLength 255)))
        [void]$xml.AppendLine(('  <NAME>{0}</NAME>' -f (Get-XmlField -Value $u.Name -MaxLength 255)))
        [void]$xml.AppendLine(('  <CURRENT_VERSION>{0}</CURRENT_VERSION>' -f (Get-XmlField -Value $u.CurrentVersion -MaxLength 128)))
        [void]$xml.AppendLine(('  <AVAILABLE_VERSION>{0}</AVAILABLE_VERSION>' -f (Get-XmlField -Value $u.AvailableVersion -MaxLength 128)))
        [void]$xml.AppendLine(('  <IS_UNKNOWN>{0}</IS_UNKNOWN>' -f $u.IsUnknown))
        [void]$xml.AppendLine(('  <LAST_SEEN>{0}</LAST_SEEN>' -f $lastSeen))
        [void]$xml.AppendLine('</WINGET_UPDATES>')
    }
} else {
    [void]$xml.AppendLine('<WINGET_UPDATES/>')
}

$xmlText = $xml.ToString()
try { [Console]::OutputEncoding = [System.Text.Encoding]::UTF8 } catch { }
[Console]::WriteLine($xmlText)

exit 0
