# WinGet Manager — OCS Inventory NG 2.x plugin

`winget_manager` brings **Windows package management with winget** entirely inside
the OCS Inventory web console:

* per-computer and per-tag visibility of installed winget packages and pending updates
* one-click **"winget upgrade all"** for a single computer, a single tag, or multiple tags at once
* a winget **catalog search and deploy** page (install any winget package onto computers/tags)
* per-package **"close before install"** handling for apps that fail to update while running (PDF24, Teams, …)
* a **statistics dashboard** with pie charts and click-through drill-downs
* automated **"upgrade all" schedules** per tag, evaluated server-side via cron
* one job engine and one result path behind every button, schedule and page

> **OCS Inventory NG 2.x only.** This plugin targets the latest OCS 2.x server
> (ocsreports 2.x, PHP 7.4 and 8.x) and the Windows Agent 2.10/2.11. The
> OCS 3.0 rework (Django/Vue server, Dart agent) is **out of scope** and not
> supported. The plugin engine itself requires OCS >= 2.6.

## How it works (architecture)

```
Console pages (Dashboard / Computers / Catalog / Automation / Jobs / Settings)
        │
        ▼
Job engine (PHP)  ── builds standard OCS deployment package ──►  download_available /
        ▲               (zip + fragment + info file)               download_enable / devices
        │ result codes (SUCCESS / EXIT_CODE_n)                        │ HTTPS poll
        │                                                                ▼
Collector (agent/winget_inventory.ps1 at inventory time)  →  Windows agent as SYSTEM
   emits <WINGET_STATUS>/<WINGET_PACKAGES>/<WINGET_UPDATES>        │
        │ stdout merged into inventory XML                          ▼
        ▼                                                  winget_updater.ps1 (in the
Perl Map.pm (communication server)  →  winget_* tables      deployment zip): resolves
        │                                                   winget.exe as SYSTEM (WAU
        ▼                                                   method), kills configured
Dashboard / Computers / Catalog views                       processes, installs/upgrades
```

Key technical decisions (see `docs/SPEC.md` for the exact interfaces):

* **OCS native deployment only** — every install/upgrade is a generated OCS
  deployment package. The agent polls the server over HTTPS, downloads the
  zip, executes it and reports the result code. No custom command channel.
* **winget as SYSTEM** — the OCS agent (and every deployment package) runs as
  SYSTEM, where the winget CLI is not officially supported. Both scripts use
  the proven Winget-AutoUpdate workaround: resolve the real
  `winget.exe` under `C:\Program Files\WindowsApps\Microsoft.DesktopAppInstaller_*`
  and invoke it directly. The `msstore` source is never used (`--source winget`
  everywhere; keep msstore disabled on the clients).
* **`--scope machine` by default** — per-user apps installed as SYSTEM would
  otherwise land in the SYSTEM profile and "vanish" for users. Scope is a
  per-deployment override in the catalog deploy dialog.
* **Poll-based latency** — actions fire at the next agent contact cycle, not
  instantly. The GUI shows pending state and tooltips set expectations.
* **No external network calls** from console request paths, no CDNs — charts
  are server-rendered SVG. The catalog cache is built from your own collected
  inventories.

## Installation

### Quick install (Debian / Ubuntu)

On the OCS server, the bundled installer fetches this repository and does all
steps below (console files, communication server files, console registration,
cron entry) after showing you exactly what it will do:

```bash
curl -fsSL https://raw.githubusercontent.com/devilAPI/ocs-winget/master/install.sh -o install.sh
sudo bash install.sh          # interactive, asks for confirmation
```

Options: `--yes` (skip the confirmation prompt), `--repo-url`, `--ocsreports-dir`,
`--ocs-server-dir` for non-default paths. If the database registration cannot
run, the script tells you to finish it in the web console (Extensions tab) —
everything else is already in place.

Revert everything (drops all `winget_*` tables, removes files and cron, restarts
Apache) after an explicit confirmation:

```bash
sudo bash install.sh --revert
```

### Manual installation

#### 1. Administration server (filesystem)

Copy this repository into the extensions folder, **named `winget_manager`**
(the directory name must match the plugin identifier):

```bash
cp -r ocs-winget /usr/share/ocsinventory-reports/ocsreports/extensions/winget_manager
```

### 2. Activation in the console

Log into the administration console → **Extensions** tab → install `winget_manager`.

Then **grant access per user profile** (like every plugin page):
console → **Users → Profiles** → edit each profile → in the **Pages**
section check **`ms_winget_manager`** (WinGet Manager). Note that OCS
page URLs use the raw URL *value* from `config/urls.xml`, not the page key:
the machine detail view is `index.php?function=computer&head=1&systemid=X`
(its profile checkbox is also labeled just **`computer`** — if that page
shows "ACCESS DENIED", the profile is missing it).
Logout/login to finish.

### 3. Communication server (Map.pm)

Either use the script from the `ocsreports/tools` folder:

```bash
cd /usr/share/ocsinventory-reports/ocsreports/tools
sudo python3 install_plugin.py
```

or install manually:

```bash
mkdir -p /etc/ocsinventory-server/perl/Apache/Ocsinventory/Plugins/Winget_manager
cp APACHE/Map.pm /etc/ocsinventory-server/perl/Apache/Ocsinventory/Plugins/Winget_manager/
cp APACHE/winget_manager.conf /etc/ocsinventory-server/plugins/
sudo systemctl restart apache2   # or httpd
```

### 4. Deploy the collector to the Windows agents

The collector (`agent/winget_inventory.ps1`) must run at inventory time on every
client. In the console: **WinGet Manager → Settings → "Create collector deployment
package"**. This builds a standard OCS deployment package (action `STORE`) that
copies `winget_inventory.ps1` into

```
C:\Program Files (x86)\OCS Inventory Agent\Plugins
```

Activate and affect that package to your machines from the usual **Teledeploy**
menu. After the next inventory, the machine shows up in the Computers tab.

Requirements on the client: Windows 10/11 with **App Installer (winget)** present.
On LTSC/Server SKUs without winget the machine is reported as "No winget data"
(`winget_status.SUPPORTED=0`) — never an inventory error.

### 5. Cron entry for schedules

The Automation tab needs a server-side cron entry (OCS servers already run cron
for other maintenance tasks). Schedules are evaluated in **server local time**:

```cron
*/15 * * * * php /usr/share/ocsinventory-reports/ocsreports/extensions/winget_manager/cron_winget.php >> /var/log/ocs_winget.log 2>&1
```

The cron pass: runs due schedules (creating normal jobs), refreshes job results
from deployment feedback, refreshes the catalog cache, and prunes old generated
deployment packages (Settings → "Package pruning (days)").

## Usage quick tour

| Tab | What you do |
|---|---|
| **Dashboard** | Two pies: fleet update status and "updates missing by tag". Click a segment or legend entry to open the affected computers. Below: top 10 most outdated packages with "Upgrade package fleet-wide". |
| **Computers** | Search / multi-tag filter / status filter, per-row "Upgrade all", bulk "Upgrade all (selected tags)" (union of all machines across the selected tags) or "Upgrade all (filtered machines)". "Details" opens the drawer with installed packages and pending updates, each with its own "Upgrade" button. |
| **Catalog & deploy** | Search the catalog (name or package id), pick a package, choose targets (tags and/or machine ids), set scope / notify / close-before-install (with one-click suggestions for known offenders), confirm — the dialog shows the resolved machine count. |
| **Automation** | Daily/weekly/monthly "upgrade all" schedules per tag (no tag = all machines), enable/disable, "Run now" (same job-engine call as the cron), next/last run, last job status. |
| **Jobs** | Full history: type, target, creator (user or `schedule #N`), status, per-machine success/failure counts, cancel button for pending jobs, link to the OCS deployment package. |
| **Settings** | Defaults (scope, notify, stale threshold, job timeout, pruning, priority, source name), per-package close-before-install editor, collector deployment package. |

On each **machine page** the plugin adds a "WinGet: upgrade all" button plus the
status of the last job for that machine — the same job engine as everywhere else.

### Close-before-install

Apps like PDF24 or MS Teams fail to update while they are running. In
**Settings → Per-package settings** (or in the catalog deploy dialog, with
suggestion buttons) configure the process names that the executor closes before
installing, e.g. `pdf24-Printer.exe,ms-teams.exe`. The generated deployment
passes them to the wrapper, which `Stop-Process`es them before running winget.
The suggestions map lives in `ms_winget_manager/known_processes.json` — extend
it freely. Optionally enable the OCS deployment notification
(`NOTIFY_USER` with countdown) so users can save their work first.

## Compatibility with the `scheduledTasks` plugin

`scheduledTasks` 3.1 (Jan 2021) **only retrieves and displays** existing
Windows scheduled tasks from clients — it cannot trigger anything. Installing
both plugins together is safe and tested to coexist:

* unique XML sections (`WINGET_STATUS` / `WINGET_PACKAGES` / `WINGET_UPDATES`),
  unique table prefix (`winget_`), unique Perl package
  (`Apache::Ocsinventory::Plugins::Winget_manager`), unique file names.
* `scheduledTasks` never reads or writes anything of this plugin and vice versa.
* This plugin creates **no client-side Windows scheduled task**; schedules are
  evaluated **server-side** (Automation tab + cron). The Automation tab is the
  correct place for "update on schedule". If a future component ever creates a
  client-side task, it is named `OCS WinGet Updater` so it displays meaningfully
  in scheduledTasks inventory views.

## Troubleshooting

