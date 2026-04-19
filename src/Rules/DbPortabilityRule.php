<?php

declare(strict_types=1);

/**
 * Mageaustralia
 *
 * @category   MageAustralia
 * @package    MageAustralia_PhpStan
 * @copyright  Copyright (c) 2026 MageAustralia (https://mageaustralia.com.au)
 * @license    https://opensource.org/licenses/osl-3.0.php  Open Software License (OSL 3.0)
 */

namespace MageAustralia\PhpStan\Rules;

use PhpParser\Node;
use PhpParser\Node\Expr\MethodCall;
use PhpParser\Node\Expr\New_;
use PhpParser\Node\Scalar\Encapsed;
use PhpParser\Node\Scalar\EncapsedStringPart;
use PhpParser\Node\Scalar\String_;
use PHPStan\Analyser\Scope;
use PHPStan\Rules\Rule;
use PHPStan\Rules\RuleError;
use PHPStan\Rules\RuleErrorBuilder;

/**
 * Flags MySQL-only SQL constructs that break on PostgreSQL / SQLite.
 *
 * Scans:
 *   • new Maho\Db\Expr("…SQL…")     (and new \Maho\Db\Expr, new Varien_Db_Expr)
 *   • $conn->query("…SQL…")
 *   • $installer->run("…SQL…")       (legacy Magento 1 install scripts)
 *
 * Each MySQL-only pattern carries a pointer to the portable Maho equivalent.
 *
 * @implements Rule<Node>
 */
final class DbPortabilityRule implements Rule
{
    /**
     * Pattern → (human name, suggested fix).
     * Keys are PCRE patterns (case-insensitive, no delimiters added here).
     */
    private const PATTERNS = [
        // Upsert
        '/\bON\s+DUPLICATE\s+KEY\s+UPDATE\b/i' => [
            'ON DUPLICATE KEY UPDATE',
            'use $adapter->insertOnDuplicate($table, $data, $fields) — handles both MySQL ODKU and SQLite ON CONFLICT',
        ],
        '/\bINSERT\s+IGNORE\b/i' => [
            'INSERT IGNORE',
            'use $adapter->insertOnDuplicate() (or delete-then-insert) — INSERT IGNORE is MySQL-only',
        ],
        '/\bREPLACE\s+INTO\b/i' => [
            'REPLACE INTO',
            'do DELETE + insert() explicitly — REPLACE INTO is MySQL-only',
        ],

        // DELETE alias FROM tbl alias JOIN … — alias before FROM is MySQL-only.
        // Only match "DELETE <one-word-alias> FROM", not "DELETE FROM".
        '/\bDELETE\s+(?!FROM\b)[a-zA-Z_][a-zA-Z_0-9]*\s+FROM\s+/i' => [
            'DELETE alias FROM … JOIN …',
            'fetch the IDs into PHP with select()->from(…,["id"]) then $adapter->delete($table, ["id IN (?)" => $ids])',
        ],

        // Aggregate / function-level
        '/\bGROUP_CONCAT\s*\(/i' => [
            'GROUP_CONCAT()',
            'use $adapter->getGroupConcatExpr($expression, $separator) — MySQL uses SEPARATOR keyword, SQLite uses positional arg',
        ],
        '/\bIFNULL\s*\(/i' => [
            'IFNULL()',
            'use COALESCE(a, b) — ANSI SQL, works on all three dialects',
        ],
        '/\bDATE_FORMAT\s*\(/i' => [
            'DATE_FORMAT()',
            'use $adapter->getDateFormatSql($column, $format)',
        ],
        '/\bUNIX_TIMESTAMP\s*\(/i' => [
            'UNIX_TIMESTAMP()',
            'use $adapter->getUnixTimestampSql() or convert in PHP',
        ],
        '/\bFROM_UNIXTIME\s*\(/i' => [
            'FROM_UNIXTIME()',
            'use $adapter->getFromUnixtimeSql() or convert in PHP',
        ],
        '/\bSTR_TO_DATE\s*\(/i' => [
            'STR_TO_DATE()',
            'parse dates in PHP or use $adapter->formatDate()',
        ],
        '/\bFIND_IN_SET\s*\(/i' => [
            'FIND_IN_SET()',
            'use $adapter->getFindInSetExpr($needle, $haystack) — MySQL has FIND_IN_SET; Postgres needs ANY + string_to_array',
        ],

        // LIMIT offset, count — MySQL extension; ANSI uses LIMIT count OFFSET offset
        '/\bLIMIT\s+\d+\s*,\s*\d+\b/i' => [
            'LIMIT offset, count',
            'use LIMIT count OFFSET offset (ANSI SQL) or $select->limit($count, $offset)',
        ],

        // Raw DDL — install/upgrade scripts must use the DDL builder
        '/\bENGINE\s*=\s*InnoDB\b/i' => [
            'ENGINE=InnoDB',
            'use the DDL builder: $conn->newTable()->addColumn()->setOption("type","innodb"); engine is MySQL-only',
        ],
        '/\bDEFAULT\s+CHARSET/i' => [
            'DEFAULT CHARSET',
            'use the DDL builder — charset is MySQL-only',
        ],
        '/\butf8mb4\b/i' => [
            'utf8mb4',
            'use the DDL builder; if targeting MySQL explicitly (e.g. reading an external M1 DB), silence with @phpstan-ignore-next-line',
        ],

        // Schema introspection — MySQL-specific SHOW statements
        '/\bSHOW\s+(TABLES|COLUMNS|CREATE|INDEX(ES)?|KEYS)\b/i' => [
            'SHOW TABLES/COLUMNS/CREATE/INDEXES/KEYS',
            'use $adapter->listTables(), $adapter->describeTable(), $adapter->getIndexList()',
        ],
    ];

