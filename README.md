# OneDrive Status — GLPI plugin

See, for every computer of your fleet, the state of the OneDrive client of each user:
signed-in account, client running, sync state, and last OneDrive activity in Microsoft 365.

*Documentation en français : [README.fr.md](README.fr.md).*

Compatible with **GLPI 10.0.11+** and **GLPI 11.0.x**. Tested on GLPI 10.0.28 and 11.0.14.

## How it works

```
 Windows computer                               GLPI
 ┌─────────────────────────────┐  apirest.php  ┌──────────────────────────────┐
 │ Send-OneDriveStatus.ps1     │ ────────────▶ │ PluginOnedrivestatusReport   │
 │  • OneDrive registry keys   │  (POST)       │   → processed immediately    │
 │  • OneDrive.exe processes   │               │ PluginOnedrivestatusStatus   │
 │  • SyncDiagnostics.log      │               │   → Computer / User tabs     │
 │  • OneDriveLib (optional)   │               │   → Tools > OneDrive list    │
 └─────────────────────────────┘               │                              │
   run by a SYSTEM scheduled task              │ "syncGraph" automatic action │
   (deployed by GLPI Agent, GPO or Intune)     │   ← Microsoft Graph (usage)  │
                                               └──────────────────────────────┘
```

Features:

* **OneDrive** tab on computers (one line per Windows session and OneDrive account) and on users.
* **Tools > OneDrive** list with a summary of states, searchable and exportable like any GLPI list.
* **Outdated** flag when a computer has not reported for a configurable number of hours.
* Optional **Microsoft Graph** import: last OneDrive activity, file count and storage per user.
* **Received reports** list to diagnose computers that are not matched.
* Dedicated rights, so a service account can only send reports.

States: up to date, syncing, paused, error, signed out, OneDrive not running, not configured, unknown.

> Microsoft provides no official API to read the sync state of the OneDrive client.
> The collector uses [OneDriveLib](https://github.com/rodneyviana/ODSyncService) when available
> (user context), otherwise the counters of `SyncDiagnostics.log`. The raw value is always stored,
> so the mapping (`$SyncProgressStateMap` in the script) can be tuned for your fleet.

## Installation

1. Extract the archive in `glpi/plugins/` (the folder must be named `onedrivestatus`).
2. **Setup > Plugins**: install, then enable *OneDrive Status*.
3. Profiles that can update the configuration get every right of the plugin. For other profiles:
   **Administration > Profiles > (profile) > OneDrive**.

## Receiving reports (REST API)

1. **Setup > General > API**: enable the REST API and *login with external token*.
2. Add an **API client** restricted to your internal IP range; note its **App-Token** if you set one.
3. Create a profile *OneDrive API* whose only right is **OneDrive reports (API account): Create**.
4. Create a service user (e.g. `svc-onedrive`) with that profile on the root entity (recursive),
   and generate its **API token**.

Computers are matched by **UUID**, then **serial number**, then **name** (if unique).
GLPI users are matched by **login = UPN**, then **e-mail = UPN**, then **Windows login**.

## Deploying the collector

`scripts/Install-OneDriveStatusTask.ps1`, run as SYSTEM or administrator, copies the collector to
`C:\ProgramData\OneDriveStatus`, stores the tokens with an ACL restricted to SYSTEM and administrators,
and creates a SYSTEM scheduled task (at logon + every 2 hours).

```powershell
powershell.exe -ExecutionPolicy Bypass -File Install-OneDriveStatusTask.ps1 `
    -GlpiUrl https://glpi.example.com -AppToken XXX -UserToken YYY -Source glpi-agent -RunNow
```

* **GLPI Agent** (GLPI Inventory deploy module): package with both `.ps1` files and the command above.
* **GPO**: computer startup script.
* **Intune**: platform script, *Run this script using the logged on credentials* = **No**
  (set the parameter default values at the top of the script, Intune passes no arguments).

Test on a computer: `.\Send-OneDriveStatus.ps1 -DryRun` prints the collected JSON without sending it.

## Microsoft Graph (optional)

1. Register an application in Microsoft Entra ID.
2. API permissions: Microsoft Graph, *Application* permission `Reports.Read.All`, grant admin consent.
3. Create a client secret.
4. **Setup > Plugins > OneDrive Status**: tenant ID, client ID, secret, enable, *Test the connection*.
5. Check that the **syncGraph** automatic action is enabled (daily). The GLPI cron must run in CLI mode.

If user names appear as hashes, disable *Display concealed user, group, and site names in all reports*
in the Microsoft 365 admin center (Settings > Org settings > Reports).

## Report format

`POST apirest.php/PluginOnedrivestatusReport` with
`{"input": {"name": "PC-01", "payload_b64": "<base64 of the JSON below>"}}`:

```json
{
  "schema": 1,
  "source": "script-system",
  "collected_at": "2026-12-11T17:00:00Z",
  "computer": {"name": "PC-01", "serial": "SN123", "uuid": "4C4C4544-..."},
  "sessions": [{
    "windows_user": "CONTOSO\\jdoe",
    "is_running": true,
    "client_version": "25.214.1103.0001",
    "accounts": [{
      "slot": "Business1", "upn": "jdoe@contoso.com", "display_name": "John Doe",
      "tenant_id": "...", "user_folder": "C:\\Users\\jdoe\\OneDrive - Contoso",
      "sync_state": "uptodate", "sync_state_raw": "42", "detail": "", "method": "SyncDiagnostics"
    }]
  }]
}
```

`sync_state` is one of `uptodate`, `syncing`, `paused`, `error`, `signedout`, `notrunning`,
`notconfigured`, `unknown`. Any other tool (inventory agent, RMM…) can send this format.

## Uninstall

Uninstalling the plugin drops its tables, rights, automatic actions and display preferences.
On computers: `Install-OneDriveStatusTask.ps1 -Uninstall`.

## License

GPLv3 or later, see [LICENSE](LICENSE).
