#requires -Version 5.1
[CmdletBinding()]
param(
    [Parameter(Mandatory=$true)][ValidatePattern('^[a-f0-9]{40}$')][string]$SourceRevision,
    [string]$ConfigFile,
    [string]$TerminalPath
)
Set-StrictMode -Version Latest
$ErrorActionPreference = 'Stop'
$ProgressPreference = 'SilentlyContinue'
$BetaOrigin = 'https://lumiflowon-beta.onrender.com'
$SetupStage = 'Windows requirements'
$PayloadHashes = @{
    # Generated from reviewed bridge files; no secret is embedded here.
    'bridge.py' = '28d30b81462cddba4c5d13951a06e3f4b36bf80952db9eed119c8e712543e86e'
    'beta_start.py' = 'be8d61aaae64fadece0f31a50b939a5b2c5e0281a82acf8106b2efc93ce6993d'
    'requirements.txt' = 'ca0b5e08254ae5266dfd3a3fb6915496ed84350d01905766a88e049b1101a27d'
    'windows-constraints.txt' = '297ced8916ee73493f38b0f6fa239140e247e124be6b49f9aa9af287245440fd'
}

function Protect-PrivateDirectory([string]$Path) {
    if ((Get-Item -LiteralPath $Path).Attributes -band [IO.FileAttributes]::ReparsePoint) { throw 'Unsafe directory.' }
    $security = Get-Acl -LiteralPath $Path
    $security.SetAccessRuleProtection($true, $false)
    $sid = [Security.Principal.WindowsIdentity]::GetCurrent().User
    # Preserve the existing owner: setting an owner unnecessarily requires WRITE_OWNER.
    foreach ($existingRule in @($security.Access)) {
        [void]$security.RemoveAccessRuleSpecific($existingRule)
    }
    $inherit = [Security.AccessControl.InheritanceFlags]::ContainerInherit -bor [Security.AccessControl.InheritanceFlags]::ObjectInherit
    foreach ($identity in @($sid, (New-Object Security.Principal.SecurityIdentifier('S-1-5-18')))) {
        $rule = New-Object Security.AccessControl.FileSystemAccessRule($identity, 'FullControl', $inherit, 'None', 'Allow')
        $security.AddAccessRule($rule)
    }
    Set-Acl -LiteralPath $Path -AclObject $security
}

function Protect-PrivateFile([string]$Path) {
    if ((Get-Item -LiteralPath $Path).Attributes -band [IO.FileAttributes]::ReparsePoint) { throw 'Unsafe file.' }
    $security = Get-Acl -LiteralPath $Path
    $security.SetAccessRuleProtection($true, $false)
    $sid = [Security.Principal.WindowsIdentity]::GetCurrent().User
    # Preserve the existing owner: setting an owner unnecessarily requires WRITE_OWNER.
    foreach ($existingRule in @($security.Access)) {
        [void]$security.RemoveAccessRuleSpecific($existingRule)
    }
    foreach ($identity in @($sid, (New-Object Security.Principal.SecurityIdentifier('S-1-5-18')))) {
        $security.AddAccessRule((New-Object Security.AccessControl.FileSystemAccessRule($identity, 'FullControl', 'Allow')))
    }
    Set-Acl -LiteralPath $Path -AclObject $security
}

function Select-PrivateFile([string]$Title, [string]$Filter) {
    Add-Type -AssemblyName System.Windows.Forms
    $dialog = New-Object System.Windows.Forms.OpenFileDialog
    try {
        $dialog.Title = $Title
        $dialog.Filter = $Filter
        $dialog.CheckFileExists = $true
        if ($dialog.ShowDialog() -ne [Windows.Forms.DialogResult]::OK) { throw 'Selection cancelled.' }
        return $dialog.FileName
    } finally { $dialog.Dispose() }
}

function Find-Python {
    $candidates = New-Object System.Collections.Generic.List[string]
    foreach ($version in @('313', '312', '311')) {
        $candidates.Add((Join-Path $env:LOCALAPPDATA "Programs\Python\Python$version\python.exe"))
        if ($env:ProgramFiles) { $candidates.Add((Join-Path $env:ProgramFiles "Python$version\python.exe")) }
    }
    foreach ($tag in @('-3.13', '-3.12', '-3.11')) {
        if (Get-Command py.exe -ErrorAction SilentlyContinue) {
            try {
                $candidate = & py.exe $tag -I -c "import sys,struct; assert struct.calcsize('P')==8; print(sys.executable)" 2>$null
                if ($LASTEXITCODE -eq 0 -and $candidate) { $candidates.Add([string]$candidate) }
            } catch { }
        }
    }
    foreach ($path in $candidates | Select-Object -Unique) {
        if (Test-Path -LiteralPath $path -PathType Leaf) {
            try {
                & $path -I -c "import sys,struct; assert struct.calcsize('P')==8 and (3,11)<=sys.version_info[:2]<=(3,13)" 2>$null
                if ($LASTEXITCODE -eq 0) { return $path }
            } catch { }
        }
    }
    return $null
}

