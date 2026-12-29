<?php

const WP_TEST_COLS_DROP = 'DROP TABLE IF EXISTS wp_test_cols';
const WP_TEST_STR_DROP = 'DROP TABLE IF EXISTS wp_test_str';
const WP_TEST_STR_CREATE = 'CREATE TABLE wp_test_str (id int NOT NULL, name varchar(30) NOT NULL)';
const WP_TEST_STR_INSERT = "INSERT INTO wp_test_str (id, name) VALUES (1, 'Alpha'), (2, 'beta'), (3, 'Gamma123')";
const WP_TEST_DATES_DROP = 'DROP TABLE IF EXISTS wp_test_dates';
const WP_TEST_DATES_CREATE = 'CREATE TABLE wp_test_dates (id int NOT NULL, created_at datetime NOT NULL)';
const WP_TEST_COLS_CREATE = 'CREATE TABLE wp_test_cols (id int NOT NULL, name varchar(50) NOT NULL, created_at datetime, PRIMARY KEY (id))';

$itemsSetup = [
    "DROP TABLE IF EXISTS wp_test_items",
    "CREATE TABLE wp_test_items (id bigint(20) unsigned NOT NULL AUTO_INCREMENT, sku varchar(32) NOT NULL, price decimal(10,2) NOT NULL DEFAULT 0.00, active tinyint(1) NOT NULL DEFAULT 1, notes longtext, created_at datetime NOT NULL DEFAULT CURRENT_TIMESTAMP, PRIMARY KEY (id), UNIQUE KEY sku_unique (sku), KEY active_idx (active)) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_520_ci",
];