    /**
     * Backtick-quoted identifier inside a SQL-looking string, e.g. "SELECT `count` …".
     * Postgres rejects backticks; use $adapter->quoteIdentifier() instead.
     */
    private const BACKTICK_IDENT_PATTERN = '/`[A-Za-z_][A-Za-z_0-9]*`/';

    /**
     * SQL keywords that mark a string as "probably SQL".
     * Used to avoid false-positives on non-SQL strings that happen to contain a matched word.
     */
    private const SQL_SENTINEL_PATTERN = '/\b(SELECT|INSERT|UPDATE|DELETE|CREATE\s+TABLE|ALTER\s+TABLE|FROM|WHERE|JOIN|GROUP\s+BY|ORDER\s+BY|ON\s+CONFLICT|ON\s+DUPLICATE)\b/i';

    #[\Override]
    public function getNodeType(): string
    {
        return Node::class;
    }

    /**
     * @return list<RuleError>
     */
    #[\Override]
    public function processNode(Node $node, Scope $scope): array
    {
        $sqlStrings = $this->extractSqlStrings($node);
        if ($sqlStrings === []) {
            return [];
        }

        $errors = [];
        foreach ($sqlStrings as $sql) {
            foreach (self::PATTERNS as $pattern => [$name, $fix]) {
                if (preg_match($pattern, $sql) === 1) {
                    $errors[] = RuleErrorBuilder::message(sprintf(
                        'DB portability: SQL uses MySQL-only %s — %s.',
                        $name,
                        $fix,
                    ))
                        ->identifier('mageaustralia.dbPortability')
                        ->build();
                }
            }

            // Backtick identifiers are only flagged when the string actually looks like SQL —
            // avoids matching markdown comments, log templates etc. that happen to contain backticks.
            if (
                preg_match(self::SQL_SENTINEL_PATTERN, $sql) === 1
                && preg_match(self::BACKTICK_IDENT_PATTERN, $sql) === 1
            ) {
                $errors[] = RuleErrorBuilder::message(
                    'DB portability: SQL string uses backtick identifiers — '
                    . 'use $adapter->quoteIdentifier($name) for dialect-correct quoting '
                    . '(backticks are MySQL/SQLite only, break on Postgres).',
                )
                    ->identifier('mageaustralia.dbPortability')
                    ->build();
            }
        }

        return $errors;
    }

    /**
     * Extract candidate SQL-carrying string literals from this node.
     *
     * Returns all statically-known strings from the first argument of:
     *   • new Maho\Db\Expr / Varien_Db_Expr
     *   • ->query()
     *   • ->run()                           (legacy M1 $installer->run)
     *   • ->exec()                          (DBAL exec fallback)
     *
     * @return list<string>
     */
    private function extractSqlStrings(Node $node): array
    {
        if ($node instanceof New_) {
            if (!$this->isDbExprClass($node)) {
                return [];
            }
            return $this->staticStringsFromArg($node->args[0] ?? null);
        }

        if ($node instanceof MethodCall) {
            if (!$node->name instanceof Node\Identifier) {
                return [];
            }
            $methodName = $node->name->toLowerString();
            if (!in_array($methodName, ['query', 'run', 'exec'], true)) {
                return [];
            }
            return $this->staticStringsFromArg($node->args[0] ?? null);
        }

        return [];
    }

    private function isDbExprClass(New_ $node): bool
    {
        if (!$node->class instanceof Node\Name) {
            return false;
        }
        $class = ltrim($node->class->toString(), '\\');
        return $class === 'Maho\\Db\\Expr'
            || $class === 'Varien_Db_Expr';
    }

    /**
     * Pull statically-resolvable string literals from a call argument.
     * Handles plain strings, encapsed ("… {$var} …") by concatenating literal parts,
     * and heredoc/nowdoc (which parse as String_ or Encapsed).
     *
     * @return list<string>
     */
    private function staticStringsFromArg(?Node\Arg $arg): array
    {
        if ($arg === null) {
            return [];
        }

        $expr = $arg->value;

        if ($expr instanceof String_) {
            return [$expr->value];
        }

        if ($expr instanceof Encapsed) {
            $buf = '';
            foreach ($expr->parts as $part) {
                if ($part instanceof EncapsedStringPart) {
                    $buf .= $part->value;
                } else {
                    // For interpolated expressions we keep a placeholder so the
                    // surrounding SQL still matches patterns like "WHERE col = {$var}".
                    $buf .= ' ? ';
                }
            }
            return [$buf];
        }

        return [];
    }
}
