<#
.SYNOPSIS
    Collecte l'état du client OneDrive sur le poste et l'envoie au plugin GLPI "OneDrive Status".

.DESCRIPTION
    Modes d'exécution :
      - User   : lancé dans la session de l'utilisateur. Lit HKCU et le profil courant.
      - System : lancé en SYSTEM (tâche planifiée, GLPI Agent, Intune en contexte système).
                 Parcourt toutes les sessions ouvertes (ruches chargées dans HKEY_USERS).
      - Auto   : System si le script tourne en tant que SYSTEM, sinon User (par défaut).

    Le rapport est envoyé à l'API REST de GLPI (apirest.php), sur l'objet PluginOnedrivestatusReport,
    sous forme de JSON encodé en base64 (champ payload_b64).
    Compatible Windows PowerShell 5.1 et PowerShell 7.

.PARAMETER GlpiUrl
    URL de base de GLPI, par exemple https://glpi.mondomaine.local

.PARAMETER AppToken
    Jeton du client API (Configuration > Générale > API). Facultatif si le client API n'en exige pas.

.PARAMETER UserToken
    Jeton API du compte de service GLPI (droit "Rapports OneDrive (compte API)" : Créer).

.PARAMETER ConfigFile
    Fichier JSON {"GlpiUrl":..,"AppToken":..,"UserToken":..} utilisé pour les paramètres non fournis.
    Par défaut : C:\ProgramData\OneDriveStatus\config.json (créé par Install-OneDriveStatusTask.ps1).

.PARAMETER DryRun
    N'envoie rien : affiche le JSON collecté.

.EXAMPLE
    .\Send-OneDriveStatus.ps1 -DryRun

.EXAMPLE
    .\Send-OneDriveStatus.ps1 -GlpiUrl https://glpi.local -AppToken xxx -UserToken yyy -Verbose
#>
[CmdletBinding()]
param(
    [string]$GlpiUrl,
    [string]$ApiPath = '/apirest.php',
    [string]$AppToken,
    [string]$UserToken,
    [ValidateSet('Auto', 'User', 'System')]
    [string]$Mode = 'Auto',
    [string]$Source,
    [int]$RandomDelaySeconds = 0,
    [string]$OneDriveLibPath,
    [string]$ConfigFile = (Join-Path $env:ProgramData 'OneDriveStatus\config.json'),
    [switch]$DryRun
)

$ErrorActionPreference = 'Stop'
$ScriptVersion = '1.0.0'

# ---------------------------------------------------------------------------
# Correspondance des valeurs "SyncProgressState" de SyncDiagnostics.log.
# Ces codes ne sont pas documentés par Microsoft : la table reprend les valeurs
# couramment observées. La valeur brute est toujours visible dans GLPI
# (colonne "Valeur brute") pour compléter la table sur votre parc.
# ---------------------------------------------------------------------------
$SyncProgressStateMap = @{
    '0'        = 'uptodate'
    '42'       = 'uptodate'
    '16777216' = 'uptodate'
    '65536'    = 'paused'
    '8194'     = 'signedout'
    '1854'     = 'error'
    '12'       = 'error'
}

# --- Journal ---------------------------------------------------------------
$IsSystem = ([System.Security.Principal.WindowsIdentity]::GetCurrent().User.Value -eq 'S-1-5-18')
$LogDir = if ($IsSystem) { Join-Path $env:ProgramData 'OneDriveStatus' } else { Join-Path $env:LOCALAPPDATA 'OneDriveStatus' }
if (-not (Test-Path $LogDir)) { New-Item -ItemType Directory -Path $LogDir -Force | Out-Null }
$LogFile = Join-Path $LogDir 'collector.log'
if ((Test-Path $LogFile) -and ((Get-Item $LogFile).Length -gt 1MB)) { Remove-Item $LogFile -Force }

function Write-Log([string]$Message) {
    $line = '{0} {1}' -f (Get-Date -Format 'yyyy-MM-dd HH:mm:ss'), $Message
    Add-Content -Path $LogFile -Value $line -Encoding UTF8
    Write-Verbose $line
}

# --- Identification du poste ------------------------------------------------
function Get-ComputerIdentity {
    $bios = Get-CimInstance -ClassName Win32_BIOS -ErrorAction SilentlyContinue
    $csp  = Get-CimInstance -ClassName Win32_ComputerSystemProduct -ErrorAction SilentlyContinue
    $cs   = Get-CimInstance -ClassName Win32_ComputerSystem -ErrorAction SilentlyContinue
    [ordered]@{
        name   = $env:COMPUTERNAME
        serial = if ($bios) { "$($bios.SerialNumber)".Trim() } else { '' }
        uuid   = if ($csp)  { "$($csp.UUID)".Trim() } else { '' }
        domain = if ($cs)   { "$($cs.Domain)" } else { '' }
    }
}

