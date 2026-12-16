#!/usr/bin/env bash
#
# ====================================================================================
# OCS INVENTORY PLUGINS - winget_manager
# install.sh - Debian installer for OCS Inventory NG 2.x servers
# GPLv2 (c) winget_manager contributors
# ====================================================================================
#
# Fetches the plugin from GitHub and installs it into an existing OCS server:
#   1. Administration server : extensions/winget_manager (console + cron script)
#   2. Communication server  : Perl Map.pm + apache plugin conf
#   3. Console registration  : extensions table entry + winget_* tables
#                              (exactly what the "Extensions" tab does)
#   4. Cron entry            : /etc/cron.d/winget_manager
#
# Usage:
#   sudo ./install.sh [--yes] [--repo-url URL] [--ocsreports-dir DIR] [--ocs-server-dir DIR]
#   sudo ./install.sh --revert [--yes]
#   sudo ./install.sh --doctor      (read-only self-check, no changes)
#
# After installing: grant the "WinGet Manager" page to your user profiles in the
# console (see README.md), then create/activate the collector package.
#
# --revert removes everything again (drops all winget_* tables) after confirmation.
# ====================================================================================
set -euo pipefail

PLUGIN="winget_manager"
REPO_URL="https://github.com/devilAPI/ocs-winget.git"
OCSREPORTS_DIR="/usr/share/ocsinventory-reports/ocsreports"
OCS_SERVER_DIR="/etc/ocsinventory-server"
CRON_FILE="/etc/cron.d/winget_manager"
CRON_SCHEDULE="*/15 * * * *"
ASSUME_YES=0
REVERT=0
DOCTOR=0

msg()  { echo "[winget_manager] $*"; }
warn() { echo "[winget_manager] WARNING: $*" >&2; }
die()  { echo "[winget_manager] ERROR: $*" >&2; exit 1; }

confirm() {
    # $1: question, $2: extra context
    if [ "$ASSUME_YES" -eq 1 ]; then
        return 0
    fi
    echo
    echo "$1"
    [ -n "${2:-}" ] && echo "$2"
    while true; do
        read -r -p "Type YES to continue: " answer
        case "$answer" in
            YES) return 0 ;;
            *)   echo "Aborted by user."; exit 1 ;;
        esac
    done
}

usage() {
    sed -n '2,30p' "$0" | sed 's/^# \{0,1\}//'
    exit 0
}

# ---------------------------------------------------------------- options
while [ $# -gt 0 ]; do
    case "$1" in
        --revert)            REVERT=1 ;;
        --doctor)            DOCTOR=1 ;;
        --yes|-y)            ASSUME_YES=1 ;;
        --repo-url)          REPO_URL="$2"; shift ;;
        --ocsreports-dir)    OCSREPORTS_DIR="$2"; shift ;;
        --ocs-server-dir)    OCS_SERVER_DIR="$2"; shift ;;
        -h|--help)           usage ;;
        *)                   die "Unknown option: $1 (see --help)" ;;
    esac
    shift
done

EXT_DIR="$OCSREPORTS_DIR/extensions"
PLUGIN_DIR="$EXT_DIR/$PLUGIN"

# Sanity: never operate on empty paths
[ -n "$PLUGIN_DIR" ] || die "PLUGIN_DIR is empty"

in_container() {
    # True when we must not touch the running web server ourselves.
    # - /proc/1/comm is truncated to 15 chars, so "apache2" can show up as
    #   "/usr/sbin/apach" (official OCS docker image) - match a prefix.
    # - /.dockerenv and /run/.containerenv are reliable container markers.
    # - No systemd running means we are almost certainly in a container.
    [ -e /.dockerenv ] && return 0
    [ -e /run/.containerenv ] && return 0
    if [ -r /proc/1/comm ] && grep -qiE 'apach|httpd|entrypoint|docker|tini|supervis' /proc/1/comm; then
        return 0
    fi
    [ -d /run/systemd/system ] && return 1
    return 0
}

restart_apache() {
    if in_container; then
        warn "Container detected - the web server was NOT restarted.
Restart the container yourself so the new Perl Map module is loaded, e.g.:
  docker restart <ocs-container>"
        return 0
    fi
    msg "Restarting apache ..."
    # systemd (native installs)
    if command -v systemctl >/dev/null 2>&1; then
        local units
        units="$(systemctl list-unit-files 2>/dev/null || true)"
        case "$units" in
            *apache2*)
                if systemctl try-reload-or-restart apache2 2>/dev/null \
                        || systemctl restart apache2 2>/dev/null; then
                    return
                fi
                ;;
            *httpd*)
                if systemctl try-reload-or-restart httpd 2>/dev/null \
                        || systemctl restart httpd 2>/dev/null; then
                    return
                fi
                ;;
        esac
    fi
    # sysvinit / docker entrypoints
    if service apache2 restart 2>/dev/null; then return; fi
    if service httpd restart 2>/dev/null; then return; fi
    # last resort: apachectl
    if command -v apache2ctl >/dev/null 2>&1 && apache2ctl graceful 2>/dev/null; then return; fi
    if command -v apachectl >/dev/null 2>&1 && apachectl graceful 2>/dev/null; then return; fi
    warn "Could not restart the web server automatically.
