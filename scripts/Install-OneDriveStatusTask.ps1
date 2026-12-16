<#
.SYNOPSIS
    Installe le collecteur OneDrive Status sur le poste (à exécuter en SYSTEM ou administrateur).

.DESCRIPTION
    - Copie Send-OneDriveStatus.ps1 dans C:\ProgramData\OneDriveStatus
    - Écrit config.json (URL GLPI + jetons), lisible uniquement par SYSTEM et les administrateurs
    - Crée la tâche planifiée "OneDriveStatus" exécutée en SYSTEM :
        * à chaque ouverture de session (après 10 min, le temps que OneDrive démarre)
        * toutes les N heures
    Idempotent : peut être relancé pour mettre à jour le script ou les jetons.

    Utilisable depuis un paquet de déploiement GLPI (GLPI Agent), un script de démarrage GPO
    ou un script de plateforme Intune (contexte système).

.EXAMPLE
    powershell.exe -ExecutionPolicy Bypass -File Install-OneDriveStatusTask.ps1 `
        -GlpiUrl https://glpi.local -AppToken xxx -UserToken yyy -Source glpi-agent -RunNow

.EXAMPLE
    powershell.exe -ExecutionPolicy Bypass -File Install-OneDriveStatusTask.ps1 -Uninstall
#>
[CmdletBinding()]
param(
    # Intune ne transmet pas de paramètres : renseignez ces valeurs par défaut avant de charger le script.
    [string]$GlpiUrl = '',
    [string]$AppToken = '',
    [string]$UserToken = '',
    [string]$ApiPath = '/apirest.php',
    [string]$Source = 'scheduled-task',
    [ValidateRange(1, 24)]
    [int]$IntervalHours = 2,
    [switch]$RunNow,
    [switch]$Uninstall
)

$ErrorActionPreference = 'Stop'
$TaskName   = 'OneDriveStatus'
$InstallDir = Join-Path $env:ProgramData 'OneDriveStatus'
$ScriptDest = Join-Path $InstallDir 'Send-OneDriveStatus.ps1'
$ConfigPath = Join-Path $InstallDir 'config.json'

if ($Uninstall) {
    Unregister-ScheduledTask -TaskName $TaskName -Confirm:$false -ErrorAction SilentlyContinue
    if (Test-Path $InstallDir) { Remove-Item $InstallDir -Recurse -Force }
    Write-Output 'OneDriveStatus désinstallé.'
    exit 0
}

if (-not $GlpiUrl -or -not $UserToken) {
    Write-Error 'Paramètres -GlpiUrl et -UserToken obligatoires.'
    exit 1
}

# 1. Dossier avec ACL restreinte (les jetons ne doivent pas être lisibles par les utilisateurs)
if (-not (Test-Path $InstallDir)) { New-Item -ItemType Directory -Path $InstallDir -Force | Out-Null }
$acl = New-Object System.Security.AccessControl.DirectorySecurity
$acl.SetAccessRuleProtection($true, $false)
foreach ($sid in 'S-1-5-18', 'S-1-5-32-544') {   # SYSTEM, Administrateurs
    $id = New-Object System.Security.Principal.SecurityIdentifier($sid)
    $rule = New-Object System.Security.AccessControl.FileSystemAccessRule(
        $id, 'FullControl', 'ContainerInherit,ObjectInherit', 'None', 'Allow')
    $acl.AddAccessRule($rule)
}
Set-Acl -Path $InstallDir -AclObject $acl

# 2. Script de collecte (et OneDriveLib.dll s'il est fourni)
Copy-Item -Path (Join-Path $PSScriptRoot 'Send-OneDriveStatus.ps1') -Destination $ScriptDest -Force
$lib = Join-Path $PSScriptRoot 'OneDriveLib.dll'
if (Test-Path $lib) { Copy-Item $lib -Destination $InstallDir -Force }

# 3. Configuration
$cfg = [ordered]@{ GlpiUrl = $GlpiUrl; AppToken = $AppToken; UserToken = $UserToken; ApiPath = $ApiPath }
ConvertTo-Json -InputObject $cfg | Set-Content -Path $ConfigPath -Encoding UTF8

# 4. Tâche planifiée en SYSTEM
$arguments = "-NoProfile -NonInteractive -ExecutionPolicy Bypass -WindowStyle Hidden -File `"$ScriptDest`" -Mode System -Source $Source -RandomDelaySeconds 300"
$action = New-ScheduledTaskAction -Execute 'powershell.exe' -Argument $arguments

$logon = New-ScheduledTaskTrigger -AtLogOn
$logon.Delay = 'PT10M'
$repeat = New-ScheduledTaskTrigger -Once -At (Get-Date).Date.AddMinutes(5) `
    -RepetitionInterval (New-TimeSpan -Hours $IntervalHours)
# Répétition sans fin : on retire la durée (compatible Windows 10/11)
$repeat.Repetition.Duration = ''

$principal = New-ScheduledTaskPrincipal -UserId 'S-1-5-18' -LogonType ServiceAccount -RunLevel Highest
$settings  = New-ScheduledTaskSettingsSet -StartWhenAvailable -DontStopIfGoingOnBatteries -AllowStartIfOnBatteries `
    -ExecutionTimeLimit (New-TimeSpan -Minutes 15) -MultipleInstances IgnoreNew

Register-ScheduledTask -TaskName $TaskName -Action $action -Trigger @($logon, $repeat) `
    -Principal $principal -Settings $settings -Force | Out-Null

Write-Output "Tâche planifiée '$TaskName' installée (toutes les $IntervalHours h + ouverture de session)."

if ($RunNow) {
    Start-ScheduledTask -TaskName $TaskName
    Write-Output 'Première collecte lancée.'
}
exit 0
