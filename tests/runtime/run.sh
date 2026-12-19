#!/bin/bash
# End-to-end check: real Laravel Rust and Laravel Go apps read what Dovetail published.
#
# Takes the official app skeletons (github.com/laravel/rust, github.com/laravel/go), drops in the
# code Dovetail generated from a DDEV site's published contract plus a `dovetail:check` command,
# and runs that command against the site's database: every row of every table is loaded through
# the generated models and serialized back to JSON, the contract hash is checked, and the asset
# loaders run.
#
# Usage: tests/runtime/run.sh <ddev-project-dir> [rust|go|both]
#   e.g. tests/runtime/run.sh ~/Sites/plugin-testing-craft6
set -euo pipefail

site=${1:?path to a DDEV project with Dovetail installed and published}
which=${2:-both}
here=$(cd "$(dirname "$0")" && pwd)
work="$here/.work"
mkdir -p "$work"

project=$(cd "$site" && ddev describe -j | python3 -c 'import json,sys; print(json.load(sys.stdin)["raw"]["name"])')
network="ddev-${project}_default"
dbhost="ddev-${project}-db"
dburl="mysql://db:db@${dbhost}:3306/db"
appkey="base64:$(head -c 32 /dev/urandom | base64)"

# The site's published contract and generated code, made by the plugin inside the site.
(cd "$site" && ddev exec php artisan dovetail:contract:export --no-ansi) > "$work/contract.json"
(cd "$site" && ddev exec php artisan dovetail:generate rust --no-ansi) > "$work/dovetail.rs"
(cd "$site" && ddev exec php artisan dovetail:generate go --no-ansi) > "$work/dovetail.go"

docker run --rm -v "$here/../..":/app -v "$work":/work -w /app php:8.4-cli \
  php tests/runtime/checks.php /work/contract.json /work/dovetail_check.rs /work/dovetail_check.go

if [ "$which" = both ] || [ "$which" = rust ]; then
  [ -d "$work/rust" ] || git clone -q --depth 1 https://github.com/laravel/rust.git "$work/rust"
  cd "$work/rust"
  git checkout -q -- . && git clean -qfd src
  sed -i '' 's/"database-postgres"/"database-mysql"/' Cargo.toml
  sed -i '' 's#"postgres",#"mysql",#; s#postgres://postgres@127.0.0.1/laravel#mysql://root@127.0.0.1/laravel#' src/config/database.rs
  cp "$work/dovetail.rs" src/models/dovetail.rs
  echo 'pub mod dovetail;' >> src/models/mod.rs
  cp "$work/dovetail_check.rs" src/console/dovetail_check.rs
  printf 'mod dovetail_check;\n' | cat - src/console/mod.rs > src/console/mod.rs.new && mv src/console/mod.rs.new src/console/mod.rs
  docker run --rm --network "$network" \
    -v "$work/rust":/src -v dovetail-cargo-registry:/usr/local/cargo/registry -v dovetail-runtime-target:/src/target -w /src \
    -e APP_KEY="$appkey" -e DB_CONNECTION=mysql -e DATABASE_URL="$dburl" -e LOG_CHANNEL=stderr \
    rust:1.100-bookworm sh -c 'cargo run --quiet -- dovetail:check'
  cd "$here"
fi

if [ "$which" = both ] || [ "$which" = go ]; then
  [ -d "$work/go" ] || git clone -q --depth 1 https://github.com/laravel/go.git "$work/go"
  cd "$work/go"
  git checkout -q -- . && git clean -qfd commands models
  sed -i '' 's#"go.laravel.com/db/postgres"#"go.laravel.com/db/mysql"#; s#postgres.Driver#mysql.Driver#' bootstrap/app.go
  mkdir -p models/dovetail
  cp "$work/dovetail.go" models/dovetail/dovetail.go
  cp "$work/dovetail_check.go" commands/dovetail_check.go
  sed -i '' 's#&Inspire{},#\&Inspire{},\n\t\&DovetailCheck{},#' commands/commands.go
  docker run --rm --network "$network" \
    -v "$work/go":/src -v dovetail-go-cache:/go/pkg -w /src \
    -e APP_KEY="$appkey" -e DATABASE_URL="$dburl" -e LOG_CHANNEL=stderr -e CACHE_STORE=memory -e SESSION_DRIVER=memory -e QUEUE_CONNECTION=sync \
    golang:1.27-bookworm sh -c 'go mod tidy >/dev/null 2>&1; go run . dovetail:check'
  cd "$here"
fi