function Find-Terminal([string]$Preferred) {
    if ($Preferred) {
        if (Test-Path -LiteralPath $Preferred -PathType Leaf) { return (Get-Item -LiteralPath $Preferred).FullName }
    }
    $paths = New-Object System.Collections.Generic.List[string]
    foreach ($process in @(Get-Process terminal64 -ErrorAction SilentlyContinue)) {
        try { if ($process.Path) { $paths.Add($process.Path) } } catch { }
    }
    foreach ($root in @($env:ProgramFiles, ${env:ProgramFiles(x86)}, (Join-Path $env:LOCALAPPDATA 'Programs'))) {
        if ($root -and (Test-Path -LiteralPath $root)) {
            foreach ($directory in @(Get-ChildItem -LiteralPath $root -Directory -ErrorAction SilentlyContinue)) {
                $path = Join-Path $directory.FullName 'terminal64.exe'
                if (Test-Path -LiteralPath $path -PathType Leaf) { $paths.Add($path) }
            }
        }
    }
    foreach ($key in @('HKCU:\Software\Microsoft\Windows\CurrentVersion\Uninstall\*','HKLM:\Software\Microsoft\Windows\CurrentVersion\Uninstall\*')) {
        foreach ($item in @(Get-ItemProperty $key -ErrorAction SilentlyContinue)) {
            if ($item.PSObject.Properties['InstallLocation'] -and $item.InstallLocation) {
                $path = Join-Path $item.InstallLocation 'terminal64.exe'
                if (Test-Path -LiteralPath $path -PathType Leaf) { $paths.Add($path) }
            }
        }
    }
    $unique = @($paths | Select-Object -Unique)
    if ($unique.Count -eq 1) { return $unique[0] }
    return (Select-PrivateFile 'Select the dedicated broker-demo MT5 terminal64.exe (not your real trading instance)' 'MT5 terminal|terminal64.exe')
}