Restart it manually so the Perl Map module is reloaded (e.g. docker: restart the container)."
}

# ---------------------------------------------------------------- preflight
if [ "$(id -u)" -ne 0 ]; then
    die "This script must run as root (sudo)."
fi
command -v php >/dev/null 2>&1 || die "php CLI not found (php-cli package required)."
if [ ! -f /etc/debian-version ]; then
    warn "/etc/debian-version not found - this installer targets Debian/Ubuntu, paths may differ."
fi

# --------------------------------------------------------------- doctor ---
# Read-only checks. Works with or without the plugin installed, because the
# most common breakage (a blank console page) comes from OCS core plus the
# profile restrictions, not from the plugin files.
doctor_check_profiles() {
    local tmp rc
    tmp="$(mktemp /tmp/winget_doctor.XXXXXX.php)"
    cat > "$tmp" <<'PHPEOF'
<?php
// Reports logins that will hit the OCS core PHP 8 bug: a profile with
// restriction GUI=YES plus no row in `tags` marks the session NOTAG, and
// require/html_header.php then calls array_search() on NULL -> blank page.
$dir  = $argv[1];
$db   = $dir . '/dbconfig.inc.php';
$prof = $dir . '/config/profiles';
if (!is_file($db)) { echo "  [FAIL] $db not found\n"; exit(2); }
require_once($db);
if (!defined('SERVER_READ')) { echo "  [FAIL] dbconfig.inc.php has no SERVER_READ\n"; exit(2); }
$link = @mysqli_connect(SERVER_READ, COMPTE_BASE, PSWD_BASE, DB_NAME, (int)SERVER_PORT);
if (!$link) {
    echo "  [FAIL] cannot connect to the console database: " . mysqli_connect_error() . "\n";
    exit(2);
}
if (!is_dir($prof)) { echo "  [ OK ] no profile XML dir at $prof (older OCS layout)\n"; exit(0); }
$problems = 0;
foreach (glob($prof . '/*.xml') as $file) {
    $xml = @simplexml_load_file($file);
    if ($xml === false) { continue; }
    $nodes = $xml->xpath('//restrictions/restriction[@key="GUI"]');
    if (!$nodes || strtoupper((string)$nodes[0]) !== 'YES') { continue; }
    $profile = basename($file, '.xml');
    $q = "SELECT id FROM operators WHERE new_accesslvl = '"
       . mysqli_real_escape_string($link, $profile) . "'";
    $res = mysqli_query($link, $q);
    if (!$res) { continue; }
    while ($row = mysqli_fetch_assoc($res)) {
        $login = mysqli_real_escape_string($link, $row['id']);
        $t = mysqli_query($link, "SELECT COUNT(*) FROM tags WHERE login = '$login'");
        $c = $t ? (int)mysqli_fetch_row($t)[0] : 0;
        if ($c > 0) { continue; }
        $problems++;
        echo "  [FAIL] login '{$row['id']}' uses profile '$profile' with restriction GUI=YES"
           . " and has no row in the tags table.\n";
        echo "         Result: a BLANK console page on PHP 8 (OCS core bug in require/html_header.php).\n";
        echo "         Fix A: in the console, edit profile '$profile' and set 'On computers' to NO.\n";
        echo "         Fix B: sed -i 's|<restriction key=\"GUI\">YES</restriction>|<restriction key=\"GUI\">NO</restriction>|' $file\n";
        echo "         Fix C: give the login a tag: INSERT INTO tags (login, tag) VALUES ('{$row['id']}', 'YOUR-TAG');\n";
    }
}
if ($problems === 0) { echo "  [ OK ] no restricted login is missing its tags (no blank page risk)\n"; }
exit($problems > 0 ? 1 : 0);
PHPEOF
    php "$tmp" "$OCSREPORTS_DIR"
    rc=$?
    rm -f "$tmp"
    return $rc
}