return [
    [
        'name' => 'show_tables_like',
        'setup' => [
            'DROP TABLE IF EXISTS wp_test_alpha',
            'CREATE TABLE wp_test_alpha (id int NOT NULL, PRIMARY KEY (id))',
        ],
        'sql' => "SHOW TABLES LIKE 'wp_test_%'",
        'compare' => true,
    ],
    [
        'name' => 'show_columns_fields',
        'setup' => [
            WP_TEST_COLS_DROP,
            'CREATE TABLE wp_test_cols (id int NOT NULL, name varchar(50) NOT NULL, created_at datetime, PRIMARY KEY (id), UNIQUE KEY name_key (name))',
        ],
        'sql' => 'SHOW COLUMNS FROM wp_test_cols',
        'compare' => false,
        'expect_pg_column' => ['index' => 0, 'values' => ['id', 'name', 'created_at']],
    ],
    [
        'name' => 'show_full_columns_metadata',
        'setup' => [
            WP_TEST_COLS_DROP,
            WP_TEST_COLS_CREATE,
        ],
        'sql' => 'SHOW FULL COLUMNS FROM wp_test_cols',
        'compare' => false,
        'expect_pg_row_count' => 3,
    ],
    [
        'name' => 'describe_table',
        'setup' => [
            WP_TEST_COLS_DROP,
            WP_TEST_COLS_CREATE,
        ],
        'sql' => 'DESCRIBE wp_test_cols',
        'compare' => false,
        'expect_pg_column' => ['index' => 0, 'values' => ['id', 'name', 'created_at']],
    ],
    [
        'name' => 'show_index',
        'setup' => [
            WP_TEST_COLS_DROP,
            'CREATE TABLE wp_test_cols (id int NOT NULL, name varchar(50) NOT NULL, PRIMARY KEY (id), UNIQUE KEY name_key (name))',
        ],
        'sql' => "SHOW INDEX FROM wp_test_cols WHERE Key_name = 'PRIMARY'",
        'compare' => false,
        'expect_pg_column' => ['index' => 2, 'values' => ['PRIMARY']],
    ],
    [
        'name' => 'show_variables_sql_mode',
        'sql' => "SHOW VARIABLES LIKE 'sql_mode'",
        'compare' => false,
        'expect_pg_rows' => [['sql_mode', '']],
    ],
    [
        'name' => 'show_variables_max_packet',
        'sql' => "SHOW VARIABLES LIKE 'max_allowed_packet'",
        'compare' => false,
        'expect_pg_rows' => [['max_allowed_packet', '1073741824']],
    ],
    [
        'name' => 'select_version',
        'sql' => 'SELECT VERSION()',
        'compare' => false,
        'expect_pg_rows' => [['8.4.0']],
    ],
    [
        'name' => 'information_schema_myisam',
        'sql' => "SELECT TABLE_NAME FROM information_schema.TABLES WHERE TABLE_SCHEMA = DATABASE() AND ENGINE = 'MyISAM'",
        'compare' => true,
    ],
    [
        'name' => 'create_table_mysql_options_and_types',
        'setup' => [
            'DROP TABLE IF EXISTS wp_test_items',
        ],
        'steps' => [
            "CREATE TABLE wp_test_items (id bigint(20) unsigned NOT NULL AUTO_INCREMENT, sku varchar(32) NOT NULL, price decimal(10,2) NOT NULL DEFAULT 0.00, active tinyint(1) NOT NULL DEFAULT 1, notes longtext, payload longblob, status enum('new','done') NOT NULL DEFAULT 'new', created_at datetime NOT NULL DEFAULT CURRENT_TIMESTAMP, updated_at timestamp NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP, PRIMARY KEY (id), UNIQUE KEY sku_unique (sku), KEY active_idx (active)) ENGINE=InnoDB AUTO_INCREMENT=1 DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_520_ci",
            "INSERT INTO wp_test_items (sku, price, active, notes, status) VALUES ('b', 2.50, 1, 'hello', 'new'), ('a', 1.00, 0, 'world', 'done')",
            "SELECT sku, price, active, status FROM wp_test_items ORDER BY sku DESC",
        ],
        'ordered' => true,
    ],
    [
        'name' => 'alter_table_add_column_and_index',
        'setup' => [
            'DROP TABLE IF EXISTS wp_test_alter',
            'CREATE TABLE wp_test_alter (id int NOT NULL, name varchar(20) NOT NULL, PRIMARY KEY (id))',
        ],
        'steps' => [
            'ALTER TABLE wp_test_alter ADD COLUMN active tinyint(1) NOT NULL DEFAULT 1',
            'ALTER TABLE wp_test_alter ADD INDEX name_idx (name)',
            'ALTER TABLE wp_test_alter ADD UNIQUE INDEX id_name_idx (id, name)',
            "INSERT INTO wp_test_alter (id, name, active) VALUES (1, 'one', 1)",
            "SELECT id, name, active FROM wp_test_alter ORDER BY id",
        ],
        'ordered' => true,
    ],
    [
        'name' => 'insert_basic_and_select',
        'setup' => $itemsSetup,
        'steps' => [
            "INSERT INTO wp_test_items (sku, price, active, notes) VALUES ('one', 1.25, 1, 'note')",
            "SELECT sku, price, active, notes FROM wp_test_items ORDER BY sku",
        ],
        'ordered' => true,
    ],
    [
        'name' => 'insert_ignore_duplicate',
        'setup' => [
            'DROP TABLE IF EXISTS wp_test_ignore',
            'CREATE TABLE wp_test_ignore (id int NOT NULL AUTO_INCREMENT, sku varchar(20) NOT NULL, PRIMARY KEY (id), UNIQUE KEY sku_unique (sku))',
        ],
        'steps' => [
            "INSERT INTO wp_test_ignore (sku) VALUES ('a')",
            "INSERT IGNORE INTO wp_test_ignore (sku) VALUES ('a'), ('b')",
            'SELECT sku FROM wp_test_ignore ORDER BY sku',
        ],
        'ordered' => true,
    ],
    [
        'name' => 'on_duplicate_key_options',
        'setup' => [
            'DROP TABLE IF EXISTS wp_options',
            'CREATE TABLE wp_options (option_id bigint(20) unsigned NOT NULL AUTO_INCREMENT, option_name varchar(191) NOT NULL, option_value longtext NOT NULL, autoload varchar(20) NOT NULL, PRIMARY KEY (option_id), UNIQUE KEY option_name (option_name))',
        ],
        'steps' => [
            "INSERT INTO wp_options (option_name, option_value, autoload) VALUES ('siteurl', 'https://one.example', 'yes') ON DUPLICATE KEY UPDATE option_value = VALUES(option_value), autoload = VALUES(autoload)",
            "INSERT INTO wp_options (option_name, option_value, autoload) VALUES ('siteurl', 'https://two.example', 'no') ON DUPLICATE KEY UPDATE option_value = VALUES(option_value), autoload = VALUES(autoload)",
            "SELECT option_name, option_value, autoload FROM wp_options WHERE option_name = 'siteurl'",
        ],
    ],
    [
        'name' => 'on_duplicate_key_sessions',
        'setup' => [
            'DROP TABLE IF EXISTS wp_woocommerce_sessions',
            'CREATE TABLE wp_woocommerce_sessions (session_id bigint(20) unsigned NOT NULL AUTO_INCREMENT, session_key varchar(32) NOT NULL, session_value longtext NOT NULL, session_expiry bigint(20) unsigned NOT NULL, PRIMARY KEY (session_id), UNIQUE KEY session_key (session_key))',
        ],
        'steps' => [
            "INSERT INTO wp_woocommerce_sessions (session_key, session_value, session_expiry) VALUES ('abc123', 'first', 100) ON DUPLICATE KEY UPDATE session_value = VALUES(session_value), session_expiry = VALUES(session_expiry)",
            "INSERT INTO wp_woocommerce_sessions (session_key, session_value, session_expiry) VALUES ('abc123', 'second', 200) ON DUPLICATE KEY UPDATE session_value = VALUES(session_value), session_expiry = VALUES(session_expiry)",
            "SELECT session_key, session_value, session_expiry FROM wp_woocommerce_sessions",
        ],
    ],
    [
        'name' => 'replace_into_options',
        'setup' => [
            'DROP TABLE IF EXISTS wp_options',
            'CREATE TABLE wp_options (option_id bigint(20) unsigned NOT NULL AUTO_INCREMENT, option_name varchar(191) NOT NULL, option_value longtext NOT NULL, autoload varchar(20) NOT NULL, PRIMARY KEY (option_id), UNIQUE KEY option_name (option_name))',
        ],
        'steps' => [
            "REPLACE INTO wp_options (option_name, option_value, autoload) VALUES ('blogname', 'One', 'yes')",
            "REPLACE INTO wp_options (option_name, option_value, autoload) VALUES ('blogname', 'Two', 'no')",
            "SELECT option_name, option_value, autoload FROM wp_options WHERE option_name = 'blogname'",
        ],
    ],
    [
        'name' => 'insert_set_syntax',
        'setup' => $itemsSetup,
        'steps' => [
            "INSERT INTO wp_test_items SET sku = 'set', price = 3.50, active = 1",
            "SELECT sku, price, active FROM wp_test_items",
        ],
    ],
    [
        'name' => 'update_order_by_limit',
        'setup' => [
            'DROP TABLE IF EXISTS wp_test_update',
            'CREATE TABLE wp_test_update (id int NOT NULL AUTO_INCREMENT, name varchar(20) NOT NULL, active tinyint(1) NOT NULL DEFAULT 1, PRIMARY KEY (id))',
            "INSERT INTO wp_test_update (name) VALUES ('a'), ('b'), ('c')",
        ],
        'steps' => [
            'UPDATE wp_test_update SET active = 0 ORDER BY id ASC LIMIT 1',
            'SELECT id, name, active FROM wp_test_update ORDER BY id',
        ],
        'ordered' => true,
    ],
    [
        'name' => 'update_join_action_scheduler',
        'setup' => [
            'DROP TABLE IF EXISTS wp_test_actions',
            'DROP TABLE IF EXISTS wp_test_claims',
            'CREATE TABLE wp_test_actions (action_id int NOT NULL, claim_id int NOT NULL, status varchar(20) NOT NULL)',
            'CREATE TABLE wp_test_claims (claim_id int NOT NULL, claim_status varchar(20) NOT NULL)',
            "INSERT INTO wp_test_actions (action_id, claim_id, status) VALUES (1, 7, 'pending'), (2, 8, 'pending')",
            "INSERT INTO wp_test_claims (claim_id, claim_status) VALUES (7, 'active'), (8, 'active')",
        ],
        'steps' => [
            "UPDATE wp_test_actions a JOIN wp_test_claims c ON a.claim_id = c.claim_id SET a.status = 'failed' WHERE c.claim_id = 7",
            'SELECT action_id, status FROM wp_test_actions ORDER BY action_id',
        ],
        'ordered' => true,
    ],
    [
        'name' => 'update_cast_as_binary',
        'setup' => [
            'DROP TABLE IF EXISTS wp_test_sessions',
            'CREATE TABLE wp_test_sessions (session_key varchar(32) NOT NULL, session_value longtext NOT NULL, PRIMARY KEY (session_key))',
            "INSERT INTO wp_test_sessions (session_key, session_value) VALUES ('abc', 'old')",
        ],
        'steps' => [
            "UPDATE wp_test_sessions SET session_value = 'new' WHERE CAST(session_key AS BINARY) = CAST('abc' AS BINARY)",
            'SELECT session_key, session_value FROM wp_test_sessions',
        ],
    ],
    [
        'name' => 'update_cast_as_binary_backtick_identifier',
        'setup' => [
            'DROP TABLE IF EXISTS wp_test_sessions',
            'CREATE TABLE wp_test_sessions (session_key varchar(32) NOT NULL, session_value longtext NOT NULL, PRIMARY KEY (session_key))',
            "INSERT INTO wp_test_sessions (session_key, session_value) VALUES ('abc', 'old')",
        ],
        'steps' => [
            "UPDATE wp_test_sessions SET session_value = 'new' WHERE session_key = 'abc' AND CAST(`session_value` AS BINARY) = CAST('old' AS BINARY)",
            'SELECT session_key, session_value FROM wp_test_sessions',
        ],
    ],
    [
        'name' => 'delete_order_by_limit',
        'setup' => [
            'DROP TABLE IF EXISTS wp_test_delete',
            'CREATE TABLE wp_test_delete (id int NOT NULL AUTO_INCREMENT, name varchar(20) NOT NULL, PRIMARY KEY (id))',
            "INSERT INTO wp_test_delete (name) VALUES ('a'), ('b'), ('c')",
        ],
        'steps' => [
            'DELETE FROM wp_test_delete ORDER BY id ASC LIMIT 1',
            'SELECT id, name FROM wp_test_delete ORDER BY id',
        ],
        'ordered' => true,
    ],
    [
        'name' => 'select_like_case_insensitive',
        'setup' => [
            WP_TEST_STR_DROP,
            WP_TEST_STR_CREATE,
            WP_TEST_STR_INSERT,
        ],
        'steps' => [
            "SELECT id, name FROM wp_test_str WHERE name LIKE 'alpha' ORDER BY id",
        ],
        'ordered' => true,
    ],
    [
        'name' => 'select_regexp_rlike',
        'setup' => [
            WP_TEST_STR_DROP,
            WP_TEST_STR_CREATE,
            WP_TEST_STR_INSERT,
        ],
        'steps' => [
            "SELECT id FROM wp_test_str WHERE name REGEXP '^[A-Z]' ORDER BY id",
        ],
        'ordered' => true,
    ],
    [
        'name' => 'select_order_by_field',
        'setup' => [
            WP_TEST_STR_DROP,
            WP_TEST_STR_CREATE,
            WP_TEST_STR_INSERT,
        ],
        'steps' => [
            "SELECT name FROM wp_test_str ORDER BY FIELD(name, 'Gamma123', 'Alpha', 'beta')",
        ],
        'ordered' => true,
    ],
    [
        'name' => 'select_group_concat',
        'setup' => [
            WP_TEST_STR_DROP,
            WP_TEST_STR_CREATE,
            WP_TEST_STR_INSERT,
        ],
        'steps' => [
            "SELECT GROUP_CONCAT(name ORDER BY id SEPARATOR '|') AS names FROM wp_test_str",
        ],
    ],
    [
        'name' => 'select_group_concat_distinct',
        'setup' => [
            'DROP TABLE IF EXISTS wp_test_concat',
            'CREATE TABLE wp_test_concat (id int NOT NULL, name varchar(30) NOT NULL)',
            "INSERT INTO wp_test_concat (id, name) VALUES (1, 'beta'), (2, 'alpha'), (3, 'beta'), (4, 'gamma')",
        ],
        'sql' => "SELECT GROUP_CONCAT(DISTINCT name ORDER BY name SEPARATOR '|') AS names FROM wp_test_concat",
    ],
    [
        'name' => 'select_calc_found_rows',
        'setup' => [
            WP_TEST_STR_DROP,
            WP_TEST_STR_CREATE,
            WP_TEST_STR_INSERT,
        ],
        'steps' => [
            'SELECT SQL_CALC_FOUND_ROWS name FROM wp_test_str ORDER BY id LIMIT 1',
            'SELECT FOUND_ROWS()',
        ],
        // MySQL 8.4 ignores SQL_CALC_FOUND_ROWS; pg4wp still returns the
        // total row count for older WordPress/plugin queries that expect it.
        'compare' => false,
        'expect_pg_rows' => [['3']],
    ],
    [
        'name' => 'select_last_insert_id',
        'setup' => [
            'DROP TABLE IF EXISTS wp_test_serial',
            'CREATE TABLE wp_test_serial (id bigint(20) unsigned NOT NULL AUTO_INCREMENT, name varchar(20) NOT NULL, PRIMARY KEY (id))',
        ],
        'steps' => [
            "INSERT INTO wp_test_serial (name) VALUES ('first')",
            'SELECT LAST_INSERT_ID()',
        ],
    ],
    [
        'name' => 'select_cast_and_convert',
        'sql' => "SELECT CAST('12' AS SIGNED) + 1 AS n, CAST(42 AS CHAR) AS s, CONVERT('7', UNSIGNED) AS u",
    ],
    [
        'name' => 'select_date_format',
        'setup' => [
            WP_TEST_DATES_DROP,
            WP_TEST_DATES_CREATE,
            "INSERT INTO wp_test_dates (id, created_at) VALUES (1, '2026-12-26 15:04:05')",
        ],
        'sql' => "SELECT DATE_FORMAT(created_at, '%Y-%m-%d %H:%i') AS formatted FROM wp_test_dates",
    ],
    [
        'name' => 'select_unix_timestamp',
        'setup' => [
            WP_TEST_DATES_DROP,
            WP_TEST_DATES_CREATE,
            "INSERT INTO wp_test_dates (id, created_at) VALUES (1, '2026-12-26 15:04:05')",
        ],
        'steps' => [
            'SELECT UNIX_TIMESTAMP(created_at) FROM wp_test_dates',
        ],
        'compare' => false,
        'expect_pg_row_count' => 1,
    ],
    [
        'name' => 'select_from_unixtime',
        'sql' => 'SELECT FROM_UNIXTIME(1700000000)',
        'compare' => false,
        'expect_pg_row_count' => 1,
    ],
    [
        'name' => 'select_if_ifnull_greatest',
        'sql' => "SELECT IF(1 = 1, 'y', 'n') AS a, IFNULL(NULL, 'fallback') AS b, GREATEST(1, 5, 3) AS c",
    ],
    [
        'name' => 'select_json_functions',
        'sql' => "SELECT JSON_UNQUOTE(JSON_EXTRACT('{\"a\":{\"b\":\"x\"}}', '$.a.b')) AS value",
    ],
    [
        'name' => 'select_backticks_reserved_words',
        'setup' => [
            'DROP TABLE IF EXISTS wp_test_reserved',
            "CREATE TABLE wp_test_reserved (`id` int NOT NULL, `order` int NOT NULL, `key` varchar(10) NOT NULL, `default` varchar(10) NOT NULL, PRIMARY KEY (`id`))",
            "INSERT INTO wp_test_reserved (`id`, `order`, `key`, `default`) VALUES (1, 5, 'k', 'd')",
        ],
        'sql' => 'SELECT `order`, `key`, `default` FROM wp_test_reserved WHERE `id` = 1',
    ],
    [
        'name' => 'select_sql_mode_compatibility',
        'sql' => 'SELECT @@SESSION.sql_mode',
        'compare' => false,
        'expect_pg_rows' => [['']],
    ],
    [
        'name' => 'select_limit_offset',
        'setup' => [
            'DROP TABLE IF EXISTS wp_test_limit',
            'CREATE TABLE wp_test_limit (id int NOT NULL, name varchar(20) NOT NULL)',
            "INSERT INTO wp_test_limit (id, name) VALUES (1, 'a'), (2, 'b'), (3, 'c'), (4, 'd')",
        ],
        'sql' => 'SELECT name FROM wp_test_limit ORDER BY id LIMIT 1, 2',
        'ordered' => true,
    ],
    [
        'name' => 'select_group_by_alias_order_limit',
        'setup' => $itemsSetup,
        'steps' => [
            "INSERT INTO wp_test_items (sku, price, active) VALUES ('b', 2.50, 1), ('a', 1.00, 1), ('c', 4.00, 1)",
            'SELECT SUM(price) AS qty, sku AS product_id FROM wp_test_items GROUP BY product_id ORDER BY qty DESC LIMIT 1',
        ],
        'ordered' => true,
    ],
    [
        'name' => 'select_meta_value_plus_zero',
        'setup' => [
            'DROP TABLE IF EXISTS wp_postmeta',
            'CREATE TABLE wp_postmeta (meta_id int NOT NULL AUTO_INCREMENT, post_id int NOT NULL, meta_key varchar(50), meta_value text, PRIMARY KEY (meta_id))',
            "INSERT INTO wp_postmeta (post_id, meta_key, meta_value) VALUES (1, 'n', '2'), (2, 'n', '10'), (3, 'n', '3')",
        ],
        'sql' => "SELECT post_id FROM wp_postmeta WHERE meta_key = 'n' ORDER BY meta_value + 0 DESC",
        'ordered' => true,
    ],
    [
        'name' => 'select_distinct_order_by',
        'setup' => [
            'DROP TABLE IF EXISTS wp_test_distinct',
            'CREATE TABLE wp_test_distinct (id int NOT NULL, active tinyint(1) NOT NULL)',
            "INSERT INTO wp_test_distinct (id, active) VALUES (1, 0), (2, 1), (3, 0)",
        ],
        'sql' => 'SELECT DISTINCT active FROM wp_test_distinct ORDER BY active DESC',
        'ordered' => true,
    ],
    [
        'name' => 'select_year_month_day',
        'setup' => [
            WP_TEST_DATES_DROP,
            WP_TEST_DATES_CREATE,
            "INSERT INTO wp_test_dates (id, created_at) VALUES (1, '2024-03-15 10:20:30'), (2, '2025-12-01 00:00:00')",
        ],
        'sql' => 'SELECT YEAR(created_at) AS y, MONTH(created_at) AS m, DAY(created_at) AS d FROM wp_test_dates ORDER BY id',
        'ordered' => true,
    ],
    [
        'name' => 'alter_table_drop_index',
        'setup' => [
            'DROP TABLE IF EXISTS wp_test_drop_index',
            'CREATE TABLE wp_test_drop_index (id int NOT NULL AUTO_INCREMENT, sku varchar(20) NOT NULL, KEY sku_idx (sku), PRIMARY KEY (id))',
            "INSERT INTO wp_test_drop_index (sku) VALUES ('a'), ('a')",
        ],
        'steps' => [
            'ALTER TABLE wp_test_drop_index DROP INDEX sku_idx',
            "INSERT INTO wp_test_drop_index (sku) VALUES ('a')",
            'SELECT COUNT(*) FROM wp_test_drop_index',
        ],
    ],
    [
        'name' => 'alter_table_modify_column',
        'setup' => [
            'DROP TABLE IF EXISTS wp_test_modify',
            'CREATE TABLE wp_test_modify (id int NOT NULL AUTO_INCREMENT, sku varchar(10) NOT NULL, PRIMARY KEY (id))',
            "INSERT INTO wp_test_modify (sku) VALUES ('a')",
        ],
        'steps' => [
            'ALTER TABLE wp_test_modify MODIFY COLUMN sku varchar(40) NOT NULL',
            'SELECT sku FROM wp_test_modify WHERE id = 1',
        ],
    ],
    [
        'name' => 'select_nonstrict_group_by',
        'setup' => [
            'DROP TABLE IF EXISTS wp_test_group_by',
            'CREATE TABLE wp_test_group_by (grp varchar(10) NOT NULL, val varchar(10) NOT NULL, n int NOT NULL)',
            "INSERT INTO wp_test_group_by (grp, val, n) VALUES ('a', 'same', 1), ('a', 'same', 2), ('b', 'other', 4)",
        ],
        'steps' => [
            "SET SESSION sql_mode = ''",
            'SELECT grp, val, SUM(n) AS total FROM wp_test_group_by GROUP BY grp ORDER BY grp',
        ],
        'ordered' => true,
    ],
    [
        'name' => 'select_sum_meta_value',
        'setup' => [
            'DROP TABLE IF EXISTS wp_test_sum_meta',
            'CREATE TABLE wp_test_sum_meta (meta_value text)',
            "INSERT INTO wp_test_sum_meta (meta_value) VALUES ('2'), ('3')",
        ],
        'sql' => 'SELECT SUM(meta_value) AS total FROM wp_test_sum_meta',
        'compare' => false,
        'expect_pg_rows' => [['5']],
    ],
    [
        'name' => 'select_posts_uppercase_id',
        'setup' => [
            'DROP TABLE IF EXISTS wp_test_posts_id',
            'CREATE TABLE wp_test_posts_id (ID int NOT NULL, post_date datetime NOT NULL, PRIMARY KEY (ID))',
            "INSERT INTO wp_test_posts_id (ID, post_date) VALUES (1, '2024-03-15 00:00:00')",
        ],
        'sql' => 'SELECT posts.ID, COUNT(DISTINCT posts.ID) AS c FROM wp_test_posts_id AS posts WHERE posts.ID = 1 GROUP BY posts.ID',
    ],
    [
        'name' => 'select_information_schema_table_sizes',
        'setup' => [
            'DROP TABLE IF EXISTS wp_test_sizes',
            'CREATE TABLE wp_test_sizes (id int NOT NULL)',
        ],
        'sql' => "SELECT TABLE_NAME AS 'table', TABLE_ROWS AS 'rows', SUM(data_length + index_length) as 'bytes' FROM information_schema.TABLES WHERE TABLE_SCHEMA = 'wordpress' AND TABLE_NAME IN ('wp_test_sizes') GROUP BY TABLE_NAME;",
        'compare' => false,
        'allow_mysql_error' => true,
        'expect_pg_row_count' => 1,
    ],
    [
        'name' => 'select_information_schema_wc_table_sizes',
        'sql' => "SELECT table_name AS 'name', engine AS 'engine', round( ( data_length / 1024 / 1024 ), 2 ) 'data', round( ( index_length / 1024 / 1024 ), 2 ) 'index' FROM information_schema.TABLES WHERE table_schema = 'wordpress' ORDER BY name ASC;",
        'compare' => false,
        'expect_pg_row_count_min' => 1,
    ],
    [
        'name' => 'show_keys',
        'setup' => [
            'DROP TABLE IF EXISTS wp_test_keys',
            'CREATE TABLE wp_test_keys (id int NOT NULL, slug varchar(20) NOT NULL, KEY slug_idx (slug))',
        ],
        'sql' => 'SHOW KEYS FROM wp_test_keys',
        'compare' => false,
        'expect_pg_row_count_min' => 1,
    ],
    [
        'name' => 'select_aggregate_with_joined_expression',
        'setup' => [
            'DROP TABLE IF EXISTS wp_test_agg',
            'CREATE TABLE wp_test_agg (n int NOT NULL, other int NOT NULL)',
            'INSERT INTO wp_test_agg (n, other) VALUES (1, 5), (2, 7)',
        ],
        'sql' => 'SELECT SUM(n) + COALESCE( SUM(n), 0 ) AS gross, COALESCE(other, 0) AS other FROM wp_test_agg',
        'compare' => false,
        'allow_mysql_error' => true,
        'expect_pg_row_count' => 1,
    ],
    [
        'name' => 'select_count_alias_with_sum',
        'setup' => [
            'DROP TABLE IF EXISTS wp_test_agg2',
            'CREATE TABLE wp_test_agg2 (n int NOT NULL)',
            'INSERT INTO wp_test_agg2 (n) VALUES (1), (2)',
        ],
        'sql' => 'SELECT COUNT(*), SUM(n) AS total, COALESCE(SUM(n), 0) AS c FROM wp_test_agg2',
    ],
    [
        'name' => 'select_case_exists_numeric',
        'setup' => [
            'DROP TABLE IF EXISTS wp_test_case',
            'DROP TABLE IF EXISTS wp_test_case_other',
            'CREATE TABLE wp_test_case (id int NOT NULL, grp varchar(10) NULL)',
            'CREATE TABLE wp_test_case_other (id int NOT NULL)',
            "INSERT INTO wp_test_case (id, grp) VALUES (1, 'a'), (2, 'a'), (3, 'b')",
            'INSERT INTO wp_test_case_other (id) VALUES (3)',
        ],
        'sql' => "SELECT SUM( CASE WHEN ( CASE WHEN t.grp = 'a' THEN 1 WHEN t.grp IS NULL THEN 0 ELSE EXISTS ( SELECT 1 FROM wp_test_case_other o WHERE o.id = t.id ) END ) THEN 1 END ) AS orders_count FROM wp_test_case t",
    ],
    [
        'name' => 'select_single_quoted_aliases',
        'setup' => [
            'DROP TABLE IF EXISTS wp_test_alias',
            'CREATE TABLE wp_test_alias (grp varchar(10) NOT NULL, n int NOT NULL)',
            "INSERT INTO wp_test_alias (grp, n) VALUES ('a', 1), ('a', 2), ('b', 4)",
        ],
        'sql' => "SELECT grp AS 'group_name', SUM(n) AS 'total' FROM wp_test_alias GROUP BY grp ORDER BY grp",
        'ordered' => true,
    ],
    [
        'name' => 'select_lowercase_posts_id',
        'setup' => [
            'DROP TABLE IF EXISTS wp_posts',
            'CREATE TABLE wp_posts (ID int NOT NULL, post_date datetime NOT NULL, PRIMARY KEY (ID))',
            "INSERT INTO wp_posts (ID, post_date) VALUES (1, '2024-03-15 00:00:00'), (2, '2024-03-16 00:00:00')",
        ],
        'sql' => 'SELECT COUNT(posts.id) AS c, MAX(post_date) AS d FROM wp_posts AS posts',
    ],
    [
        'name' => 'select_distinct_order_by_expression',
        'setup' => [
            'DROP TABLE IF EXISTS wp_test_posts_date',
            'CREATE TABLE wp_test_posts_date (id int NOT NULL, post_date datetime NOT NULL, post_type varchar(20) NOT NULL)',
            "INSERT INTO wp_test_posts_date (id, post_date, post_type) VALUES (1, '2024-03-15 00:00:00', 'attachment'), (2, '2024-04-20 00:00:00', 'attachment'), (3, '2025-01-01 00:00:00', 'post')",
        ],
        'sql' => "SELECT DISTINCT YEAR(post_date) AS year, MONTH(post_date) AS month FROM wp_test_posts_date WHERE post_type = 'attachment' ORDER BY post_date DESC",
        'compare' => false,
        'allow_mysql_error' => true,
        'expect_pg_row_count' => 2,
    ],
    [
        'name' => 'set_session_sql_big_selects',
        'sql' => 'SET SESSION SQL_BIG_SELECTS=1',
        'compare' => false,
    ],
    [
        'name' => 'select_count_with_order_by',
        'setup' => [
            'DROP TABLE IF EXISTS wp_test_count_order',
            'CREATE TABLE wp_test_count_order (id int NOT NULL AUTO_INCREMENT, created_at datetime NOT NULL, PRIMARY KEY (id))',
            "INSERT INTO wp_test_count_order (created_at) VALUES ('2024-01-01 00:00:00'), ('2024-01-02 00:00:00')",
        ],
        'sql' => 'SELECT COUNT(*) FROM wp_test_count_order ORDER BY created_at DESC',
    ],
    [
        'name' => 'insert_without_into',
        'setup' => [
            'DROP TABLE IF EXISTS wp_test_insert_log',
            'CREATE TABLE wp_test_insert_log (id int NOT NULL AUTO_INCREMENT, message varchar(50) NOT NULL, PRIMARY KEY (id))',
        ],
        'steps' => [
            "INSERT wp_test_insert_log (message) VALUES ('no into')",
            'SELECT message FROM wp_test_insert_log ORDER BY id',
        ],
        'ordered' => true,
    ],
    [
        'name' => 'delete_multi_table_join',
        'setup' => [
            'DROP TABLE IF EXISTS wp_test_del_child',
            'DROP TABLE IF EXISTS wp_test_del_parent',
            'CREATE TABLE wp_test_del_parent (id int NOT NULL, PRIMARY KEY (id))',
            'CREATE TABLE wp_test_del_child (id int NOT NULL, parent_id int NOT NULL, PRIMARY KEY (id))',
            'INSERT INTO wp_test_del_parent (id) VALUES (1), (2)',
            'INSERT INTO wp_test_del_child (id, parent_id) VALUES (10, 1), (11, 1), (12, 2)',
        ],
        'steps' => [
            'DELETE wp_test_del_child, wp_test_del_parent FROM wp_test_del_child JOIN wp_test_del_parent ON wp_test_del_child.parent_id = wp_test_del_parent.id WHERE wp_test_del_parent.id = 1',
            'SELECT COUNT(*) FROM wp_test_del_parent',
            'SELECT COUNT(*) FROM wp_test_del_child',
        ],
    ],
    [
        'name' => 'show_table_status_and_status',
        'setup' => $itemsSetup,
        'sql' => "SHOW TABLE STATUS LIKE 'wp_test_items'",
        'compare' => false,
        'expect_pg_row_count' => 1,
    ],
    [
        'name' => 'show_status_like',
        'sql' => "SHOW STATUS LIKE 'Threads_connected'",
        'compare' => false,
        'expect_pg_row_count' => 1,
    ],
    [
        'name' => 'set_session_sql_mode',
        'sql' => "SET SESSION sql_mode = 'STRICT_TRANS_TABLES,NO_ZERO_DATE'",
        'compare' => false,
    ],
    [
        'name' => 'explain_select',
        'setup' => $itemsSetup,
        'sql' => 'EXPLAIN SELECT sku FROM wp_test_items WHERE id = 1',
        'compare' => false,
    ],
    [
        'name' => 'select_string_math_functions',
        'setup' => [
            WP_TEST_STR_DROP,
            WP_TEST_STR_CREATE,
            WP_TEST_STR_INSERT,
        ],
        'sql' => "SELECT CONCAT(name, '-', id) AS c, CONCAT(name, NULL) AS n, FIND_IN_SET(name, 'Alpha,beta') AS f, LOCATE('ph', name) AS l, DATEDIFF('2024-03-10', '2024-03-01') AS d FROM wp_test_str ORDER BY id",
        'ordered' => true,
    ],
    [
        'name' => 'select_date_arithmetic',
        'setup' => [
            WP_TEST_DATES_DROP,
            WP_TEST_DATES_CREATE,
            "INSERT INTO wp_test_dates (id, created_at) VALUES (1, '2024-03-15 10:20:30'), (2, '2024-04-01 00:00:00')",
        ],
        'sql' => "SELECT DATE_FORMAT(DATE_ADD(created_at, INTERVAL 2 DAY), '%Y-%m-%d %H:%i:%s') AS a, DATE_FORMAT(DATE_SUB(created_at, INTERVAL 1 MONTH), '%Y-%m-%d %H:%i:%s') AS s, DATEDIFF(created_at, '2024-01-01') AS d FROM wp_test_dates ORDER BY id",
        'ordered' => true,
    ],
    [
        'name' => 'select_avg_text_and_null',
        'setup' => [
            'DROP TABLE IF EXISTS wp_test_avg_text',
            'CREATE TABLE wp_test_avg_text (n text NULL)',
            "INSERT INTO wp_test_avg_text (n) VALUES ('2'), ('4'), (NULL), ('abc')",
        ],
        'sql' => 'SELECT AVG(n) AS a, SUM(n) AS s, COUNT(n) AS c FROM wp_test_avg_text',
    ],
    [
        'name' => 'update_join_expression',
        'setup' => [
            'DROP TABLE IF EXISTS wp_test_upd_child',
            'DROP TABLE IF EXISTS wp_test_upd_parent',
            'CREATE TABLE wp_test_upd_parent (id int NOT NULL, val varchar(20) NOT NULL, PRIMARY KEY (id))',
            'CREATE TABLE wp_test_upd_child (id int NOT NULL, parent_id int NOT NULL, note varchar(20) NOT NULL, PRIMARY KEY (id))',
            "INSERT INTO wp_test_upd_parent (id, val) VALUES (1, 'a'), (2, 'b')",
            "INSERT INTO wp_test_upd_child (id, parent_id, note) VALUES (10, 1, 'x'), (11, 2, 'y')",
        ],
        'steps' => [
            "UPDATE wp_test_upd_parent p JOIN wp_test_upd_child c ON c.parent_id = p.id SET p.val = CONCAT(p.val, '-', c.note) WHERE c.id = 10",
            'SELECT id, val FROM wp_test_upd_parent ORDER BY id',
        ],
        'ordered' => true,
    ],
    [
        'name' => 'create_table_like',
        'setup' => [
            'DROP TABLE IF EXISTS wp_test_like_dst',
            'DROP TABLE IF EXISTS wp_test_like_src',
            'CREATE TABLE wp_test_like_src (id int NOT NULL AUTO_INCREMENT, name varchar(20) NOT NULL, PRIMARY KEY (id))',
            "INSERT INTO wp_test_like_src (name) VALUES ('alpha')",
        ],
        'steps' => [
            'CREATE TABLE wp_test_like_dst LIKE wp_test_like_src',
            'INSERT INTO wp_test_like_dst (name) SELECT name FROM wp_test_like_src',
            'SELECT name FROM wp_test_like_dst',
        ],
    ],
    [
        'name' => 'show_columns_like_filter',
        'setup' => [
            WP_TEST_COLS_DROP,
            WP_TEST_COLS_CREATE,
        ],
        'sql' => "SHOW COLUMNS FROM wp_test_cols LIKE 'name'",
        'compare' => false,
        'expect_pg_rows' => [['name', 'character varying(50)', 'NO', '', 'NULL', '']],
    ],
    [
        'name' => 'set_time_zone_offset',
        'sql' => "SET time_zone = '+00:00'",
        'compare' => false,
    ],
];
