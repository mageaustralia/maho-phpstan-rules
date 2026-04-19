# maho-phpstan-rules

Shared PHPStan rules for MageAustralia Maho modules.

## Rules

### `DbPortabilityRule`

Flags MySQL-only SQL constructs inside:

- `new Maho\Db\Expr("…SQL…")` / `new Varien_Db_Expr(…)`
- `$connection->query("…SQL…")`
- `$installer->run("…SQL…")` (legacy Magento 1 install scripts)
- `$connection->exec("…SQL…")`

Detected patterns and the portable Maho replacement:

| Pattern | Portable replacement |
|---|---|
| `ON DUPLICATE KEY UPDATE` | `$adapter->insertOnDuplicate($table, $data, $fields)` |
| `INSERT IGNORE` | `$adapter->insertOnDuplicate()` or delete-then-insert |
| `REPLACE INTO` | explicit `DELETE` + `insert()` |
| `DELETE alias FROM … JOIN …` | two-step: `fetchCol` IDs → `$adapter->delete($table, ['id IN (?)' => $ids])` |
| `GROUP_CONCAT(...)` | `$adapter->getGroupConcatExpr($expr, $sep)` |
| `IFNULL(...)` | `COALESCE(...)` (ANSI SQL) |
| `DATE_FORMAT(col, fmt)` | `$adapter->getDateFormatSql($col, $fmt)` |
| `UNIX_TIMESTAMP()` / `FROM_UNIXTIME()` | adapter helpers or PHP-side conversion |
| `STR_TO_DATE()` | parse in PHP or use `$adapter->formatDate()` |
| `FIND_IN_SET()` | `$adapter->getFindInSetExpr($needle, $haystack)` |
| `LIMIT offset, count` | `LIMIT count OFFSET offset` (or `$select->limit($count, $offset)`) |
| `ENGINE=InnoDB` | DDL builder: `$conn->newTable()->addColumn(...)->setOption('type','innodb')` |
| `DEFAULT CHARSET …` / `utf8mb4` | DDL builder (charset is MySQL-only) |
| `SHOW TABLES/COLUMNS/CREATE/INDEX(ES)/KEYS` | `$adapter->listTables()` / `describeTable()` / `getIndexList()` |
| backtick identifier `` `col` `` inside SQL string | `$adapter->quoteIdentifier($name)` |

Backticks are only flagged when the string also contains an SQL keyword — markdown / docblocks / log templates that happen to contain backticked words don't trigger.

## Install

```bash
composer require --dev mageaustralia/maho-phpstan-rules
```

If the rule isn't auto-loaded (no PHPStan extension installer), include it manually in `phpstan.neon`:

```neon
includes:
    - vendor/mageaustralia/maho-phpstan-rules/extension.neon
```

## Run

```bash
vendor/bin/phpstan analyse --level=0 app/code/community/MyVendor/MyModule
```

The rule fires at **any level** — it's a simple pattern-matcher, not a type inference.

## Ignore a specific line

If you genuinely need MySQL-only SQL (e.g. reading an external Magento 1 source DB):

```php
/** @phpstan-ignore-next-line mageaustralia.dbPortability */
$connection->query("SELECT GROUP_CONCAT(id) FROM tbl");
```

## Limitations

- Only detects **statically-resolvable** strings. `new Expr($variable)` or SQL built from concatenated variables won't be scanned.
- Interpolated strings (`"… {$var} …"`) are scanned by concatenating the literal parts with `?` placeholders, so patterns spanning the interpolation boundary may not match.
- First-arg only: `->query($sql, $bindings)` scans `$sql`, not the bindings.

## License

OSL-3.0 — same as Maho core.