* **Blank / white page in the console after login (PHP 8)** — this is an OCS
  core bug, not a plugin bug, and it stays after `install.sh --revert`.
  Cause: `require/html_header.php` calls
  `array_search('ms_debug', $_SESSION['OCS']['TRUE_PAGES']['ms_debug'])` without
  checking for `null`, so on PHP 8 it throws
  `TypeError: array_search(): Argument #2 ($haystack) must be of type array,
  null given` as soon as the session is marked `NOTAG`. A session is marked
  `NOTAG` when the user's **profile restricts computers** (restriction
  `GUI = YES`, i.e. "On computers: YES" in the profile editor) **and** the
  login has no row in the `tags` table.

  Check it with:

  ```bash
  sudo ./install.sh --doctor
  ```

  Fixes, pick one:

  ```bash
  # A) recommended: the super-admin profile should not be restricted
  sudo sed -i 's|<restriction key="GUI">YES</restriction>|<restriction key="GUI">NO</restriction>|' \
      /usr/share/ocsinventory-reports/ocsreports/config/profiles/sadmin.xml

  # or B) give the login the tag(s) it may see
  mysql ocsweb -e "INSERT INTO tags (login, tag) VALUES ('your-login','YOUR-TAG');"
  ```

  Then log out and log in again (the state is computed at login time). The
  `--doctor` mode also prints the exact command with your real paths and logins,
  and `install.sh` runs the same check automatically after installing.

* **Extension menu entry missing / ACCESS DENIED on the page** — the page must
  be allowed explicitly: console → Users → Profiles → edit the profile → tick
  `ms_winget_manager` (and `cd_winget_manager` for the machine-detail section),
  then log out and log in. The permission list is built at login time, so a
  reload is not enough.
* **`Undefined array key "ms_winget_manager"` in `ExtensionHook.php`** — core
  OCS warning, emitted for every extension that registers a top-level menu
  entry without sub-menus. Harmless, no action needed.

* **Machine shows "No winget data"** — either the collector plugin is not
  deployed yet, winget/App Installer is absent (LTSC/Server SKU), or the
  `winget_status.LAST_SEEN` is older than the stale threshold (Settings, default
  30 days). Check the machine log `C:\ProgramData\OCSInventory-Agent\winget\log\winget_inventory.log`.
* **winget fails as SYSTEM (`0xC0000135`)** — this is the known winget-cli issue
  ([microsoft/winget-cli#5752](https://github.com/microsoft/winget-cli/issues/5752));
  the wrapper invokes the real `winget.exe` under
  `WindowsApps\Microsoft.DesktopAppInstaller_*` directly (Winget-AutoUpdate
  method). If it still fails, update App Installer on the client.
* **Packages install "successfully" but users don't see them** — per-user apps
  installed as SYSTEM land in the SYSTEM profile. Keep `--scope machine`
  (default) and use machine installers.
* **msstore source errors** — the wrapper pins `--source winget`; disable or
  remove the msstore source on clients to avoid agreements/interaction issues.
* **Job stuck in "deployed"** — the machine has not contacted the server since
  the package was affected (check agent PROLOG_FREQ), or the deployment feature
  is disabled on the server (`OCS_OPT_DOWNLOAD`). After the job timeout
  (Settings, default 14 days) the job closes as partial/failed.
* **Wrapper exit codes** — mapped in the exit-code table at the top of
  `deploy/winget_updater.ps1` (e.g. `0x8A15002B` "no applicable upgrade" is
  success, not an error). The OCS agent reports wrapper exit code 1 as
  `EXIT_CODE_1`; details are in
  `C:\ProgramData\OCSInventory-Agent\winget\log\winget_updater_*.log`.
* **Deployment configuration missing** — the job engine needs the standard
  deployment config values (`DOWNLOAD_URI_INFO`, `DOWNLOAD_URI_FRAG`,
  `DOWNLOAD_PACK_DIR`); configure the deployment feature first
  (Teledeploy → Configuration).

## Security notes

* Every database access goes through OCS's parameterized helpers
  (`mysql2_query_secure` / `mysql2_prepare`); all forms use OCS's CSRF-protected
  `open_form()`.
* Page access is enforced by OCS's profile system (`$profile->hasPage()`),
  for the menu page and the computer-detail section. No console request path
  performs external network calls — the server may be air-gapped.
* **No core file of ocsreports or the communication server is modified** — the
  plugin uses only the extension-engine hooks (`hook.xml`, `install.php`,
  `APACHE/Map.pm`, plugin pages). Keep it that way when you extend it.
* winget package ids and process names are strictly validated (no spaces, no
  shell metacharacters) before they end up in the deployment command line.

## Uninstall

Quickest: `sudo bash install.sh --revert` (drops every `winget_` table, removes
the extension registration, the console files, the communication server files,
the cron entry and restarts Apache). Manually:

1. Console → **Extensions** → remove `winget_manager` (drops every `winget_`
   table, removes menu entries and pages).
2. Communication server: delete `/etc/ocsinventory-server/plugins/winget_manager.conf`
   and `/etc/ocsinventory-server/perl/Apache/Ocsinventory/Plugins/Winget_manager/`,
   restart Apache.
3. Remove the cron entry and the collector from the agents (optional).
4. Generated deployment packages (`…/download/<id>`) are pruned by the cron pass;
   you can also delete them from the Teledeploy UI.

## i18n

All GUI strings go through the plugin language mechanism
(`language/en_GB/en_GB.txt`, `language/de_DE/de_DE.txt`). Translation codes
**29000–29299** are reserved for this plugin — if you also maintain other
plugins, make sure their ranges do not collide.

## License

GPLv2, like OCS Inventory NG and its plugins. See `LICENSE`.