try {
    if ([Environment]::OSVersion.Platform -ne [PlatformID]::Win32NT -or -not [Environment]::Is64BitOperatingSystem) { throw '64-bit Windows required.' }
    [Net.ServicePointManager]::SecurityProtocol = [Net.ServicePointManager]::SecurityProtocol -bor [Net.SecurityProtocolType]::Tls12
    $SetupStage = 'private folder path'
    if (-not $env:LOCALAPPDATA) { throw 'Local application data unavailable.' }
    $install = Join-Path $env:LOCALAPPDATA 'LumiFlowOn\MT5Beta'
    $SetupStage = 'private folder creation'
    if (-not (Test-Path -LiteralPath $install)) {
        New-Item -ItemType Directory -Path $install | Out-Null
    }
    if (-not (Get-Item -LiteralPath $install).PSIsContainer) { throw 'Private path is not a directory.' }
    $SetupStage = 'private folder permissions'
    Protect-PrivateDirectory $install
    $SetupStage = 'private Beta configuration'
    $destination = Join-Path $install 'connector.json'
    if (-not $ConfigFile) {
        if (Test-Path -LiteralPath $destination) { $ConfigFile = $destination }
        else { $ConfigFile = Select-PrivateFile 'Select the authorized PRIVATE BETA connector JSON; never a Production file' 'Private connector|*.json' }
    }
    $ConfigFile = (Resolve-Path -LiteralPath $ConfigFile).Path
    Protect-PrivateFile $ConfigFile
    $config = [IO.File]::ReadAllText($ConfigFile) | ConvertFrom-Json
    $names = @($config.PSObject.Properties.Name | Sort-Object)
    if (($names -join ',') -ne 'connector_id,origin,secret,terminal_path') { throw 'Unexpected configuration keys.' }
    $uri = [Uri]$config.origin
    if ($config.origin.TrimEnd('/') -cne $BetaOrigin -or -not $uri.IsDefaultPort -or $uri.UserInfo -or $uri.Query -or $uri.Fragment -or $uri.AbsolutePath -ne '/') { throw 'Only the exact isolated Beta origin is permitted.' }
    $parsedGuid = [Guid]::Empty
    if (-not [Guid]::TryParse([string]$config.connector_id, [ref]$parsedGuid) -or $config.secret -cnotmatch '^[a-f0-9]{64}$') { throw 'Invalid private connector.' }
    $SetupStage = 'official MT5 terminal detection/signature'
    if (-not $TerminalPath) { $TerminalPath = [string]$config.terminal_path }
    $TerminalPath = Find-Terminal $TerminalPath
    if ([IO.Path]::GetFileName($TerminalPath) -ine 'terminal64.exe') { throw 'MT5 64-bit terminal required.' }
    $signature = Get-AuthenticodeSignature -LiteralPath $TerminalPath
    if ($signature.Status -ne 'Valid' -or -not $signature.SignerCertificate -or $signature.SignerCertificate.Subject -notmatch 'MetaQuotes') { throw 'Use the official digitally signed MT5 terminal.' }
    Write-Host 'Detected a signed MT5 terminal. Use a dedicated broker-demo investor instance; the bridge never places or closes trades.'
    $config.terminal_path = $TerminalPath
    [IO.File]::WriteAllText($destination, ($config | ConvertTo-Json -Compress), (New-Object Text.UTF8Encoding($false)))
    Protect-PrivateFile $destination
    Remove-Variable config -ErrorAction SilentlyContinue
    $SetupStage = 'verified bridge source download'
    $base = "https://raw.githubusercontent.com/jasmeet47/leobot-mlm/$SourceRevision/bridge/mt5"
    foreach ($name in $PayloadHashes.Keys) {
        $target = Join-Path $install $name
        $temporary = Join-Path $install ([Guid]::NewGuid().ToString() + '.download')
        try {
            Invoke-WebRequest -UseBasicParsing -Uri "$base/$name" -OutFile $temporary -MaximumRedirection 0
            if ((Get-FileHash -LiteralPath $temporary -Algorithm SHA256).Hash.ToLowerInvariant() -cne $PayloadHashes[$name]) { throw 'Source integrity verification failed.' }
            Move-Item -LiteralPath $temporary -Destination $target -Force
        } finally { if (Test-Path -LiteralPath $temporary) { Remove-Item -LiteralPath $temporary -Force } }
    }
    $SetupStage = 'Python installation'
    $python = Find-Python
    if (-not $python) {
        if (-not (Get-Command winget.exe -ErrorAction SilentlyContinue)) { throw 'Install Microsoft App Installer/winget or supported 64-bit Python first.' }
        Write-Host 'Installing official free Python 3.13 for this Windows user.'
        & winget.exe install --id Python.Python.3.13 --exact --source winget --scope user --silent --accept-package-agreements --accept-source-agreements
        if ($LASTEXITCODE -ne 0) { throw 'Python installation failed.' }
        $python = Find-Python
        if (-not $python) { throw 'A compatible Python runtime was not detected.' }
    }
    $SetupStage = 'private SDK environment installation'
    $venv = Join-Path $install '.venv'
    & $python -I -m venv $venv
    if ($LASTEXITCODE -ne 0) { throw 'Virtual environment creation failed.' }
    $runtime = Join-Path $venv 'Scripts\python.exe'
    & $runtime -I -m pip --isolated install --quiet --only-binary=:all: --index-url https://pypi.org/simple -r (Join-Path $install 'requirements.txt') -c (Join-Path $install 'windows-constraints.txt')
    if ($LASTEXITCODE -ne 0) { throw 'Official SDK dependency installation failed.' }
    Write-Host 'Private Beta configuration and dependencies ready. Keep Windows date/time automatic (NTP).'
    Write-Host 'In Beta Admin: click Test Connection, then Connect after a PASS. Do not change Production/public display settings.'
    Start-Process "$BetaOrigin/admin/mt5-live"
    $SetupStage = 'Beta bridge startup'
    & $runtime -I (Join-Path $install 'beta_start.py') --config $destination
    if ($LASTEXITCODE -ne 0) { throw 'Bridge startup failed.' }
} catch {
    # Only static metadata is safe: exception messages may contain private credentials.
    $safeType = $_.Exception.GetType().Name
    $safeLine = $_.InvocationInfo.ScriptLineNumber
    Write-Host ("Diagnostic: " + $safeType + "; installer line " + $safeLine + "; PowerShell " + $PSVersionTable.PSVersion.ToString()) -ForegroundColor Red
    Write-Host ("Setup stopped safely at: " + $SetupStage + ". Check that step in the setup guide. No password/token was printed.") -ForegroundColor Red
    exit 1
}