if [ "$DOCTOR" -eq 1 ]; then
    echo "winget_manager doctor"
    echo "====================="
    echo
    echo "PHP : $(php -r 'echo PHP_VERSION;')"
    echo
    echo "blank console risk (profile restrictions)"
    doctor_fails=0
    doctor_check_profiles || doctor_fails=1
    echo
    echo "plugin files & database"
    if [ -f "$PLUGIN_DIR/tools/console_doctor.php" ]; then
        php "$PLUGIN_DIR/tools/console_doctor.php" || doctor_fails=1
    else
        echo "  [WARN] plugin not installed at $PLUGIN_DIR (only the OCS core checks ran)"
        echo "         run 'sudo ./install.sh' to install it"
    fi
    echo
    if [ "$doctor_fails" -eq 0 ]; then
        echo "RESULT: no problems found"
        exit 0
    fi
    echo "RESULT: problems found (see above)"
    exit 1
fi

# ================================================================= INSTALL
# =================================================================
if [ "$REVERT" -eq 0 ]; then
    command -v git >/dev/null 2>&1 || die "git not found (git package required)."
    [ -d "$EXT_DIR" ] || die "OCS reports extensions dir not found: $EXT_DIR
Use --ocsreports-dir to override (default: $OCSREPORTS_DIR)."
    [ -d "$OCS_SERVER_DIR" ] || die "OCS server config dir not found: $OCS_SERVER_DIR
Use --ocs-server-dir to override (default: $OCS_SERVER_DIR)."
    [ -f "$OCSREPORTS_DIR/var.php" ] || die "$OCSREPORTS_DIR/var.php not found - is this an OCS 2.x ocsreports install?"
    [ -f "$OCSREPORTS_DIR/dbconfig.inc.php" ] || die "$OCSREPORTS_DIR/dbconfig.inc.php not found (run the OCS web install first)."

    UPDATE_MODE=0
    if [ -e "$PLUGIN_DIR" ]; then
        UPDATE_MODE=1
        warn "$PLUGIN_DIR already exists - switching to UPDATE mode."
        confirm "Update the plugin files in place and re-run the registration?" \
            "Your settings, collected data and tables are kept. Use --revert first if you want a clean reinstall."
    fi

    echo
    echo "winget_manager installer"
    echo "  Source repository : $REPO_URL"
    if [ "$UPDATE_MODE" -eq 1 ]; then
        echo "  Mode              : UPDATE (plugin dir already present, files will be refreshed)"
    fi
    echo "  Console files     : $PLUGIN_DIR"
    echo "  Communication     : $OCS_SERVER_DIR/perl/Apache/Ocsinventory/Plugins/Winget_manager/Map.pm"
    echo "                       $OCS_SERVER_DIR/plugins/winget_manager.conf"
    echo "  Console DB        : registers the extension + creates the winget_* tables"
    echo "  Cron              : $CRON_FILE ($CRON_SCHEDULE)"
    echo "  Apache            : restarted at the end"
    echo
    confirm "Install winget_manager into this OCS server now?"

    # -- 1. fetch the repository -------------------------------------------
    TMP_SRC="$(mktemp -d)"
    trap 'rm -rf "$TMP_SRC"' EXIT
    msg "Fetching $REPO_URL ..."
    git clone --quiet --depth 1 "$REPO_URL" "$TMP_SRC/repo" \
        || die "git clone failed - check the repository URL / network access."
    [ -f "$TMP_SRC/repo/install.php" ] || die "Fetched repository does not look like the winget_manager plugin (install.php missing)."

    # -- 2. administration server files ------------------------------------
    msg "Installing console files to $PLUGIN_DIR ..."
    rm -rf "$PLUGIN_DIR"
    mkdir -p "$PLUGIN_DIR"
    cp -a "$TMP_SRC/repo/." "$PLUGIN_DIR/"
    chown -R root:www-data "$PLUGIN_DIR" 2>/dev/null || true

    # -- 3. communication server (Perl map + apache conf) ------------------
    msg "Installing communication server files ..."
    mkdir -p "$OCS_SERVER_DIR/perl/Apache/Ocsinventory/Plugins/Winget_manager"
    cp "$PLUGIN_DIR/APACHE/Map.pm" \
        "$OCS_SERVER_DIR/perl/Apache/Ocsinventory/Plugins/Winget_manager/Map.pm"
    mkdir -p "$OCS_SERVER_DIR/plugins"
    cp "$PLUGIN_DIR/APACHE/winget_manager.conf" "$OCS_SERVER_DIR/plugins/winget_manager.conf"

    # -- 4. cron entry -----------------------------------------------------
    msg "Installing cron entry $CRON_FILE ..."
    cat > "$CRON_FILE" <<EOF
