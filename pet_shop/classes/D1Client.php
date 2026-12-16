<?php
/**
 * Cloudflare D1 Client & mysqli-compatible Adapter for PHP.
 *
 * Supports two server-side transport modes:
 *  1. Cloudflare Worker Proxy API (D1_API_URL + optional D1_API_SECRET)
 *  2. Cloudflare D1 HTTP REST API (CLOUDFLARE_ACCOUNT_ID + D1_DATABASE_ID + CLOUDFLARE_API_TOKEN)
 *
 * Also translates legacy MySQL syntax/functions in existing queries into SQLite-compatible SQL.
 */

if (!defined('MYSQLI_ASSOC')) {
    define('MYSQLI_ASSOC', 1);
}
if (!defined('MYSQLI_NUM')) {
    define('MYSQLI_NUM', 2);
}
if (!defined('MYSQLI_BOTH')) {
    define('MYSQLI_BOTH', 3);
}

class D1Result
{
    /** @var int */
    public $num_rows = 0;

    /** @var array<int, array<string, mixed>> */
    private $rows = [];

    /** @var int */
    private $cursor = 0;

    /**
     * @param array<int, array<string, mixed>> $rows
     */
    public function __construct(array $rows = [])
    {
        $this->rows = array_values($rows);
        $this->num_rows = count($this->rows);
    }

    /**
     * @return array<string, mixed>|null
     */
    public function fetch_assoc()
    {
        if ($this->cursor >= $this->num_rows) {
            return null;
        }
        return $this->rows[$this->cursor++];
    }

    /**
     * @return array<int|string, mixed>|null
     */
    public function fetch_array($mode = MYSQLI_BOTH)
    {
        $assoc = $this->fetch_assoc();
        if ($assoc === null) {
            return null;
        }
        if ($mode === MYSQLI_ASSOC) {
            return $assoc;
        }
        $num = array_values($assoc);
        if ($mode === MYSQLI_NUM) {
            return $num;
        }
        return $num + $assoc;
    }

    /**
     * @return array<int, array<int|string, mixed>>
     */
    public function fetch_all($mode = MYSQLI_ASSOC)
    {
        if ($mode === MYSQLI_ASSOC) {
            return $this->rows;
        }
        $out = [];
        foreach ($this->rows as $row) {
            $num = array_values($row);
            $out[] = ($mode === MYSQLI_NUM) ? $num : ($num + $row);
        }
        return $out;
    }

    public function data_seek($offset = 0)
    {
        $offset = (int)$offset;
        if ($offset < 0 || $offset >= $this->num_rows) {
            return false;
        }
        $this->cursor = $offset;
        return true;
    }

    public function free()
    {
        $this->rows = [];
        $this->num_rows = 0;
        $this->cursor = 0;
    }
}

class D1SqlTranslator
{
    /**
     * Translate a MySQL query string into valid SQLite SQL for Cloudflare D1.
     *
     * @param string   $sql
     * @param callable $readQueryFn function(string $selectSql): array<int, array<string, mixed>>
     * @return string
     */
    public static function translate($sql, callable $readQueryFn = null)
    {
        $sql = trim($sql);
        if ($sql === '') {
            return $sql;
        }

        // 1. Convert MySQL string literal escapes (\' -> '', \\ -> \, \" -> ")
        $sql = self::normalizeStringLiterals($sql);

        // 2. Rewrite MySQL "INSERT [IGNORE] INTO tbl SET a=1, b=2" to standard INSERT INTO tbl (a, b) VALUES (1, 2)
        $sql = self::rewriteInsertSet($sql);

        // 3. Replace MySQL-only functions outside string literals
        $sql = self::replaceFunctionCalls($sql, 'rand', function () {
            return 'RANDOM()';
        });

        $sql = self::replaceFunctionCalls($sql, 'unix_timestamp', function ($argsRaw) {
            $arg = trim($argsRaw);
            if ($arg === '') {
                return "CAST(strftime('%s', 'now') AS INTEGER)";
            }
            return "CAST(strftime('%s', {$arg}) AS INTEGER)";
        });

        $sql = self::replaceFunctionCalls($sql, 'concat', function ($argsRaw) {
            $parts = self::splitTopLevel($argsRaw, ',');
            if (empty($parts)) {
                return "''";
            }
            $mapped = array_map(function ($p) {
                return 'COALESCE(' . trim($p) . ", '')";
            }, $parts);
            return '(' . implode(' || ', $mapped) . ')';
        });

        // 4. Evaluate md5('literal') directly in PHP
        $sql = self::replaceFunctionCalls($sql, 'md5', function ($argsRaw) {
            $arg = trim($argsRaw);
            if (strlen($arg) >= 2 && $arg[0] === "'" && substr($arg, -1) === "'") {
                $inner = str_replace("''", "'", substr($arg, 1, -1));
                return "'" . md5($inner) . "'";
            }
            return "md5({$argsRaw})";
        });

        // 5. Resolve md5(column) = 'hash' against D1 rows so legacy hashed URL filters keep working
        if ($readQueryFn !== null && stripos($sql, 'md5(') !== false) {
            $sql = self::resolveMd5ColumnConditions($sql, $readQueryFn);
        }

        return $sql;
    }