# --- Utilitaires -------------------------------------------------------------
function Read-SharedFile([string]$Path) {
    # SyncDiagnostics.log est ouvert en écriture par OneDrive : lecture en partage
    $fs = [System.IO.File]::Open($Path, 'Open', 'Read', 'ReadWrite')
    try {
        $sr = New-Object System.IO.StreamReader($fs)
        return $sr.ReadToEnd()
    } finally {
        $fs.Dispose()
    }
}

function Get-OneDriveClientVersion([string]$RegRoot, [string]$LocalAppData) {
    try {
        $v = (Get-ItemProperty -Path "$RegRoot\Software\Microsoft\OneDrive" -Name Version -ErrorAction Stop).Version
        if ($v) { return "$v" }
    } catch {}
    foreach ($exe in @(
            (Join-Path $LocalAppData 'Microsoft\OneDrive\OneDrive.exe'),
            (Join-Path $env:ProgramFiles 'Microsoft OneDrive\OneDrive.exe'),
            (Join-Path ${env:ProgramFiles(x86)} 'Microsoft OneDrive\OneDrive.exe'))) {
        if ($exe -and (Test-Path $exe)) {
            return "$((Get-Item $exe).VersionInfo.FileVersion)"
        }
    }
    return ''
}

# SID des propriétaires des processus OneDrive.exe
function Get-OneDriveProcessOwners {
    $owners = @{}
    foreach ($p in @(Get-CimInstance -ClassName Win32_Process -Filter "Name='OneDrive.exe'" -ErrorAction SilentlyContinue)) {
        try {
            $sid = (Invoke-CimMethod -InputObject $p -MethodName GetOwnerSid -ErrorAction Stop).Sid
            if ($sid) { $owners[$sid] = $true }
        } catch {}
    }
    return $owners
}

# --- État via OneDriveLib (optionnel, contexte utilisateur) -----------------
# https://github.com/rodneyviana/ODSyncService : Get-ODStatus
function Get-OneDriveLibStatus {
    if (-not (Get-Command Get-ODStatus -ErrorAction SilentlyContinue)) {
        $candidates = @($OneDriveLibPath, (Join-Path $PSScriptRoot 'OneDriveLib.dll')) | Where-Object { $_ }
        foreach ($c in $candidates) {
            if (Test-Path $c) {
                try { Import-Module $c -ErrorAction Stop; break } catch { Write-Log "OneDriveLib non chargé : $_" }
            }
        }
    }
    if (-not (Get-Command Get-ODStatus -ErrorAction SilentlyContinue)) { return @() }
    try { return @(Get-ODStatus -ErrorAction Stop) } catch { Write-Log "Get-ODStatus en échec : $_"; return @() }
}

function Convert-ODLibStatus([string]$Status) {
    switch -Regex ($Status) {
        '^UpToDate|^SharedSync|^ReadOnly' { return 'uptodate' }
        '^Syncing'                        { return 'syncing' }
        '^Paused'                         { return 'paused' }
        '^Error'                          { return 'error' }
        'NotSigned|SignedOut'             { return 'signedout' }
    }
    return 'unknown'
}

# --- État via SyncDiagnostics.log -------------------------------------------
function Get-SyncDiagnostics([string]$LocalAppData, [string]$Slot) {
    $path = Join-Path $LocalAppData "Microsoft\OneDrive\logs\$Slot\SyncDiagnostics.log"
    if (-not (Test-Path $path)) { return $null }
    $values = @{}
    foreach ($line in ((Read-SharedFile $path) -split "`r?`n")) {
        if ($line -match '^\s*([A-Za-z][\w\.]*)\s*[:=]\s*(.*?)\s*$') {
            if (-not $values.ContainsKey($Matches[1])) { $values[$Matches[1]] = $Matches[2] }
        }
    }
    [pscustomobject]@{
        Values   = $values
        AgeHours = [math]::Round(((Get-Date) - (Get-Item $path).LastWriteTime).TotalHours, 1)
    }
}

