# Windows Automation Hub

An ultra-lightweight, zero-dependency offline administration dashboard and task runner for Windows. Centralizes scattered batch, PowerShell, and CMD scripts into a responsive card grid with state toggles, UAC elevation, search filtering, and live console output.

## Features
- **Single Self-Contained `.exe`**: Distributed as `dist/WindowsAutomationHub.exe` — double-click to run on any Windows 10/11 computer with zero external dependencies, no installers, and no pre-installed runtimes.
- **SQLite Database**: High-speed, ACID-compliant local database (`hub.sqlite`) stored safely in `%APPDATA%\WindowsAutomationHub\hub.sqlite` to protect data against corruption.
- **100% Offline & Zero Dependencies**: Runs locally with no Node.js, Python, or external CDNs required.
- **Card-Based Grid**: Action cards (`[▶ Run]`) and State Switches (`[ON / OFF]`).
- **UAC Elevation**: Securely prompts for administrator privileges when required.
- **Import / Export**: Backup or import JSON action card collections easily.
- **System Tray Integration**: Quiet background manager with tray icon, quick access to open dashboard, open database folder, or safely restart/exit.

## Quick Start

### Option A: Standalone Executable (Recommended)
1. Run **`dist\WindowsAutomationHub.exe`**.
2. The dashboard opens instantly in a clean, standalone desktop window.

### Option B: Local Development / Launcher
1. Double-click **`start.bat`**.
2. Manage, run, or import automation scripts directly from source!

## Building the Executable
Whenever you edit [index.html](<C:/Users/A/Herd/auto_hub/index.html>), [index.php](<C:/Users/A/Herd/auto_hub/index.php>), or add features, recompile the `.exe` at any time:
1. Double-click [build.bat](<C:/Users/A/Herd/auto_hub/build.bat>).
2. It compiles in **under 2 seconds**!
3. The self-contained output is generated at:
   - [WindowsAutomationHub.exe](<C:/Users/A/Herd/auto_hub/WindowsAutomationHub.exe>) (root folder)
   - [dist\WindowsAutomationHub.exe](<C:/Users/A/Herd/auto_hub/dist/WindowsAutomationHub.exe>) (distribution folder)

You can share this single `.exe` with anyone on Windows 10/11 — no installation, PHP, or external dependencies required.