    /**
     * Normalize MySQL backslash escapes inside single-quoted string literals to SQLite syntax.
     */
    private static function normalizeStringLiterals($sql)
    {
        $len = strlen($sql);
        $out = '';
        $i = 0;

        while ($i < $len) {
            $ch = $sql[$i];
            if ($ch === "'" ) {
                $out .= "'";
                $i++;
                while ($i < $len) {
                    $c = $sql[$i];
                    if ($c === '\\' && $i + 1 < $len) {
                        $next = $sql[$i + 1];
                        if ($next === "'") {
                            $out .= "''";
                            $i += 2;
                            continue;
                        }
                        if ($next === '"' || $next === '\\') {
                            $out .= $next;
                            $i += 2;
                            continue;
                        }
                        if ($next === 'n') {
                            $out .= "\n";
                            $i += 2;
                            continue;
                        }
                        if ($next === 'r') {
                            $out .= "\r";
                            $i += 2;
                            continue;
                        }
                        if ($next === 't') {
                            $out .= "\t";
                            $i += 2;
                            continue;
                        }
                        if ($next === '0') {
                            $i += 2;
                            continue;
                        }
                    }
                    if ($c === "'") {
                        if ($i + 1 < $len && $sql[$i + 1] === "'") {
                            $out .= "''";
                            $i += 2;
                            continue;
                        }
                        $out .= "'";
                        $i++;
                        break;
                    }
                    $out .= $c;
                    $i++;
                }
                continue;
            }

            if ($ch === '"' || $ch === '`') {
                $quote = $ch;
                $out .= $quote;
                $i++;
                while ($i < $len) {
                    $c = $sql[$i];
                    $out .= $c;
                    $i++;
                    if ($c === $quote) {
                        if ($i < $len && $sql[$i] === $quote) {
                            $out .= $quote;
                            $i++;
                            continue;
                        }
                        break;
                    }
                }
                continue;
            }

            $out .= $ch;
            $i++;
        }

        return $out;
    }

    /**
     * Rewrite MySQL `INSERT [IGNORE] INTO table SET k1=v1, k2=v2` into standard SQLite INSERT.
     */
    private static function rewriteInsertSet($sql)
    {
        if (!preg_match('/^\s*INSERT\s+(?:(IGNORE)\s+)?INTO\s+(`?[a-zA-Z0-9_]+`?)\s+SET\s+(.+?)\s*;?\s*$/is', $sql, $m)) {
            return $sql;
        }

        $ignore = !empty($m[1]) ? 'OR IGNORE ' : '';
        $table = $m[2];
        $assignments = self::splitTopLevel($m[3], ',');

        $cols = [];
        $vals = [];
        foreach ($assignments as $assign) {
            $pair = self::splitFirstTopLevel($assign, '=');
            if ($pair === null) {
                return $sql;
            }
            $cols[] = trim($pair[0]);
            $vals[] = trim($pair[1]);
        }

        return "INSERT {$ignore}INTO {$table} (" . implode(', ', $cols) . ') VALUES (' . implode(', ', $vals) . ')';
    }