function Resolve-StateFromDiagnostics($Diag) {
    $v = $Diag.Values
    $pending = [int64]0
    foreach ($k in 'FilesToDownload', 'FilesToUpload') {
        if ($v.ContainsKey($k) -and ($v[$k] -match '^\d+$')) { $pending += [int64]$v[$k] }
    }
    $raw = if ($v.ContainsKey('SyncProgressState')) { "$($v['SyncProgressState'])" } else { '' }

    $state = 'unknown'
    if ($raw -ne '' -and $SyncProgressStateMap.ContainsKey($raw)) { $state = $SyncProgressStateMap[$raw] }
    if ($pending -gt 0 -and $state -in @('uptodate', 'unknown')) { $state = 'syncing' }

    $detail = @()
    if ($pending -gt 0) { $detail += "fichiers en attente : $pending" }
    if ($Diag.AgeHours -gt 24) { $detail += "diagnostic OneDrive vieux de $($Diag.AgeHours) h" }

    [pscustomobject]@{ State = $state; Raw = $raw; Detail = ($detail -join ', ') }
}

# --- Comptes d'une session ---------------------------------------------------
function Get-SessionReport([string]$WindowsUser, [string]$RegRoot, [string]$LocalAppData, [bool]$IsRunning, [object[]]$ODLib) {
    $accounts = @()
    $accountsKey = "$RegRoot\Software\Microsoft\OneDrive\Accounts"

    if (Test-Path $accountsKey) {
        foreach ($key in @(Get-ChildItem -Path $accountsKey -ErrorAction SilentlyContinue)) {
            $slot = $key.PSChildName
            if ($slot -notmatch '^(Business\d+|Personal)$') { continue }
            $p = Get-ItemProperty -Path $key.PSPath -ErrorAction SilentlyContinue

            $upn    = "$($p.UserEmail)".Trim()
            $folder = "$($p.UserFolder)"
            $acc = [ordered]@{
                slot           = $slot
                upn            = $upn
                display_name   = "$($p.DisplayName)"
                tenant_id      = "$($p.ConfiguredTenantId)"
                user_folder    = $folder
                sync_state     = 'unknown'
                sync_state_raw = ''
                detail         = ''
                method         = ''
            }

            if ($upn -eq '') {
                # Clé présente mais compte déconnecté
                $acc.sync_state = 'signedout'
                $acc.method = 'registre'
            } elseif (-not $IsRunning) {
                $acc.sync_state = 'notrunning'
                $acc.method = 'processus'
            } else {
                $lib = $ODLib | Where-Object { $_.LocalPath -and $folder -and ($_.LocalPath -ieq $folder) } | Select-Object -First 1
                if ($lib) {
                    $acc.sync_state     = Convert-ODLibStatus "$($lib.StatusString)"
                    $acc.sync_state_raw = "$($lib.StatusString)"
                    $acc.method         = 'OneDriveLib'
                } else {
                    $diag = Get-SyncDiagnostics -LocalAppData $LocalAppData -Slot $slot
                    if ($diag) {
                        $r = Resolve-StateFromDiagnostics $diag
                        $acc.sync_state     = $r.State
                        $acc.sync_state_raw = $r.Raw
                        $acc.detail         = $r.Detail
                        $acc.method         = 'SyncDiagnostics'
                    } else {
                        $acc.detail = 'aucune source d''état disponible'
                    }
                }
            }
            # Un compte dont le dossier local a disparu est en erreur
            if ($upn -ne '' -and $folder -ne '' -and -not (Test-Path -LiteralPath $folder)) {
                $acc.sync_state = 'error'
                $acc.detail = (@($acc.detail, 'dossier local introuvable') | Where-Object { $_ }) -join ', '
            }
            $accounts += , $acc
        }
    }

    [ordered]@{
        windows_user   = $WindowsUser
        is_running     = $IsRunning
        client_version = Get-OneDriveClientVersion -RegRoot $RegRoot -LocalAppData $LocalAppData
        accounts       = @($accounts)
    }
}

# --- Collecte selon le mode --------------------------------------------------
function Get-Sessions {
    $effective = if ($Mode -eq 'Auto') { if ($IsSystem) { 'System' } else { 'User' } } else { $Mode }
    $owners = Get-OneDriveProcessOwners
    $sessions = @()

    if ($effective -eq 'User') {
        $id  = [System.Security.Principal.WindowsIdentity]::GetCurrent()
        $odl = Get-OneDriveLibStatus
        $sessions += , (Get-SessionReport -WindowsUser $id.Name -RegRoot 'HKCU:' -LocalAppData $env:LOCALAPPDATA `
            -IsRunning ([bool]$owners[$id.User.Value]) -ODLib $odl)
    } else {
        if (-not (Get-PSDrive -Name HKU -ErrorAction SilentlyContinue)) {
            New-PSDrive -Name HKU -PSProvider Registry -Root HKEY_USERS | Out-Null
        }
        # Comptes AD (S-1-5-21-...) et Entra ID (S-1-12-1-...), hors ruches _Classes
        $sids = Get-ChildItem 'HKU:\' | Where-Object { $_.PSChildName -match '^S-1-(5-21|12-1)-[\d-]+$' } | ForEach-Object { $_.PSChildName }
        foreach ($sid in $sids) {
            try {
                $name = (New-Object System.Security.Principal.SecurityIdentifier($sid)).Translate([System.Security.Principal.NTAccount]).Value
            } catch { $name = $sid }
            $profilePath = (Get-ItemProperty -Path "HKLM:\SOFTWARE\Microsoft\Windows NT\CurrentVersion\ProfileList\$sid" -Name ProfileImagePath -ErrorAction SilentlyContinue).ProfileImagePath
            if (-not $profilePath) { continue }
            $sessions += , (Get-SessionReport -WindowsUser $name -RegRoot "HKU:\$sid" `
                -LocalAppData (Join-Path $profilePath 'AppData\Local') -IsRunning ([bool]$owners[$sid]) -ODLib @())
        }
    }
    return @{ Mode = $effective; Sessions = $sessions }
}

