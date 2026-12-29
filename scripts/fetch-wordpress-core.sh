#!/usr/bin/env bash
#
# Fetch the WordPress core files required by pg4wp's test bootstrap.
#
# Only five wp-includes files are needed; the full WordPress tree is not
# committed. The tarball is checked against a pinned SHA-256 and each extracted
# file is checked against its pinned SHA-256 checksum.
#
set -euo pipefail

SCRIPT_DIR="$(cd "$(dirname "${BASH_SOURCE[0]}")" && pwd)"
ROOT="$(cd "$SCRIPT_DIR/.." && pwd)"
# shellcheck source=versions.sh
. "$SCRIPT_DIR/versions.sh"

DEST="$ROOT/wp-includes"
CACHE="$ROOT/deps/cache"
TARBALL="$CACHE/wordpress-${WORDPRESS_VERSION}.tar.gz"
URL="https://wordpress.org/wordpress-${WORDPRESS_VERSION}.tar.gz"

die() {
  printf 'fetch-wordpress-core: %s\n' "$*" >&2
  exit 1
}

for tool in curl tar sha256sum; do
  command -v "$tool" >/dev/null 2>&1 || die "$tool is required"
done

mkdir -p "$CACHE"

if [[ ! -f "$TARBALL" ]] || ! printf '%s  %s\n' "$WORDPRESS_TARBALL_SHA256" "$TARBALL" | sha256sum -c - >/dev/null 2>&1; then
  rm -f "$TARBALL"
  printf 'Downloading WordPress %s\n' "$WORDPRESS_VERSION"
  curl -fL --proto '=https' --proto-redir '=https' --retry 3 --retry-delay 2 -o "$TARBALL.tmp" "$URL"
  mv "$TARBALL.tmp" "$TARBALL"
fi

printf '%s  %s\n' "$WORDPRESS_TARBALL_SHA256" "$TARBALL" | sha256sum -c -

TMP="$(mktemp -d "${TMPDIR:-/tmp}/wordpress.XXXXXX")"
cleanup() {
  rm -rf "$TMP"
}
trap cleanup EXIT

FILES="version.php cache.php class-wp-object-cache.php class-wpdb.php l10n.php"
for file in $FILES; do
  tar -xzf "$TARBALL" -C "$TMP" "wordpress/wp-includes/$file"
done

mkdir -p "$DEST"
for file in $FILES; do
  cp "$TMP/wordpress/wp-includes/$file" "$DEST/$file"
done

# SHA-256 checksums for the extracted WordPress 6.4.1 files.
(
  cd "$DEST"
  sha256sum -c - <<'EOF'
d22c74db3fc17721ee46686ee7e3bd5c1cfedc6243e8f68d138e646bbfed3bb7  version.php
2dbf3a3c1c4f0f92db29de9014b7a51b39ae8b1f6db5ccdc18abc875b19f0135  cache.php
7aa6ed6a393a671fc3afdcc3288af258ecac4b2d5ba574a8b0d3c35fceb28749  class-wp-object-cache.php
0a50407c75b6d2698df838a6aa88425bf9d598a62b1cf7150a00155c2a34fe37  class-wpdb.php
311263b3dfdc484237fa16225f551b734a3ab14d69925147685470263332311b  l10n.php
EOF
)

printf 'WordPress %s test fixtures ready at %s\n' "$WORDPRESS_VERSION" "$DEST"