    /**
     * Replace function calls `fnName(...)` outside quoted strings/identifiers.
     */
    private static function replaceFunctionCalls($sql, $fnName, callable $replacer)
    {
        $len = strlen($sql);
        $fnLen = strlen($fnName);
        $out = '';
        $i = 0;

        while ($i < $len) {
            $ch = $sql[$i];

            if ($ch === "'" || $ch === '"' || $ch === '`') {
                $end = self::findClosingQuote($sql, $i);
                $out .= substr($sql, $i, $end - $i);
                $i = $end;
                continue;
            }

            if (strncasecmp(substr($sql, $i, $fnLen), $fnName, $fnLen) === 0) {
                $prevOk = ($i === 0) || !preg_match('/[a-zA-Z0-9_]/', $sql[$i - 1]);
                if ($prevOk) {
                    $j = $i + $fnLen;
                    while ($j < $len && ctype_space($sql[$j])) {
                        $j++;
                    }
                    if ($j < $len && $sql[$j] === '(') {
                        $closePos = self::findMatchingParen($sql, $j);
                        if ($closePos !== -1) {
                            $argsRaw = substr($sql, $j + 1, $closePos - $j - 1);
                            $out .= $replacer($argsRaw);
                            $i = $closePos + 1;
                            continue;
                        }
                    }
                }
            }

            $out .= $ch;
            $i++;
        }

        return $out;
    }

    /**
     * Resolve `md5(col) = 'hash'` conditions by checking matching rows via D1.
     */
    private static function resolveMd5ColumnConditions($sql, callable $readQueryFn)
    {
        $mainTable = null;
        if (preg_match('/\bFROM\s+`?([a-zA-Z0-9_]+)`?/i', $sql, $tm)) {
            $mainTable = $tm[1];
        }

        return preg_replace_callback(
            '/md5\s*\(\s*(`?[a-zA-Z0-9_]+`?)\s*\)\s*=\s*\'([^\']*)\'/i',
            function ($m) use ($mainTable, $readQueryFn) {
                $colRaw = $m[1];
                $col = trim($colRaw, '`');
                $hash = strtolower(trim($m[2]));

                if (!preg_match('/^[a-f0-9]{32}$/', $hash)) {
                    return '1 = 0';
                }

                $lookupSql = null;
                if ($col === 'category_id') {
                    $lookupSql = 'SELECT id AS val FROM `categories`';
                } elseif ($col === 'sub_category_id') {
                    $lookupSql = 'SELECT id AS val FROM `sub_categories`';
                } elseif ($mainTable !== null) {
                    $lookupSql = "SELECT DISTINCT `{$col}` AS val FROM `{$mainTable}`";
                }

                if ($lookupSql === null) {
                    return '1 = 0';
                }

                $rows = $readQueryFn($lookupSql);
                foreach ($rows as $row) {
                    if (!array_key_exists('val', $row) || $row['val'] === null) {
                        continue;
                    }
                    if (md5((string)$row['val']) === $hash) {
                        $val = $row['val'];
                        if (is_numeric($val)) {
                            return "`{$col}` = {$val}";
                        }
                        $escaped = str_replace("'", "''", (string)$val);
                        return "`{$col}` = '{$escaped}'";
                    }
                }

                return '1 = 0';
            },
            $sql
        );
    }

    private static function findClosingQuote($sql, $start)
    {
        $len = strlen($sql);
        $quote = $sql[$start];
        $i = $start + 1;
        while ($i < $len) {
            if ($sql[$i] === $quote) {
                if ($i + 1 < $len && $sql[$i + 1] === $quote) {
                    $i += 2;
                    continue;
                }
                return $i + 1;
            }
            $i++;
        }
        return $len;
    }

    private static function findMatchingParen($sql, $openPos)
    {
        $len = strlen($sql);
        $depth = 0;
        $i = $openPos;
        while ($i < $len) {
            $ch = $sql[$i];
            if ($ch === "'" || $ch === '"' || $ch === '`') {
                $i = self::findClosingQuote($sql, $i);
                continue;
            }
            if ($ch === '(') {
                $depth++;
            } elseif ($ch === ')') {
                $depth--;
                if ($depth === 0) {
                    return $i;
                }
            }
            $i++;
        }
        return -1;
    }

