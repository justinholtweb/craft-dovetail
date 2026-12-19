#!/bin/bash
# Compiles Dovetail's generated Rust and Go against the real frameworks, in Docker.
# Usage: tests/compile/run.sh [rust|go]   (both by default)
set -euo pipefail
here=$(cd "$(dirname "$0")" && pwd)
root=$(cd "$here/../.." && pwd)
which=${1:-both}

docker run --rm -v "$root":/app -w /app php:8.4-cli php tests/compile/generate.php

if [ "$which" = both ] || [ "$which" = go ]; then
  docker run --rm -v "$here/go":/src -v dovetail-go-cache:/go/pkg -w /src golang:1.27-bookworm \
    sh -c 'go mod tidy >/dev/null 2>&1; test -z "$(gofmt -l .)" || { echo "gofmt would change:"; gofmt -d .; exit 1; }; go vet ./... && go build ./... && echo "go: ok"'
fi

if [ "$which" = both ] || [ "$which" = rust ]; then
  docker run --rm -v "$here/rust":/src -v dovetail-cargo-registry:/usr/local/cargo/registry -v dovetail-cargo-target:/src/target -w /src rust:1.100-bookworm \
    sh -c 'cargo check --quiet 2>&1 && echo "rust: ok"'
fi
