#!/usr/bin/env bash
#
# Print every valid plugin in the plugins folder as a JSON array. Plugins with problems are
# left out and reported on stderr, so one bad header does not hold up the others.
#
# Usage: bin/list-plugins.sh [--check | TAG]
#
#   --check  Also fail if any plugin has a problem.
#   TAG      A release tag (<name>-v<version>). Print only that plugin, and fail if the
#            tag does not match its Version header.

set -euo pipefail
export LC_ALL=C
cd "$(dirname "${BASH_SOURCE[0]}")/.."

problems=0
problem() {
    printf 'Error: %s\n' "$1" >&2
    problems=1
}

# Print the value of a plugin header, or nothing if it is absent. Follows the rules of
# WordPress's get_file_data(): first 8 KB, any case, and an optional "<?php" before it.
header() {
    head -c 8192 "$1" | tr '\r' '\n' \
        | sed -nE "s/^([ \t]*<\?php)?[ \t\/*#@]*$2:(.*)\$/\2/Ip" \
        | sed -nE '1{s/[[:space:]]*(\*\/|\?>).*//; s/^[[:space:]]+//; s/[[:space:]]+$//; p}'
}

plugins='[]'

for file in *.php */*.php; do
    if [[ -f "$file" && -n "$(header "$file" 'Plugin Name')" ]]; then
        problem "$file has a plugin header, but plugins must be in plugins/<name>/<name>.php"
    fi
done

for dir in plugins/*/; do
    dir="${dir%/}"
    name="${dir##*/}"
    main="$dir/$name.php"

    if [[ ! -f "$main" || -z "$(header "$main" 'Plugin Name')" ]]; then
        for file in "$dir"/*.php; do
            if [[ -f "$file" && -n "$(header "$file" 'Plugin Name')" ]]; then
                problem "$file has a plugin header, but the main file must be $main"
            fi
        done
        continue
    fi

    version="$(header "$main" 'Version')"
    wp="$(header "$main" 'Requires at least')"
    php="$(header "$main" 'Requires PHP')"

    if [[ ! "$name" =~ ^[a-z0-9-]+$ ]]; then
        problem "$name: use only lowercase letters, digits and hyphens"
    elif [[ ! "$version" =~ ^[0-9]+(\.[0-9]+)*(-[0-9A-Za-z.]+)?$ ]]; then
        problem "$main: missing or invalid Version header"
    elif [[ ! "$wp" =~ ^[0-9]+\.[0-9]+(\.[0-9]+)?$ ]]; then
        problem "$main: missing or invalid 'Requires at least' header (use a version like 6.5)"
    elif [[ ! "$php" =~ ^[0-9]+\.[0-9]+$ ]]; then
        problem "$main: missing or invalid 'Requires PHP' header (use a version like 8.1)"
    else
        plugins="$(jq -c \
            --arg name "$name" --arg version "$version" --arg wp "$wp" --arg php "$php" \
            --arg requires "$(header "$main" 'Requires Plugins' | tr -d '[:space:]')" \
            '. + [{$name, $version, $wp, $php, requires: ($requires | split(",") | map(select(. != "")))}]' \
            <<< "$plugins")"
    fi
done

case "${1:-}" in
    '') ;;
    --check) ((problems == 0)) || exit 1 ;;
    *) plugins="$(jq -c --arg tag "$1" 'map(select("\(.name)-v\(.version)" == $tag))' <<< "$plugins")" ;;
esac

if [[ "$plugins" == '[]' ]]; then
    printf 'Error: no valid plugin found%s\n' "${1:+ for $1}" >&2
    exit 1
fi
printf '%s\n' "$plugins"
