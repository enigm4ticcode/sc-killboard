# Installs the app without questions, checks that it runs, and removes it again. The workflow runs this on a clean
# Windows. On a PC in use it also removes the settings of an app that was there before.
#
#   build\test-installer.ps1 SC-Killboard-Setup-1.0.0.exe [-Signed]
#
# With -Signed, for a release, it also checks that the installer and every program it installs carry a valid signature.
param([Parameter(Mandatory)] [string] $Installer, [switch] $Signed)

$ErrorActionPreference = 'Stop'
$name = 'SC Killboard'
$folder = "$env:LOCALAPPDATA\Programs\$name"
$log = "$env:LOCALAPPDATA\$name\app.log"
$uninstallKey = "HKCU:\Software\Microsoft\Windows\CurrentVersion\Uninstall\$name"

function Assert([bool] $isTrue, [string] $what) {
    if (-not $isTrue) {
        if (Test-Path $log) { Get-Content $log | Write-Host }
        throw "Failed: $what"
    }
    Write-Host "ok: $what"
}

# Waits for the program itself only: "Start-Process -Wait" would also wait for the app that the installer starts.
function Invoke-Program([string] $path, [string[]] $arguments, [int] $seconds) {
    $process = Start-Process $path $arguments -PassThru
    $null = $process.Handle # without it PowerShell forgets the exit code
    Assert $process.WaitForExit($seconds * 1000) "$(Split-Path $path -Leaf) $arguments ends"
    return $process.ExitCode
}

# The app's own process and every process it started, such as the browser processes that draw its window.
function Get-Family([int] $id) {
    $all = Get-CimInstance Win32_Process
    $ids = @($id)
    do {
        $more = @($all | Where-Object { $ids -contains $_.ParentProcessId -and $ids -notcontains $_.ProcessId } | ForEach-Object { [int] $_.ProcessId })
        $ids += $more
    } while ($more.Count -gt 0)
    return @(Get-Process -Id $ids -ErrorAction SilentlyContinue)
}
function Show-Cost([string] $when, [object[]] $family) {
    $memory = [int] (($family | Measure-Object WorkingSet64 -Sum).Sum / 1MB)
    $own = [int] (($family | Measure-Object PrivateMemorySize64 -Sum).Sum / 1MB)
    $cpu = [math]::Round(($family | Measure-Object CPU -Sum).Sum, 2)
    Write-Host "COST ${when}: $($family.Count) processes ($(($family.ProcessName | Sort-Object -Unique) -join ', ')), $memory MB in memory, $own MB of it its own, $cpu CPU seconds since the start"
}

Add-Type -Namespace Native -Name Windows -MemberDefinition @'
public delegate bool Each(System.IntPtr window, System.IntPtr parameter);
[DllImport("user32.dll")] public static extern bool EnumWindows(Each each, System.IntPtr parameter);
[DllImport("user32.dll")] public static extern uint GetWindowThreadProcessId(System.IntPtr window, out uint process);
[DllImport("user32.dll")] public static extern bool IsWindowVisible(System.IntPtr window);
[DllImport("user32.dll", CharSet = CharSet.Unicode)] public static extern int GetWindowText(System.IntPtr window, System.Text.StringBuilder text, int count);
[DllImport("user32.dll", CharSet = CharSet.Unicode)] public static extern int GetClassName(System.IntPtr window, System.Text.StringBuilder text, int count);
[DllImport("ntdll.dll")] public static extern int NtSuspendProcess(System.IntPtr process);
'@

# Says what there is when the window is missing, so that the reason can be found from here.
function Show-Windows([object[]] $family) {
    $ids = @($family | ForEach-Object { [uint32] $_.Id })
    $family | ForEach-Object { Write-Host "  process $($_.Id) $($_.ProcessName) in session $($_.SessionId)" }
    Write-Host "  this script runs in session $((Get-Process -Id $PID).SessionId)"
    $each = [Native.Windows+Each] {
        param($window, $parameter)
        $owner = [uint32] 0
        $null = [Native.Windows]::GetWindowThreadProcessId($window, [ref] $owner)
        if ($ids -contains $owner) {
            $title = [System.Text.StringBuilder]::new(256)
            $class = [System.Text.StringBuilder]::new(256)
            $null = [Native.Windows]::GetWindowText($window, $title, 256)
            $null = [Native.Windows]::GetClassName($window, $class, 256)
            Write-Host "  window of process ${owner}: title '$title', class '$class', visible: $([Native.Windows]::IsWindowVisible($window))"
        }
        return $true
    }
    $null = [Native.Windows]::EnumWindows($each, [IntPtr]::Zero)
}

