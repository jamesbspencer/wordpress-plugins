#!/usr/bin/env bash
#
# Test bin/list-plugins.sh and bin/package.sh against sample plugins in a temporary folder.

set -euo pipefail
cd "$(dirname "${BASH_SOURCE[0]}")/.."

tmp="$(mktemp -d)"
trap 'rm -rf -- "${tmp:?}"' EXIT
cp -R bin LICENSE "$tmp/"
cd "$tmp"

fail() {
    printf 'FAIL: %s\n' "$1" >&2
    exit 1
}
equals() { [[ "$2" == "$3" ]] || fail "$1: expected '$2', got '$3'"; }
fails() { if "${@:2}" > /dev/null 2>&1; then fail "$1: expected an error"; fi; }

# Usage: plugin <folder> <main file> [version]
plugin() {
    mkdir -p "plugins/$1"
    printf '<?php\n/*\n * Plugin Name: Sample\n * Version: %s\n * Requires at least: 6.5\n * Requires PHP: 8.1\n */\n' \
        "${3-1.0}" > "plugins/$1/$2"
}

# Header styles WordPress accepts.
plugin good good.php 1.2.0-beta
mkdir plugins/crlf plugins/oneline
printf '<?php\r\n/*\r\n * plugin name: Caf\xe9\r\n * Version: 2.1\r\n * Requires at least: 6.5\r\n * Requires PHP: 8.1\r\n * Requires Plugins: bbpress,  members\r\n */\r\n' > plugins/crlf/crlf.php
printf '<?php /* Plugin Name: One line */\n# Version: 3.0 */\n# Requires at least: 6.5\n# Requires PHP: 8.1\n' > plugins/oneline/oneline.php
equals 'all plugins are found' 'crlf 2.1,good 1.2.0-beta,oneline 3.0' \
    "$(bin/list-plugins.sh --check | jq -r 'map("\(.name) \(.version)") | join(",")')"
equals 'required plugins are split' 'bbpress|members' \
    "$(bin/list-plugins.sh | jq -r '.[] | select(.name == "crlf") | .requires | join("|")')"

# Release tags.
equals 'a tag selects one plugin' 'good' "$(bin/list-plugins.sh good-v1.2.0-beta | jq -r 'map(.name) | join(",")')"
fails 'wrong version in tag' bin/list-plugins.sh good-v9
fails 'unknown plugin in tag' bin/list-plugins.sh other-v1.0

# A broken plugin is reported, but does not hold up the others.
plugin misnamed other.php
fails 'misnamed main file' bin/list-plugins.sh --check
equals 'other plugins are still listed' '3' "$(bin/list-plugins.sh 2> /dev/null | jq length)"
rm plugins/misnamed/other.php
plugin noversion noversion.php ''
fails 'missing Version header' bin/list-plugins.sh --check
fails 'tag for a broken plugin' bin/list-plugins.sh noversion-v
rm plugins/noversion/noversion.php

mkdir outside
cp plugins/good/good.php outside/outside.php
fails 'plugin outside the plugins folder' bin/list-plugins.sh --check
rm outside/outside.php
bin/list-plugins.sh --check > /dev/null

# Packaging.
mkdir -p plugins/good/{tests,inc/tests}
touch plugins/good/{.env,..env,inc/.hidden,inc/a.php,inc/tests/b.php,tests/GoodTest.php}
bin/package.sh good > /dev/null
equals 'zip contents' 'good/LICENSE good/good.php good/inc/a.php good/inc/tests/b.php' \
    "$(unzip -Z1 dist/good-1.2.0-beta.zip | grep -v '/$' | LC_ALL=C sort | paste -sd ' ')"
fails 'packaging an unknown plugin' bin/package.sh nope
ln -s /etc/hostname plugins/good/link
fails 'packaging a symbolic link' bin/package.sh good

printf 'All script tests passed\n'
