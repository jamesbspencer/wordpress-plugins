#!/usr/bin/env bash
#
# Check one plugin for PHP syntax errors, security problems and PHP compatibility.
# Run "composer install" first.
#
# Usage: bin/lint.sh <plugin>

set -euo pipefail
cd "$(dirname "${BASH_SOURCE[0]}")/.."

name="${1:?Usage: bin/lint.sh <plugin>}"
php="$(bin/list-plugins.sh | jq -er --arg name "$name" '.[] | select(.name == $name) | .php')"

find "plugins/$name" -name '*.php' -print0 | xargs -0 -n1 php -l
vendor/bin/phpcs --runtime-set testVersion "$php-" "plugins/$name"
