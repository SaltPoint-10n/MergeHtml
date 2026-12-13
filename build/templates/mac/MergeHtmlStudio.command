#!/usr/bin/env bash
set -euo pipefail
MGH_INSTALL_DIR="$(cd "$(dirname "$0")" && pwd)"
cd "$MGH_INSTALL_DIR"
export PHPRC="$MGH_INSTALL_DIR/runtime/php"
export PHP_INI_SCAN_DIR=""
exec "$MGH_INSTALL_DIR/runtime/php/php" "$MGH_INSTALL_DIR/mghstudio/index.php" serve --open "$@"
