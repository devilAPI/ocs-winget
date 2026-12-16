###############################################################################
## OCS INVENTORY PLUGINS - winget_manager
## Ingest map for the WINGET_* inventory XML sections.
##
## GPLv2 (c) winget_manager contributors
##
## Key = lowercase XML section tag = MySQL table name (see docs/SPEC.md).
## The communication server deletes and reinserts rows per machine on each
## inventory (delOnReplace), adding HARDWARE_ID automatically.
###############################################################################

package Apache::Ocsinventory::Plugins::Winget_manager::Map;

use strict;

use Apache::Ocsinventory::Map;

# Emitted once per inventory by agent/winget_inventory.ps1.
# SUPPORTED=0 means: collector installed but winget not available on the client
# (e.g. LTSC / Server SKU, App Installer removed).
$DATA_MAP{winget_status} = {
        mask => 0,
        multi => 1,
        auto => 1,
        delOnReplace => 1,
        sortBy => 'HARDWARE_ID',
        writeDiff => 0,
        cache => 0,
        fields => {
            SUPPORTED => {},
            WINGET_VERSION => {},
            LAST_SEEN => {}
        }
};

# One block per installed winget package (from "winget export" JSON).
$DATA_MAP{winget_packages} = {
        mask => 0,
        multi => 1,
        auto => 1,
        delOnReplace => 1,
        sortBy => 'PKG_ID',
        writeDiff => 0,
        cache => 0,
        fields => {
            PKG_ID => {},
            NAME => {},
            VERSION => {},
            LAST_SEEN => {}
        }
};

# One block per pending update (from "winget upgrade --include-unknown").
$DATA_MAP{winget_updates} = {
        mask => 0,
        multi => 1,
        auto => 1,
        delOnReplace => 1,
        sortBy => 'PKG_ID',
        writeDiff => 0,
        cache => 0,
        fields => {
            PKG_ID => {},
            NAME => {},
            CURRENT_VERSION => {},
            AVAILABLE_VERSION => {},
            IS_UNKNOWN => {},
            LAST_SEEN => {}
        }
};

1;
