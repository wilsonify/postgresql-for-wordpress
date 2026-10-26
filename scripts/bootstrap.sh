#!/usr/bin/env bash
#
# Acquire the test-only dependencies (WordPress core fixtures and PHPUnit).
# Run from a clean checkout before the test suite; safe to re-run.
#
set -euo pipefail

SCRIPT_DIR="$(cd "$(dirname "${BASH_SOURCE[0]}")" && pwd)"
# These scripts are committed mode 644, so a fresh checkout cannot exec them
# directly; run them through bash so CI does not die on Permission denied.
bash "$SCRIPT_DIR/fetch-wordpress-core.sh"
bash "$SCRIPT_DIR/fetch-phpunit.sh"