    private static function splitTopLevel($str, $delimiter)
    {
        $parts = [];
        $len = strlen($str);
        $depth = 0;
        $start = 0;
        $i = 0;

        while ($i < $len) {
            $ch = $str[$i];
            if ($ch === "'" || $ch === '"' || $ch === '`') {
                $i = self::findClosingQuote($str, $i);
                continue;
            }
            if ($ch === '(') {
                $depth++;
            } elseif ($ch === ')') {
                $depth = max(0, $depth - 1);
            } elseif ($ch === $delimiter && $depth === 0) {
                $parts[] = substr($str, $start, $i - $start);
                $start = $i + 1;
            }
            $i++;
        }

        $tail = substr($str, $start);
        if (trim($tail) !== '') {
            $parts[] = $tail;
        }
        return $parts;
    }

    private static function splitFirstTopLevel($str, $delimiter)
    {
        $len = strlen($str);
        $depth = 0;
        $i = 0;

        while ($i < $len) {
            $ch = $str[$i];
            if ($ch === "'" || $ch === '"' || $ch === '`') {
                $i = self::findClosingQuote($str, $i);
                continue;
            }
            if ($ch === '(') {
                $depth++;
            } elseif ($ch === ')') {
                $depth = max(0, $depth - 1);
            } elseif ($ch === $delimiter && $depth === 0) {
                return [
                    substr($str, 0, $i),
                    substr($str, $i + 1),
                ];
            }
            $i++;
        }

        return null;
    }
}

class D1Client
{
    /** @var string */
    public $error = '';

    /** @var int */
    public $errno = 0;

    /** @var int */
    public $insert_id = 0;

    /** @var int */
    public $affected_rows = 0;

    /** @var string */
    private $accountId;

    /** @var string */
    private $apiToken;

    /** @var string */
    private $databaseId;

    /** @var string */
    private $apiUrl;

    /** @var string */
    private $apiSecret;

    /** @var int */
    private $timeout = 20;

    public function __construct(array $config = [])
    {
        $this->accountId = trim((string)($config['account_id'] ?? ''));
        $this->apiToken = trim((string)($config['api_token'] ?? ''));
        $this->databaseId = trim((string)($config['database_id'] ?? ''));
        $this->apiUrl = rtrim(trim((string)($config['api_url'] ?? '')), '/');
        $this->apiSecret = trim((string)($config['api_secret'] ?? ''));
    }

    public function isConfigured()
    {
        if ($this->apiUrl !== '') {
            return true;
        }
        return ($this->accountId !== '' && $this->apiToken !== '' && $this->databaseId !== '');
    }

    public function real_escape_string($value)
    {
        $value = str_replace("\0", '', (string)$value);
        return str_replace("'", "''", $value);
    }

    /**
     * Execute a SQL query against Cloudflare D1 (translates MySQL syntax automatically).
     *
     * @param string $sql
     * @return D1Result|bool
     */
    public function query($sql)
    {
        $this->error = '';
        $this->errno = 0;
        $this->insert_id = 0;
        $this->affected_rows = 0;

        if (!$this->isConfigured()) {
            $this->errno = 1045;
            $this->error = 'Cloudflare D1 credentials are not configured.';
            error_log('[PetShop D1] ' . $this->error);
            return false;
        }

        $translatedSql = D1SqlTranslator::translate($sql, function ($lookupSql) {
            $res = $this->executeRaw($lookupSql);
            return is_array($res['results'] ?? null) ? $res['results'] : [];
        });

        $response = $this->executeRaw($translatedSql);
        if (!$response['ok']) {
            $this->errno = (int)($response['code'] ?: 1);
            $this->error = (string)$response['error'];
            error_log('[PetShop D1] Query failed: ' . $this->error);
            return false;
        }

        if ($this->isReadStatement($translatedSql)) {
            return new D1Result($response['results']);
        }

        $this->insert_id = (int)($response['meta']['last_row_id'] ?? 0);
        $this->affected_rows = (int)($response['meta']['changes'] ?? 0);
        return true;
    }

