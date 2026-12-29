# Pinned test dependencies. Keep this file as the single source of versions.
#
# WordPress 6.4.1 is the version the repository's wp-includes fixtures were
# taken from. Do not bump it without re-running the test suite.
WORDPRESS_VERSION="6.4.1"
WORDPRESS_TARBALL_SHA256="345dedbd535462528fbedbc967333b76319f94e513e155259b80321cf1737ddc"

# PHPUnit 10.4.2 is the version previously committed in tests/tools. It matches
# the phar hash below byte-for-byte.
PHPUNIT_VERSION="10.4.2"
PHPUNIT_SHA256="cba152b9ef2aa67890d1b03a237b868f5257f540c36a94f521901642a42baa3c"

# Download a pinned artifact over HTTPS only, following HTTPS redirects only.
download_file() {
  curl -fL --proto '=https' --proto-redir '=https' --retry 3 --retry-delay 2 -o "$2.tmp" "$1"
  mv "$2.tmp" "$2"
}
