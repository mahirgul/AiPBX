<?php

declare(strict_types=1);

require_once __DIR__ . '/ExternalDbService.php';

/**
 * Shared SQL/template placeholder scanner, binder, and write-statement validator.
 *
 * Extracted as a leaf helper so ExternalDbQueryService and PhonebookService do
 * not depend upward/cyclically on DataSourceService.
 */
final class SqlTemplateHelper
{
    /** The variables every data source template can use. */
    public const VARS = ['input', 'caller_id', 'caller_name', 'customer_id', 'external_id', 'did', 'uniqueid', 'linkedid', 'lang', 'date', 'time'];

    private const NAME_RE = '(?:var_[A-Za-z][A-Za-z0-9_]{0,39}|[a-z][a-z_]{1,19})';

    /**
     * Scans SQL outside string literals, backtick identifiers, and comments.
     */
    public static function scanSqlPlaceholders(string $sql, string $namePattern, callable $onParam): string
    {
        $re = "~'(?:\\\\.|''|[^'\\\\])*'|\"(?:\\\\.|\"\"|[^\"\\\\])*\"|`(?:``|[^`])*`|--[^\\r\\n]*|#[^\\r\\n]*|/\\*[\\s\\S]*?\\*/|\\{({$namePattern})\\}|(?<!\\w)\\$({$namePattern})\\b|(?<![:\\w]):({$namePattern})\\b~";
        return (string) preg_replace_callback($re, static function (array $m) use ($onParam): string {
            $name = ($m[1] ?? '') !== '' ? $m[1] : (($m[2] ?? '') !== '' ? $m[2] : ($m[3] ?? ''));
            if ($name === '') {
                return $m[0];
            }
            return $onParam($m[0], $name);
        }, $sql);
    }

    public static function isVar(string $name): bool
    {
        return in_array($name, self::VARS, true) || preg_match('/^var_[A-Za-z][A-Za-z0-9_]{0,39}$/', $name) === 1;
    }

    /**
     * The variable names a template uses, known ones only, each once.
     *
     * @return list<string>
     */
    public static function placeholders(string $template, bool $sql = false): array
    {
        if ($sql) {
            $found = [];
            self::scanSqlPlaceholders($template, self::NAME_RE, static function (string $full, string $name) use (&$found): string {
                if (self::isVar($name)) {
                    $found[] = $name;
                }
                return $full;
            });
            return array_values(array_unique($found));
        }
        preg_match_all('/\{(' . self::NAME_RE . ')\}/', $template, $m);
        return array_values(array_unique(array_filter($m[1], [self::class, 'isVar'])));
    }

    /**
     * Unknown names in a template, for a save-time error.
     *
     * @return list<string>
     */
    public static function unknownPlaceholders(string $template, bool $sql = false): array
    {
        if ($sql) {
            $unknown = [];
            self::scanSqlPlaceholders($template, '[A-Za-z_][A-Za-z0-9_]*', static function (string $full, string $name) use (&$unknown): string {
                if (!self::isVar($name)) {
                    $unknown[] = $name;
                }
                return $full;
            });
            return array_values(array_unique($unknown));
        }
        preg_match_all('/\{([A-Za-z_][A-Za-z0-9_]*)\}/', $template, $m);
        return array_values(array_unique(array_filter($m[1], static fn (string $n): bool => !self::isVar($n))));
    }

    /** {name} replaced by its value; URL-encoded for a URL. Unknown names stay as written. */
    public static function fill(string $template, array $values, bool $urlEncode = false): string
    {
        return (string) preg_replace_callback('/\{(' . self::NAME_RE . ')\}/', static function (array $m) use ($values, $urlEncode): string {
            if (!self::isVar($m[1])) {
                return $m[0];
            }
            $v = (string) ($values[$m[1]] ?? '');
            return $urlEncode ? rawurlencode($v) : $v;
        }, $template);
    }

    /**
     * :name in SQL becomes a bound parameter; each occurrence gets its own name.
     *
     * @return array{0: string, 1: array<string, string>}
     */
    public static function bindSql(string $sql, array $values): array
    {
        $params = [];
        $n = 0;
        $sql = self::scanSqlPlaceholders($sql, self::NAME_RE, static function (string $full, string $varName) use (&$params, &$n, $values): string {
            if (!self::isVar($varName) && !array_key_exists($varName, $values)) {
                return $full;
            }
            $name = ':p' . (++$n);
            $params[$name] = (string) ($values[$varName] ?? '');
            return $name;
        });
        return [$sql, $params];
    }

    /**
     * Null when the statement is one INSERT or UPDATE with known variables only.
     *
     * @param list<string> $allowed names besides VARS
     */
    public static function writeProblem(string $sql, array $allowed = []): ?string
    {
        $forbiddenPattern = '/\b(' .
            'DROP|ALTER|CREATE|TRUNCATE|GRANT|REVOKE|RENAME|REPLACE|MERGE|UPSERT|DELETE|' .
            'LOAD|LOAD_FILE|OUTFILE|DUMPFILE|HANDLER|CALL|EXEC|EXECUTE|DO|SET_CONFIG|PREPARE|DEALLOCATE|' .
            'SHOW|USE|LOCK|UNLOCK|BEGIN|COMMIT|ROLLBACK|SAVEPOINT|XA|WAITFOR|FLUSH|RESET|PURGE|KILL|SHUTDOWN|' .
            'INSTALL|UNINSTALL|PLUGIN|COPY|OPENROWSET|OPENDATASOURCE|OPENQUERY|OPENXML|BULK|' .
            'PG_READ_FILE|PG_READ_BINARY_FILE|PG_LS_DIR|PG_LS_\w+|PG_STAT_FILE|PG_RELOAD_CONF|PG_TERMINATE_BACKEND|PG_CANCEL_BACKEND|PG_ROTATE_LOGFILE|' .
            'LO_IMPORT|LO_EXPORT|LO_FROM_BYTEA|LO_PUT|LO_GET|LO_CREAT|LO_CREATE|LO_UNLINK|' .
            'DBLINK|DBLINK_\w+|' .
            'XP_CMDSHELL|XP_DIRTREE|XP_SUBDIRS|XP_FILEEXIST|XP_REGREAD|SP_OACREATE|SP_CONFIGURE|SP_EXECUTESQL' .
            ')\b/i';

        foreach ([false, true] as $backslashEscapes) {
            $check = ExternalDbService::sanitizeSqlForValidation($sql, $backslashEscapes);
            if ($check === null || !preg_match('/^(INSERT|UPDATE)\b/i', $check)) {
                return t('data_source.err_write_sql');
            }
            if (substr_count(rtrim($check, "; \t\r\n"), ';') > 0 || preg_match($forbiddenPattern, $check)) {
                return t('data_source.err_write_sql');
            }
        }
        $bad = array_values(array_diff(self::unknownPlaceholders($sql, true), $allowed));
        return $bad ? sprintf(t('data_source.err_var'), ':' . $bad[0]) : null;
    }
}