# winget_manager (OCS plugin) - server-side schedules, job refresh, catalog, pruning
$CRON_SCHEDULE root php "$PLUGIN_DIR/cron_winget.php" >> /var/log/ocs_winget.log 2>&1
EOF
    chmod 644 "$CRON_FILE"

    # -- 5. console registration (extensions row + tables) -----------------
    msg "Registering the extension in the console database ..."
    if ! php "$PLUGIN_DIR/tools/console_register.php" install; then
        # Do not leave a half install: keep the files (the web UI can still
        # finish the registration), but tell the admin clearly.
        warn "Console registration failed (DB access?). The files are in place.
You can finish the registration in the web console: Extensions -> Install -> winget_manager.
Everything else (comm server, cron) is already installed."
    fi

    # -- 6. restart apache --------------------------------------------------
    restart_apache

    # -- 7. console health check (does not change anything) ----------------
    echo
    msg "Checking the console for known OCS core pitfalls ..."
    doctor_fails=0
    doctor_check_profiles || doctor_fails=1
    if [ "$doctor_fails" -ne 0 ]; then
        warn "See the [FAIL] lines above: that OCS console state produces a BLANK
page after login on PHP 8 and is unrelated to this plugin. Apply one of the
suggested fixes before logging in."
    fi

    echo
    msg "Installation complete. Next steps:"
    echo "  1. OCS console -> Users -> Profiles: edit each profile that needs access and enable"
    echo "     'WinGet Manager' (and its machine-detail section), then logout/login."
    echo "  2. WinGet Manager -> Settings -> 'Create collector deployment package',"
    echo "     then activate + affect it to your machines from the Teledeploy menu."
    echo "  3. Check /var/log/ocs_winget.log (created by the cron pass)."
    echo "  4. Revert any time with: sudo $0 --revert"

# ================================================================= REVERT
# =================================================================
else
    if [ ! -e "$PLUGIN_DIR" ] && [ ! -f "$OCS_SERVER_DIR/plugins/winget_manager.conf" ]; then
        die "Nothing to revert ($PLUGIN_DIR not found)."
    fi

    echo
    echo "winget_manager REVERT - this will:"
    echo "  - drop ALL winget_* tables and remove the extension registration"
    echo "  - remove $PLUGIN_DIR"
    echo "  - remove the communication server files (Map.pm, winget_manager.conf)"
    echo "  - remove $CRON_FILE"
    echo "  - restart apache"
    echo
    confirm "Remove winget_manager from this OCS server now?" "Collected winget inventory data will be lost. Generated deployment packages stay in the Teledeploy UI until pruned/deleted there."

    # -- 1. console de-registration (drops tables) --------------------------
    if [ -f "$PLUGIN_DIR/tools/console_register.php" ]; then
        msg "Removing the extension registration + dropping winget_* tables ..."
        if ! php "$PLUGIN_DIR/tools/console_register.php" remove; then
            warn "Console de-registration failed - remove the extension via the web console (Extensions tab, red cross) before deleting the files, or the winget_* tables will remain."
        fi
    else
        warn "$PLUGIN_DIR/tools/console_register.php missing - de-register via the web console (Extensions tab) to drop the winget_* tables."
    fi

    # -- 2. communication server files --------------------------------------
    msg "Removing communication server files ..."
    rm -f "$OCS_SERVER_DIR/plugins/winget_manager.conf"
    rm -f "$OCS_SERVER_DIR/perl/Apache/Ocsinventory/Plugins/Winget_manager/Map.pm"
    rmdir --ignore-fail-on-non-empty "$OCS_SERVER_DIR/perl/Apache/Ocsinventory/Plugins/Winget_manager" 2>/dev/null || true

    # -- 3. profile XMLs: remove our page identifiers ----------------------
    if [ -d "$OCSREPORTS_DIR/config/profiles" ]; then
        msg "Removing the winget page entries from the profile XMLs ..."
        for f in "$OCSREPORTS_DIR"/config/profiles/*.xml; do
            [ -f "$f" ] || continue
            if grep -q "ms_winget_manager" "$f" 2>/dev/null; then
                cp -p "$f" "$f.winget_bak"
                sed -i -e 's|<page>ms_winget_manager</page>||g' \
                       -e 's|<page>cd_winget_manager</page>||g' "$f"
                msg "  cleaned $(basename "$f") (backup: $(basename "$f").winget_bak)"
            fi
        done
    fi

    # -- 4. cron -------------------------------------------------------------
    msg "Removing $CRON_FILE ..."
    rm -f "$CRON_FILE"

    # -- 5. console files -----------------------------------------------------
    msg "Removing $PLUGIN_DIR ..."
    rm -rf "$PLUGIN_DIR"

    # -- 6. restart apache ----------------------------------------------------
    restart_apache

    msg "Revert complete."
fi
