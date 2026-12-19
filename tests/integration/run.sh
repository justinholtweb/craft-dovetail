#!/bin/bash
# Integration checks for Dovetail in a Craft 5 DDEV site that has Archie and Dovetail installed.
#
#   tests/integration/run.sh ~/Sites/plugin-testing
#
# Applies fixture.yaml with Archie, runs check.php, then rolls the fixture back and republishes
# so the site's contract no longer mentions it. Safe to rerun after a failure: it starts by
# undoing anything a previous run left behind.
set -uo pipefail

site=${1:?path to the DDEV site}
mount=${DOVETAIL_MOUNT:-/var/www/craft-dovetail}
cd "$site"

craft() { ddev exec php craft "$@" 2>&1 | grep -v 'CRAFT_BASE_PATH'; }

undo_fixture() {
  ddev exec php "$mount/tests/integration/cleanup.php" 2>&1 | grep -v 'CRAFT_BASE_PATH'
  # Every fixture apply not yet rolled back, newest first.
  for id in $(craft archie/history | awk '/Dovetail integration fixture/ && !/rolled back/ {print $1}'); do
    craft archie/history/rollback "$id" --interactive=0 | tail -1
  done
}

echo "== Resetting"
undo_fixture
craft dovetail/contract/publish --yes --now --note="integration: reset" | head -1

echo "== Applying fixture"
craft archie/blueprint/apply "$mount/tests/integration/fixture.yaml" --interactive=0 | tail -1

echo "== Checks"
ddev exec php "$mount/tests/integration/check.php" 2>&1 | grep -v 'CRAFT_BASE_PATH'
status=${PIPESTATUS[0]}

echo "== Removing fixture"
undo_fixture
craft dovetail/contract/publish --yes --now --note="integration: cleanup" | head -1

exit "$status"
