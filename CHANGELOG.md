# Changelog

All notable changes to this project are documented in this file.
The format is based on [Keep a Changelog](https://keepachangelog.com/en/1.1.0/)
and this project adheres to [Semantic Versioning](https://semver.org/spec/v2.0.0.html).

## [1.0.0] - 2026-12-11

### Added

- OneDrive tab on computers and users.
- Tools > OneDrive list with a summary of states.
- Reception of reports through the GLPI REST API (`PluginOnedrivestatusReport`).
- PowerShell collector and installer (scheduled task, GLPI Agent, GPO, Intune).
- Optional Microsoft Graph import of OneDrive usage (`syncGraph` automatic action).
- Automatic purge of raw reports (`cleanReports` automatic action).
- Rights per profile, French translation.