    /**
     * Execute raw SQLite SQL without translation (used by schema initializer).
     *
     * @param string $sql
     * @param array<int, mixed> $params
     * @return array{ok:bool, results:array, meta:array, error:string, code:int}
     */
    public function executeRaw($sql, array $params = [])
    {
        if (!function_exists('curl_init')) {
            return [
                'ok' => false,
                'results' => [],
                'meta' => [],
                'error' => 'PHP cURL extension is required for Cloudflare D1.',
                'code' => 500,
            ];
        }

        if ($this->apiUrl !== '') {
            $endpoint = preg_match('#/query$#', $this->apiUrl) ? $this->apiUrl : ($this->apiUrl . '/query');
            $headers = ['Content-Type: application/json'];
            if ($this->apiSecret !== '') {
                $headers[] = 'Authorization: Bearer ' . $this->apiSecret;
                $headers[] = 'X-API-Secret: ' . $this->apiSecret;
            }
        } else {
            $endpoint = sprintf(
                'https://api.cloudflare.com/client/v4/accounts/%s/d1/database/%s/query',
                rawurlencode($this->accountId),
                rawurlencode($this->databaseId)
            );
            $headers = [
                'Content-Type: application/json',
                'Authorization: Bearer ' . $this->apiToken,
            ];
        }

        $payload = ['sql' => $sql];
        if (!empty($params)) {
            $payload['params'] = array_values($params);
        }

        $ch = curl_init($endpoint);
        curl_setopt_array($ch, [
            CURLOPT_POST => true,
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_HTTPHEADER => $headers,
            CURLOPT_POSTFIELDS => json_encode($payload),
            CURLOPT_TIMEOUT => $this->timeout,
            CURLOPT_CONNECTTIMEOUT => 10,
        ]);

        $rawBody = curl_exec($ch);
        $curlErr = curl_error($ch);
        $httpCode = (int)curl_getinfo($ch, CURLINFO_HTTP_CODE);
        curl_close($ch);

        if ($rawBody === false || $curlErr !== '') {
            return [
                'ok' => false,
                'results' => [],
                'meta' => [],
                'error' => 'Network error communicating with Cloudflare D1: ' . $curlErr,
                'code' => 502,
            ];
        }

        $decoded = json_decode($rawBody, true);
        if (!is_array($decoded)) {
            return [
                'ok' => false,
                'results' => [],
                'meta' => [],
                'error' => "Invalid JSON response from Cloudflare D1 (HTTP {$httpCode}).",
                'code' => $httpCode ?: 500,
            ];
        }

        // Standard Cloudflare API format: { success, errors, result: [{ results, success, meta }] }
        if (isset($decoded['success']) && $decoded['success'] === false) {
            $msg = 'Cloudflare D1 error';
            $code = $httpCode ?: 500;
            if (!empty($decoded['errors'][0])) {
                $msg = $decoded['errors'][0]['message'] ?? $msg;
                $code = (int)($decoded['errors'][0]['code'] ?? $code);
            } elseif (!empty($decoded['error'])) {
                $msg = (string)$decoded['error'];
            }
            return [
                'ok' => false,
                'results' => [],
                'meta' => [],
                'error' => $msg,
                'code' => $code,
            ];
        }

        // Support both Cloudflare D1 REST response array and direct Worker response
        if (isset($decoded['result']) && is_array($decoded['result'])) {
            $first = isset($decoded['result'][0]) && is_array($decoded['result'][0])
                ? $decoded['result'][0]
                : $decoded['result'];
            return [
                'ok' => true,
                'results' => is_array($first['results'] ?? null) ? $first['results'] : [],
                'meta' => is_array($first['meta'] ?? null) ? $first['meta'] : [],
                'error' => '',
                'code' => 0,
            ];
        }

        if (isset($decoded['results']) && is_array($decoded['results'])) {
            return [
                'ok' => true,
                'results' => $decoded['results'],
                'meta' => is_array($decoded['meta'] ?? null) ? $decoded['meta'] : [],
                'error' => '',
                'code' => 0,
            ];
        }

        return [
            'ok' => $httpCode >= 200 && $httpCode < 300,
            'results' => [],
            'meta' => [],
            'error' => $httpCode >= 400 ? "HTTP {$httpCode} from D1 endpoint." : '',
            'code' => $httpCode >= 400 ? $httpCode : 0,
        ];
    }

