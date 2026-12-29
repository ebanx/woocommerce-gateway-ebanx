#!/usr/bin/env bash
set -euo pipefail

REPO_ROOT="$(cd "$(dirname "${BASH_SOURCE[0]}")/../.." && pwd)"
WP_VERSION="${EBANX_L3_WP_VERSION:-7.2}"
WC_VERSION="${EBANX_L3_WC_VERSION:-11.4.1}"
STORAGE_MODE="${EBANX_L3_STORAGE_MODE:-hpos}"
WORKDIR="${EBANX_L3_WORKDIR:-/tmp/ebanx-l3-site}"
CACHE_DIR="${EBANX_L3_CACHE_DIR:-${XDG_CACHE_HOME:-${HOME}/.cache}/ebanx-l3-cache}"

DB_HOST="${EBANX_L3_DB_HOST:-127.0.0.1}"
DB_PORT="${EBANX_L3_DB_PORT:-3306}"
DB_NAME="${EBANX_L3_DB_NAME:-ebanx_l3_test}"
DB_USER="${EBANX_L3_DB_USER:-root}"
DB_PASS="${EBANX_L3_DB_PASS:-root}"

if ! [[ "${DB_NAME}" =~ ^[a-zA-Z0-9_]+$ ]]; then
  echo "Invalid EBANX_L3_DB_NAME '${DB_NAME}': only ASCII letters, digits, and underscores are allowed." >&2
  exit 1
fi

WP_PORT="${EBANX_L3_WP_PORT:-18080}"
STUB_PORT="${EBANX_L3_STUB_PORT:-18081}"
STUB_STATE_DIR="${EBANX_L3_STUB_STATE_DIR:-${WORKDIR}/stub-state}"
WP_DEBUG_FLAG="${EBANX_L3_WP_DEBUG:-true}"

if [ -z "${EBANX_L3_CACHE_DIR:-}" ]; then
  mkdir -p -m 700 "${CACHE_DIR}"
else
  mkdir -p "${CACHE_DIR}"
fi

WP_ARCHIVE="${CACHE_DIR}/wordpress-${WP_VERSION}.tar.gz"
WC_ARCHIVE="${CACHE_DIR}/woocommerce.${WC_VERSION}.zip"

if [ ! -f "${WP_ARCHIVE}" ]; then
  echo "Downloading WordPress ${WP_VERSION}..."
  curl -fsSL "https://wordpress.org/wordpress-${WP_VERSION}.tar.gz" -o "${WP_ARCHIVE}.tmp"
  mv "${WP_ARCHIVE}.tmp" "${WP_ARCHIVE}"
fi

if [ ! -f "${WC_ARCHIVE}" ]; then
  echo "Downloading WooCommerce ${WC_VERSION}..."
  curl -fsSL "https://downloads.wordpress.org/plugin/woocommerce.${WC_VERSION}.zip" -o "${WC_ARCHIVE}.tmp"
  mv "${WC_ARCHIVE}.tmp" "${WC_ARCHIVE}"
fi

rm -rf "${WORKDIR}"
mkdir -p "${WORKDIR}" "${STUB_STATE_DIR}"

tar -xzf "${WP_ARCHIVE}" -C "${WORKDIR}" --strip-components=1
mkdir -p "${WORKDIR}/wp-content/plugins" "${WORKDIR}/wp-content/mu-plugins"

# Extract WooCommerce using php ZipArchive (no unzip binary required).
php -r '
  $zip = new ZipArchive();
  if ($zip->open($argv[1]) !== true) { fwrite(STDERR, "Failed to open WC zip\n"); exit(1); }
  $zip->extractTo($argv[2]);
  $zip->close();
' "${WC_ARCHIVE}" "${WORKDIR}/wp-content/plugins"

