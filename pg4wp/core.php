<?php
/**
 * @package PostgreSQL_For_Wordpress
 * @version $Id$
 * @author    Hawk__, www.hawkix.net
 */

/**
* This file does all the initialisation tasks
*/

// This is required by class-wpdb so we must load it first
require_once ABSPATH . '/wp-includes/version.php';
// A drop-in (object-cache.php) supplies WP_Object_Cache and the wp_cache_*
// API itself. Loading cache.php here would define them too early and stop
// WordPress from ever loading the drop-in.
if ( ! defined( 'WP_CONTENT_DIR' ) || ! file_exists( WP_CONTENT_DIR . '/object-cache.php' ) ) {
    require_once ABSPATH . '/wp-includes/cache.php';
}
require_once ABSPATH . '/wp-includes/l10n.php';

// Load the driver defined in 'db.php'
require_once PG4WP_ROOT . '/driver_' . DB_DRIVER . '.php';

// This loads up the wpdb class applying appropriate changes to it
$replaces = array(
    'define( '    => '// define( ',
    'class wpdb'    => 'class wpdb2',
    'new wpdb'    => 'new wpdb2',
    'instanceof mysqli_result' => 'instanceof \PgSql\Result',
    'instanceof mysqli' => 'instanceof \PgSql\Connection',
    '$this->dbh->connect_errno' => 'wpsqli_connect_error()',
    'mysqli_'    => 'wpsqli_',
    'is_resource'    => 'wpsqli_is_resource',
    '<?php'        => '',
    '?>'        => '',
);

$pg4wpWpdbSource = str_replace(array_keys($replaces), array_values($replaces), file_get_contents(ABSPATH . '/wp-includes/class-wpdb.php'));
$pg4wpWpdbFile = tempnam(sys_get_temp_dir(), 'pg4wp');
file_put_contents($pg4wpWpdbFile, '<?php ' . $pg4wpWpdbSource);
require_once $pg4wpWpdbFile;
unlink($pg4wpWpdbFile);

// Create wpdb object if not already done
if (!isset($wpdb) && defined('DB_USER')) {
    $wpdb = new wpdb2(DB_USER, DB_PASSWORD, DB_NAME, DB_HOST);
}