    public function ping()
    {
        $res = $this->executeRaw('SELECT 1 AS ok');
        return $res['ok'];
    }

    public function close()
    {
        return true;
    }

    private function isReadStatement($sql)
    {
        return (bool)preg_match('/^\s*(SELECT|PRAGMA|WITH|EXPLAIN)\b/i', $sql);
    }
}

class D1Initializer
{
    private static $checked = false;

    /**
     * Automatically initialize D1 schema and default seed if tables are missing.
     * Safe and idempotent across concurrent/repeated requests.
     */
    public static function ensureInitialized(D1Client $client)
    {
        if (self::$checked || !$client->isConfigured()) {
            return;
        }
        self::$checked = true;

        $check = $client->executeRaw("SELECT name FROM sqlite_master WHERE type='table' AND name='system_info'");
        if ($check['ok'] && !empty($check['results'])) {
            return;
        }
        if ($check['ok'] && empty($check['results'])) {
            self::runSqlFile($client);
        }
    }

    /**
     * Run database/pet_shop_d1.sql statements idempotently.
     *
     * @return array{ok:bool, executed:int, errors:array<int, string>}
     */
    public static function runSqlFile(D1Client $client, $sqlPath = null)
    {
        if ($sqlPath === null) {
            $sqlPath = dirname(__DIR__) . '/database/pet_shop_d1.sql';
        }
        if (!is_file($sqlPath)) {
            return ['ok' => false, 'executed' => 0, 'errors' => ["Schema file not found: {$sqlPath}"]];
        }

        $sqlContent = file_get_contents($sqlPath);
        $statements = self::splitStatements($sqlContent);
        $executed = 0;
        $errors = [];

        foreach ($statements as $stmt) {
            $res = $client->executeRaw($stmt);
            if ($res['ok']) {
                $executed++;
            } else {
                $errors[] = $res['error'] . ' [SQL: ' . substr($stmt, 0, 120) . ']';
            }
        }

        return [
            'ok' => empty($errors),
            'executed' => $executed,
            'errors' => $errors,
        ];
    }

    /**
     * Split SQLite script into statements, preserving strings and CREATE TRIGGER ... BEGIN ... END blocks.
     *
     * @return array<int, string>
     */
    public static function splitStatements($sql)
    {
        $statements = [];
        $len = strlen($sql);
        $buf = '';
        $inTriggerBody = false;
        $i = 0;

        while ($i < $len) {
            $ch = $sql[$i];

            // Skip line comments outside strings
            if ($ch === '-' && $i + 1 < $len && $sql[$i + 1] === '-') {
                while ($i < $len && $sql[$i] !== "\n") {
                    $i++;
                }
                continue;
            }

            // Preserve string/identifier literals verbatim
            if ($ch === "'" || $ch === '"' || $ch === '`') {
                $quote = $ch;
                $buf .= $ch;
                $i++;
                while ($i < $len) {
                    $c = $sql[$i];
                    $buf .= $c;
                    $i++;
                    if ($c === $quote) {
                        if ($i < $len && $sql[$i] === $quote) {
                            $buf .= $quote;
                            $i++;
                            continue;
                        }
                        break;
                    }
                }
                continue;
            }

            if (!$inTriggerBody && preg_match('/\bCREATE\s+TRIGGER\b/i', $buf) && preg_match('/\bBEGIN\s*$/i', $buf . $ch)) {
                $inTriggerBody = true;
            }

            if ($ch === ';') {
                if ($inTriggerBody) {
                    $buf .= $ch;
                    if (preg_match('/\bEND\s*;\s*$/i', $buf)) {
                        $trimmed = trim($buf);
                        if ($trimmed !== '') {
                            $statements[] = $trimmed;
                        }
                        $buf = '';
                        $inTriggerBody = false;
                    }
                } else {
                    $trimmed = trim($buf);
                    if ($trimmed !== '') {
                        $statements[] = $trimmed;
                    }
                    $buf = '';
                }
                $i++;
                continue;
            }

            $buf .= $ch;
            $i++;
        }

        $tail = trim($buf);
        if ($tail !== '') {
            $statements[] = $tail;
        }

        return $statements;
    }
}
