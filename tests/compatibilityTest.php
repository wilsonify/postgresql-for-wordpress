<?php

use PHPUnit\Framework\TestCase;

final class CompatibilityTest extends TestCase
{
    public function test_mysql_escaping_and_rewrite_preserve_nul_and_binary_values(): void
    {
        $raw = "a\0b'c\\d";
        $escaped = pg4wpEscapeMySqlString($raw);
        $this->assertSame("a\\0b\\'c\\\\d", $escaped);

        $rewritten = pg4wpRewrite("INSERT INTO `wp_test_bin` (`txt`) VALUES ('" . $escaped . "')");
        $this->assertStringContainsString('__PG4WP_NUL_BYTE_7C3E__', $rewritten);
        $this->assertStringNotContainsString("\0", $rewritten);
        $this->assertStringContainsString("''", $rewritten);
        $this->assertStringContainsString('RETURNING', $rewritten);
    }

    public function test_fetch_value_decoding_restores_nul_bytea_and_integer_types(): void
    {
        $raw = "a\0b'c\\d";
        $textValue = pg4wpEncodeNul($raw);
        $this->assertSame($raw, pg4wpDecodeNul($textValue));
        $this->assertSame($raw, pg4wpDecodeValueForPgType('text', $textValue));

        $hex = bin2hex($raw);
        $this->assertSame($raw, pg4wpDecodeByteaValue('\\x' . $hex));
        $this->assertSame($raw, pg4wpDecodeValueForPgType('bytea', '\\x' . $hex));

        $this->assertSame(42, pg4wpDecodeValueForPgType('int4', '42'));
        $this->assertSame(9000000000, pg4wpDecodeValueForPgType('int8', '9000000000'));
        $this->assertSame('1', pg4wpDecodeValueForPgType('bool', 't'));
        $this->assertSame('0', pg4wpDecodeValueForPgType('bool', 'f'));
        $this->assertNull(pg4wpDecodeValueForPgType('text', null));
    }

    public function test_scalar_function_translations(): void
    {
        $sql = pg4wpRewrite("SELECT CONCAT('a', NULL), FIND_IN_SET('b', 'a,b,c'), DATE_FORMAT(NOW(), '%Y-%m-%d'), DATE_ADD('2024-01-01', INTERVAL 2 DAY), UNIX_TIMESTAMP('2024-01-01 00:00:00')");
        $this->assertStringContainsString('THEN NULL ELSE concat(', $sql);
        $this->assertStringContainsString('array_position(string_to_array(', $sql);
        $this->assertStringContainsString('to_char(CURRENT_TIMESTAMP', $sql);
        $this->assertStringContainsString("INTERVAL '1 day'", $sql);
        $this->assertStringContainsString('EXTRACT(EPOCH FROM CAST(', $sql);
    }

    public function test_truncate_table_and_desc_rewriter_aliases(): void
    {
        $truncate = createSQLRewriter('TRUNCATE TABLE `wp_terms`');
        $this->assertInstanceOf(TruncateSQLRewriter::class, $truncate);
        $this->assertSame('TRUNCATE TABLE wp_terms RESTART IDENTITY', $truncate->rewrite());
        $this->assertInstanceOf(DescribeSQLRewriter::class, createSQLRewriter('DESC wp_terms'));
    }

    public function test_double_quoted_mysql_string_literals_are_converted(): void
    {
        $sql = pg4wpRewrite('SELECT "hello", "a""b" FROM wp_test_case WHERE status = "failed"');
        $this->assertSame("SELECT 'hello', 'a\"b' FROM wp_test_case WHERE status = 'failed'", $sql);
    }

    public function test_case_when_numeric_condition_is_cast_to_boolean(): void
    {
        $sql = pg4wpRewrite("SELECT CASE WHEN (CASE WHEN grp = 'a' THEN 1 ELSE 0 END) THEN 1 ELSE 0 END AS match FROM wp_test_case");
        $this->assertStringContainsString('CASE WHEN CAST(((CASE WHEN CAST((grp = \'a\') AS BOOLEAN)', $sql);
    }

    public function test_insert_id_row_lookup_handles_mixed_case_primary_keys(): void
    {
        $row = array('ID' => '42', 'user_login' => 'admin');
        $this->assertSame('42', pg4wpFindRowValueByKey($row, 'ID'));
        $this->assertSame('42', pg4wpFindRowValueByKey(array('id' => '42'), 'ID'));
        $this->assertNull(pg4wpFindRowValueByKey($row, 'missing'));
    }
}
