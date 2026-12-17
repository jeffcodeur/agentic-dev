#!/usr/bin/env bash
# Smoke test : installe le package dans un Laravel neuf et déroule install → feature → status → uninstall.
# usage : smoke-laravel.sh <contrainte-laravel> <chemin-du-package>
set -euo pipefail
LV="$1"; PKG="$(cd "$2" && pwd)"
WORK="$(mktemp -d)"; cd "$WORK"
composer create-project "laravel/laravel:${LV}" app --no-interaction --prefer-dist --no-scripts
cd app
composer config repositories.agentic "{\"type\":\"path\",\"url\":\"${PKG}\",\"options\":{\"symlink\":false}}"
composer require "$(php -r 'echo json_decode(file_get_contents($argv[1]), true)["name"];' "${PKG}/composer.json"):@dev" --dev --no-interaction
php artisan list agentic | grep -q 'agentic:install'
php artisan agentic:install -i claude -i cursor --no-interaction
php artisan agentic:feature "Smoke test" | grep -q 'Mission créée'
php artisan agentic:status | grep -q 'active'
echo '{"tool_name":"Bash","tool_input":{"command":"rm -rf /"}}' | vendor/bin/agentic hook:pretool | grep -q '"deny"'
php artisan agentic:uninstall --no-interaction
test ! -e .claude/agents/orchestrator.md
echo "Smoke Laravel ${LV} : OK"