# Symlink plugin and install L3 transport stub mu-plugin.
ln -s "${REPO_ROOT}" "${WORKDIR}/wp-content/plugins/woocommerce-gateway-ebanx"
cp "${REPO_ROOT}/tests/l3-integration/mu-plugins/ebanx-l3-transport-stub.php" \
   "${WORKDIR}/wp-content/mu-plugins/ebanx-l3-transport-stub.php"

# Recreate clean MySQL database via PHP mysqli (works even without mysql CLI).
# Pass DB_PASS via environment rather than process argv.
EBANX_L3_DB_PASS="${DB_PASS}" php -r '
  $mysqli = @new mysqli($argv[1], $argv[2], (string) getenv("EBANX_L3_DB_PASS"), "", (int) $argv[3]);
  if ($mysqli->connect_errno) {
    fwrite(STDERR, "MySQL connect failed: " . $mysqli->connect_error . "\n");
    exit(1);
  }
  if (!preg_match("/^[a-zA-Z0-9_]+$/", $argv[4])) {
    fwrite(STDERR, "Invalid database name\n");
    exit(1);
  }
  $db = $argv[4];
  if (!$mysqli->query("DROP DATABASE IF EXISTS `{$db}`") || !$mysqli->query("CREATE DATABASE `{$db}` CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci")) {
    fwrite(STDERR, "MySQL database setup failed: " . $mysqli->error . "\n");
    exit(1);
  }
  $mysqli->close();
' "${DB_HOST}" "${DB_USER}" "${DB_PORT}" "${DB_NAME}"

# Generate wp-config.php with owner-only permissions.
(
  umask 077
  cat > "${WORKDIR}/wp-config.php" <<EOF
<?php
define( 'DB_NAME', '${DB_NAME}' );
define( 'DB_USER', '${DB_USER}' );
define( 'DB_PASSWORD', '${DB_PASS}' );
define( 'DB_HOST', '${DB_HOST}:${DB_PORT}' );
define( 'DB_CHARSET', 'utf8mb4' );
define( 'DB_COLLATE', '' );

define( 'AUTH_KEY',         'ebanx-l3-auth-key' );
define( 'SECURE_AUTH_KEY',  'ebanx-l3-secure-auth-key' );
define( 'LOGGED_IN_KEY',    'ebanx-l3-logged-in-key' );
define( 'NONCE_KEY',        'ebanx-l3-nonce-key' );
define( 'AUTH_SALT',        'ebanx-l3-auth-salt' );
define( 'SECURE_AUTH_SALT', 'ebanx-l3-secure-auth-salt' );
define( 'LOGGED_IN_SALT',   'ebanx-l3-logged-in-salt' );
define( 'NONCE_SALT',       'ebanx-l3-nonce-salt' );

\$table_prefix = 'wp_';

define( 'WP_DEBUG', ${WP_DEBUG_FLAG} );
define( 'WP_DEBUG_LOG', '${STUB_STATE_DIR}/wp-debug.log' );
define( 'WP_DEBUG_DISPLAY', false );
define( 'WP_HOME', 'http://127.0.0.1:${WP_PORT}' );
define( 'WP_SITEURL', 'http://127.0.0.1:${WP_PORT}' );
define( 'DISABLE_WP_CRON', true );

define( 'EBANX_L3_STUB_PORT', ${STUB_PORT} );
define( 'EBANX_L3_STUB_STATE_DIR', '${STUB_STATE_DIR}' );
define( 'EBANX_L3_PLUGIN_REALPATH', '${REPO_ROOT}' );
define( 'EBANX_L3_STORAGE_MODE', '${STORAGE_MODE}' );

if ( ! defined( 'ABSPATH' ) ) {
	define( 'ABSPATH', __DIR__ . '/' );
}
require_once ABSPATH . 'wp-settings.php';
error_reporting( E_ALL );
EOF
)
chmod 600 "${WORKDIR}/wp-config.php"

php "${REPO_ROOT}/tests/l3-integration/install-site.php" "${WORKDIR}" "${STORAGE_MODE}" "http://127.0.0.1:${WP_PORT}"
