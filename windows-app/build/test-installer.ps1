# Installs the app without questions, checks that it runs, and removes it again. The workflow runs this on a clean
# Windows. On a PC in use it also removes the settings of an app that was there before.
#
#   build\test-installer.ps1 SC-Killboard-Setup-1.0.0.exe
param([Parameter(Mandatory)] [string] $Installer)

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

Assert ((Invoke-Program (Resolve-Path $Installer) '/S' 300) -eq 0) 'the installer reports success'
Assert (Test-Path "$folder\$name.exe") 'the app is installed'
Assert (Test-Path "$([Environment]::GetFolderPath('Programs'))\$name.lnk") 'the start menu has an entry'
Assert (Test-Path $uninstallKey) 'Windows lists the app'

Start-Sleep 20
$running = @(Get-Process $name -ErrorAction SilentlyContinue)
Assert ($running.Count -eq 1) 'the app runs 20 seconds after the installation'
Assert ($running[0].MainWindowTitle -eq $name) 'its window is open'
Assert (-not (Select-String -Path $log -Pattern 'level=ERROR', 'panic:', 'fatal error:' -Quiet)) 'its log has no errors'
Write-Host "CPU seconds since the start: $($running[0].CPU), memory in MB: $([int] ($running[0].WorkingSet64 / 1MB))"

Assert ((Invoke-Program "$folder\$name.exe" '--hidden' 30) -eq 0) 'a second copy gives way to the first'
Assert (@(Get-Process $name).Count -eq 1) 'one copy runs'

Assert ((Invoke-Program (Resolve-Path $Installer) '/S' 300) -eq 0) 'installing again over the running app works'
Start-Sleep 10
Assert (@(Get-Process $name -ErrorAction SilentlyContinue).Count -eq 1) 'the app runs again'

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