Assert ((Invoke-Program (Resolve-Path $Installer) '/S' 300) -eq 0) 'the installer reports success'
Assert (Test-Path "$folder\$name.exe") 'the app is installed'
Assert (Test-Path "$([Environment]::GetFolderPath('Programs'))\$name.lnk") 'the start menu has an entry'
Assert (Test-Path $uninstallKey) 'Windows lists the app'
Assert ((Get-ItemProperty $uninstallKey).Publisher -eq 'ENIGM4') 'Windows names who made it'
$size = [int] ((Get-ChildItem $folder -File | Measure-Object Length -Sum).Sum / 1KB)
$listed = (Get-ItemProperty $uninstallKey).EstimatedSize
Assert ([math]::Abs($listed - $size) -le 2) "Windows lists its size ($listed KB of $size KB)"
if ($Signed) {
    foreach ($program in (Resolve-Path $Installer).Path, "$folder\$name.exe", "$folder\uninstall.exe") {
        $status = (Get-AuthenticodeSignature $program).Status
        Assert ($status -eq 'Valid') "$(Split-Path $program -Leaf) has a valid signature (it is $status)"
    }
}

# The first start takes longest: the browser part of Windows sets itself up.
$running = @()
foreach ($i in 1..12) {
    Start-Sleep 5
    $running = @(Get-Process $name -ErrorAction SilentlyContinue)
    if ($running.Count -eq 1 -and $running[0].MainWindowTitle -eq $name) { break }
}
Assert ($running.Count -eq 1) 'the app runs after the installation'
if ($running[0].MainWindowTitle -ne $name) {
    Write-Host 'The window did not appear within a minute. What there is:'
    Show-Windows (Get-Family $running[0].Id)
}
Assert ($running[0].MainWindowTitle -eq $name) 'its window is open'
Assert (-not (Select-String -Path $log -Pattern 'level=ERROR', 'panic:', 'fatal error:' -Quiet)) 'its log has no errors'

# What the app costs the PC: first with its window, then the way it runs while somebody plays, without it.
Show-Cost 'with the window open' (Get-Family $running[0].Id)
Assert ($running[0].PriorityClass -eq 'BelowNormal') 'the app gives way to other programs'

Assert ($running[0].CloseMainWindow()) 'the window can be closed'
Start-Sleep 15
Assert (@(Get-Process $name -ErrorAction SilentlyContinue).Count -eq 1) 'the app keeps running without its window'
$family = Get-Family $running[0].Id
Show-Cost 'without the window' $family
Assert ($family.Count -eq 1) 'no browser process is left once the window is closed'
$before = (Get-Process -Id $running[0].Id).CPU
Start-Sleep 30
$used = [math]::Round((Get-Process -Id $running[0].Id).CPU - $before, 3)
Write-Host "COST in 30 quiet seconds without the window: $used CPU seconds"
Assert ($used -lt 1) 'the app is quiet when nothing happens'

Assert ((Invoke-Program "$folder\$name.exe" '--hidden' 30) -eq 0) 'a second copy gives way to the first'
Assert (@(Get-Process $name).Count -eq 1) 'one copy runs'

Assert ((Invoke-Program (Resolve-Path $Installer) '/S' 300) -eq 0) 'installing again over the running app works'
Start-Sleep 10
Assert (@(Get-Process $name -ErrorAction SilentlyContinue).Count -eq 1) 'the app runs again'

# An app that hangs can't close itself. The installer ends it and goes on.
$hanging = Get-Process $name
Assert ([Native.Windows]::NtSuspendProcess($hanging.Handle) -eq 0) 'the app hangs'
Assert ((Invoke-Program (Resolve-Path $Installer) '/S' 300) -eq 0) 'installing again over an app that hangs works'
Start-Sleep 10
$running = @(Get-Process $name -ErrorAction SilentlyContinue)
Assert ($running.Count -eq 1 -and $running[0].Id -ne $hanging.Id) 'a new copy of the app runs in its place'

# The uninstaller goes on from a copy of itself, so its end says nothing.
$null = Invoke-Program "$folder\uninstall.exe" '/S' 60
foreach ($i in 1..60) {
    if (-not (Test-Path $uninstallKey) -and -not (Test-Path "HKCU:\Software\$name")) { break }
    Start-Sleep 1
}
Start-Sleep 2
Assert (-not (Get-Process $name -ErrorAction SilentlyContinue)) 'the app has stopped'
foreach ($left in $folder, "$env:APPDATA\$name", "$env:LOCALAPPDATA\$name", "$([Environment]::GetFolderPath('Programs'))\$name.lnk",
    $uninstallKey, "HKCU:\Software\$name", "HKCU:\Software\Classes\AppUserModelId\$name") {
    Assert (-not (Test-Path $left)) "gone: $left"
}
$run = Get-ItemProperty 'HKCU:\Software\Microsoft\Windows\CurrentVersion\Run' -ErrorAction SilentlyContinue
Assert (-not ($run.PSObject.Properties.Name -contains 'SC-Killboard')) 'it no longer starts with Windows'
