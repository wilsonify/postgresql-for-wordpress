<?php

// Minimal bootstrap for SQL rewrite tests that does not load WordPress.
if (!defined('PG4WP_ROOT')) {
    define('PG4WP_ROOT', dirname(__DIR__, 2) . '/pg4wp');
}
if (!defined('PG4WP_DEBUG')) {
    define('PG4WP_DEBUG', false);
}
if (!defined('PG4WP_LOG_ERRORS')) {
    define('PG4WP_LOG_ERRORS', false);
}
if (!defined('PG4WP_LOG')) {
    define('PG4WP_LOG', sys_get_temp_dir() . '/');
}

require_once PG4WP_ROOT . '/driver_pgsql_rewrite.php';

// Lightweight wpdb shape used by the rewriters. The snake_case properties are
// the public WordPress wpdb API names (for example $wpdb->term_taxonomy).
$GLOBALS['wpdb'] = new class () {
    public $prefix = 'wp_';
    public $options = 'wp_options';
    public $posts = 'wp_posts';
    public $postmeta = 'wp_postmeta';
    public $comments = 'wp_comments';
    public $commentmeta = 'wp_commentmeta';
    public $terms = 'wp_terms';
    public $termmeta = 'wp_termmeta';
    public $term_taxonomy = 'wp_term_taxonomy';
    public $term_relationships = 'wp_term_relationships';
    public $users = 'wp_users';
    public $usermeta = 'wp_usermeta';
    public $sitemeta = 'wp_sitemeta';
    public $categories = 'wp_categories';
};