# --- Envoi à GLPI ---------------------------------------------------------------
function Send-Report($Computer, [string]$PayloadJson, [string]$SourceName) {
    [Net.ServicePointManager]::SecurityProtocol = [Net.ServicePointManager]::SecurityProtocol -bor [Net.SecurityProtocolType]::Tls12
    $api = $GlpiUrl.TrimEnd('/') + $ApiPath
    $headers = @{ 'Authorization' = "user_token $UserToken" }
    if ($AppToken) { $headers['App-Token'] = $AppToken }

    $init = Invoke-RestMethod -Method Get -Uri "$api/initSession" -Headers $headers -UseBasicParsing
    $headers.Remove('Authorization')
    $headers['Session-Token'] = $init.session_token
    try {
        $body = @{
            input = @{
                name        = $Computer.name
                serial      = $Computer.serial
                uuid        = $Computer.uuid
                source      = $SourceName
                payload_b64 = [Convert]::ToBase64String([Text.Encoding]::UTF8.GetBytes($PayloadJson))
            }
        } | ConvertTo-Json -Depth 4 -Compress
        $bytes = [Text.Encoding]::UTF8.GetBytes($body)
        return Invoke-RestMethod -Method Post -Uri "$api/PluginOnedrivestatusReport" -Headers $headers `
            -ContentType 'application/json; charset=utf-8' -Body $bytes -UseBasicParsing
    } finally {
        try { Invoke-RestMethod -Method Get -Uri "$api/killSession" -Headers $headers -UseBasicParsing | Out-Null } catch {}
    }
}

# --- Programme principal -------------------------------------------------------
try {
    if (Test-Path $ConfigFile) {
        $cfg = Get-Content -Path $ConfigFile -Raw -Encoding UTF8 | ConvertFrom-Json
        if (-not $GlpiUrl)   { $GlpiUrl   = $cfg.GlpiUrl }
        if (-not $AppToken)  { $AppToken  = $cfg.AppToken }
        if (-not $UserToken) { $UserToken = $cfg.UserToken }
        if ($cfg.ApiPath -and -not $PSBoundParameters.ContainsKey('ApiPath')) { $ApiPath = $cfg.ApiPath }
    }
    if (-not $DryRun -and (-not $GlpiUrl -or -not $UserToken)) {
        throw 'Paramètres -GlpiUrl et -UserToken obligatoires (ou -DryRun).'
    }
    if ($RandomDelaySeconds -gt 0 -and -not $DryRun) {
        Start-Sleep -Seconds (Get-Random -Minimum 0 -Maximum $RandomDelaySeconds)
    }

    $computer  = Get-ComputerIdentity
    $collected = Get-Sessions
    $srcName   = if ($Source) { $Source } else { "script-$($collected.Mode.ToLower())" }

    $payload = [ordered]@{
        schema         = 1
        script_version = $ScriptVersion
        source         = $srcName
        collected_at   = (Get-Date).ToUniversalTime().ToString('yyyy-MM-ddTHH:mm:ssZ')
        computer       = $computer
        sessions       = @($collected.Sessions)
    }
    $json = ConvertTo-Json -InputObject $payload -Depth 8 -Compress

    if ($DryRun) {
        ConvertTo-Json -InputObject $payload -Depth 8
        exit 0
    }

    $result = Send-Report -Computer $computer -PayloadJson $json -SourceName $srcName
    Write-Log ("Rapport envoyé (id {0}) : {1} session(s), mode {2}" -f $result.id, @($collected.Sessions).Count, $collected.Mode)
    exit 0
} catch {
    Write-Log "ERREUR : $($_.Exception.Message)"
    Write-Error $_.Exception.Message
    exit 1
}
