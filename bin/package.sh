#!/usr/bin/env bash
#
# Build dist/<plugin>-<version>.zip, ready to upload to WordPress.
# Leaves out the plugin's tests folder and hidden files.
#
# Usage: bin/package.sh <plugin>

set -euo pipefail
cd "$(dirname "${BASH_SOURCE[0]}")/.."

name="${1:?Usage: bin/package.sh <plugin>}"
version="$(bin/list-plugins.sh | jq -er --arg name "$name" '.[] | select(.name == $name) | .version')"
zip="$PWD/dist/$name-$version.zip"

# zip would replace a link with whatever it points to, even outside the plugin.
link="$(find "plugins/$name" -type l -print -quit)"
if [[ -n "$link" ]]; then
    printf 'Error: %s is a symbolic link\n' "$link" >&2
    exit 1
fi

stage="$(mktemp -d)"
trap 'rm -rf -- "${stage:?}"' EXIT

mkdir "$stage/$name"
tar -C "plugins/$name" --exclude='./tests' --exclude='*/.?*' -cf - . | tar -C "$stage/$name" -xf -
[[ -e "$stage/$name/LICENSE" ]] || cp LICENSE "$stage/$name/LICENSE"

mkdir -p dist
rm -f -- "$zip"
(cd "$stage" && zip -qrX "$zip" "$name")
printf '%s\n' "dist/$name-$version.zip"
