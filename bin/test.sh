#!/usr/bin/env bash
#
# Test one plugin in a real WordPress with its required plugins.
#
# Usage: bin/test.sh <plugin> <min|latest>
#
# "min" uses the newest patch of the plugin's "Requires at least" version of WordPress,
# such as 6.5.15 for 6.5. The PHP version is whichever "php" is on the PATH.
# WARNING: this deletes the wptests_ tables in the test database. Never use a live one.
#
# Database settings: DB_HOST (127.0.0.1), DB_USER (root), DB_PASSWORD (root),
# DB_NAME (wordpress_test, must already exist).

set -euo pipefail
cd "$(dirname "${BASH_SOURCE[0]}")/.."

usage='Usage: bin/test.sh <plugin> <min|latest>'
name="${1:?$usage}"
target="${2:?$usage}"
info="$(bin/list-plugins.sh | jq -ec --arg name "$name" '.[] | select(.name == $name)')"

case "$target" in
    min)
        wp="$(jq -r .wp <<< "$info")"
        [[ "$wp" == *.*.* ]] || wp="$wp.0"
        constraint="~$wp"
        ;;
    latest) constraint='*' ;;
    *) printf '%s\n' "$usage" >&2; exit 1 ;;
esac

work="$PWD/build/$name-$target"
rm -rf -- "${PWD:?}/build/${name:?}-${target:?}"
mkdir -p "$work"

# The test library's version decides the WordPress version, so the two always match.
printf '{}\n' > "$work/composer.json"
composer require --working-dir="$work" --no-interaction --no-progress \
    "wp-phpunit/wp-phpunit:$constraint" 'phpunit/phpunit:^9.6' 'yoast/phpunit-polyfills:^3.1'
wp="$(composer show --working-dir="$work" --format=json wp-phpunit/wp-phpunit | jq -r '.versions[0]')"
wp="${wp%.0}"

download() {
    curl -fsSL --retry 3 -o "$work/download.zip" "$1"
    unzip -q "$work/download.zip" -d "$2"
}

printf 'Testing %s with WordPress %s and PHP %s\n' "$name" "$wp" "$(php -r 'echo PHP_VERSION;')"
download "https://wordpress.org/wordpress-$wp.zip" "$work"

plugins_dir="$work/wordpress/wp-content/plugins"
while read -r slug; do
    if [[ -d "plugins/$slug" ]]; then
        cp -R "plugins/$slug" "$plugins_dir/"
    else
        download "https://downloads.wordpress.org/plugin/$slug.latest-stable.zip" "$plugins_dir"
    fi
done < <(jq -r '.requires[]' <<< "$info")
cp -R "plugins/$name" "$plugins_dir/"

export WP_TESTS_DIR="$work/vendor/wp-phpunit/wp-phpunit"
export WP_PHPUNIT__TESTS_CONFIG="$PWD/tests/wp-tests-config.php"
export WP_TESTS_PHPUNIT_POLYFILLS_PATH="$work/vendor/yoast/phpunit-polyfills"
export WP_TEST_ROOT="$work/wordpress/"
export PLUGIN_UNDER_TEST="$name"
PLUGIN_REQUIRES="$(jq -r '.requires | join(",")' <<< "$info")"
export PLUGIN_REQUIRES

# Usage: run_phpunit <0|1: load the plugin first> <tests>
run_phpunit() {
    local log="$work/junit-$1.xml"
    PLUGIN_LOAD="$1" "$work/vendor/bin/phpunit" --no-configuration --do-not-cache-result \
        --colors=auto --fail-on-empty-test-suite --log-junit "$log" \
        --bootstrap tests/bootstrap.php "$2"

    # PHP reports success if a plugin calls exit, so check that PHPUnit wrote its results.
    if [[ ! -s "$log" ]]; then
        printf 'Error: the tests stopped early. Does %s call exit or die?\n' "$name" >&2
        return 1
    fi
}

run_phpunit 0 tests/ActivationTest.php

if [[ -d "plugins/$name/tests" ]]; then
    if [[ -z "$(find "plugins/$name/tests" -name '*Test.php' -print -quit)" ]]; then
        printf 'Error: plugins/%s/tests has no *Test.php files\n' "$name" >&2
        exit 1
    fi
    run_phpunit 1 "$plugins_dir/$name/tests"
fi
