<?php
/**
 * Phase 4.2.1 PHP Runtime & SQL Schema Verification Harness
 *
 * Loads the actual PrestaShop module files (`mithranagroapp.php`, `upgrade/upgrade-1.5.0.php`,
 * `classes/HeadlessCustomerApi.php`, `classes/OperationalMarketplaceApi.php`) and runs
 * runtime tests against a strict DDL-enforcing in-memory relational engine parsed directly
 * from `mithranagroapp.php`'s CREATE TABLE statements.
 *
 * Note: This verifies PHP runtime logic, schema equivalence, SQL column validity,
 * NOT NULL constraints, UNIQUE constraints, and transaction rollback locally without
 * requiring a live MySQL server.
 */

define('_PS_VERSION_', '9.2.1');
define('_MYSQL_ENGINE_', 'InnoDB');
define('_DB_PREFIX_', 'ps_');

function pSQL($str)
{
    return addslashes((string) $str);
}

function bqSQL($str)
{
    return str_replace('`', '', (string) $str);
}

class PrestaShopLogger
{
    public static $logs = [];

    public static function addLog($message, $severity = 1)
    {
        self::$logs[] = ['message' => (string) $message, 'severity' => (int) $severity];
    }

    public static function reset()
    {
        self::$logs = [];
    }
}

class Configuration
{
    public static $values = [];

    public static function get($key)
    {
        return self::$values[$key] ?? '';
    }
}

class Module
{
    public $name;
    public $tab;
    public $version;
    public $author;
    public $need_instance;
    public $bootstrap;
    public $displayName;
    public $description;
    public $ps_versions_compliancy;

    public function __construct()
    {
    }

    public function l($str)
    {
        return $str;
    }
}

class PaymentModule extends Module
{
}

/**
 * Strict DDL-enforcing in-memory Db double parsed from actual CREATE TABLE statements.
 */
class Db
{
    private static $instance;

    /** @var array<string, array{columns: array<string, array{notNull: bool, hasDefault: bool, autoInc: bool}>, uniques: array<string, string[]>, keys: array<string, string[]>}> */
    public $schema = [];
    /** @var array<string, array<int, array<string, mixed>>> */
    public $tables = [];
    /** @var array<string, int> */
    public $autoInc = [];
    public $lastInsertId = 0;
    public $failNextInsertTable = null;
    private $txSnapshot = null;

    public static function getInstance()
    {
        if (!self::$instance) {
            self::$instance = new self();
        }
        return self::$instance;
    }

    public static function reset()
    {
        self::$instance = new self();
        return self::$instance;
    }

    public function Insert_ID()
    {
        return $this->lastInsertId;
    }

    public function parseAndCreateTable($sql)
    {
        if (!preg_match('/CREATE\s+TABLE\s+(?:IF\s+NOT\s+EXISTS\s+)?`([^`]+)`\s*\((.*)\)\s*ENGINE=/is', $sql, $m)) {
            throw new RuntimeException('Could not parse CREATE TABLE: ' . $sql);
        }
        $table = $m[1];
        if (isset($this->schema[$table])) {
            return true;
        }
        $body = $m[2];
        $lines = preg_split('/\r?\n/', $body);
        $cols = [];
        $uniques = [];
        $keys = [];
        foreach ($lines as $rawLine) {
            $line = trim($rawLine, " \t,");
            if ($line === '') {
                continue;
            }
            if (preg_match('/^PRIMARY\s+KEY\s*\(([^)]+)\)/i', $line, $pm)) {
                preg_match_all('/`([^`]+)`/', $pm[1], $pkCols);
                $uniques['PRIMARY'] = $pkCols[1];
                continue;
            }
            if (preg_match('/^UNIQUE\s+KEY\s+`([^`]+)`\s*\(([^)]+)\)/i', $line, $um)) {
                preg_match_all('/`([^`]+)`/', $um[2], $uCols);
                $uniques[$um[1]] = $uCols[1];
                continue;
            }
            if (preg_match('/^KEY\s+`([^`]+)`\s*\(([^)]+)\)/i', $line, $km)) {
                preg_match_all('/`([^`]+)`/', $km[2], $kCols);
                $keys[$km[1]] = $kCols[1];
                continue;
            }
            if (preg_match('/^`([^`]+)`\s+(.*)$/i', $line, $cm)) {
                $colName = $cm[1];
                $def = $cm[2];
                $cols[$colName] = [
                    'notNull' => stripos($def, 'NOT NULL') !== false,
                    'hasDefault' => stripos($def, 'DEFAULT ') !== false,
                    'autoInc' => stripos($def, 'AUTO_INCREMENT') !== false,
                ];
            }
        }
        $this->schema[$table] = ['columns' => $cols, 'uniques' => $uniques, 'keys' => $keys];
        $this->tables[$table] = [];
        $this->autoInc[$table] = 0;
        return true;
    }

    public function execute($sql)
    {
        $trimmed = trim($sql);
        if (strcasecmp($trimmed, 'START TRANSACTION') === 0) {
            $this->txSnapshot = ['tables' => $this->tables, 'autoInc' => $this->autoInc, 'lastInsertId' => $this->lastInsertId];
            return true;
        }
        if (strcasecmp($trimmed, 'COMMIT') === 0) {
            $this->txSnapshot = null;
            return true;
        }
        if (strcasecmp($trimmed, 'ROLLBACK') === 0) {
            if ($this->txSnapshot !== null) {
                $this->tables = $this->txSnapshot['tables'];
                $this->autoInc = $this->txSnapshot['autoInc'];
                $this->lastInsertId = $this->txSnapshot['lastInsertId'];
                $this->txSnapshot = null;
            }
            return true;
        }
        if (stripos($trimmed, 'CREATE TABLE') === 0) {
            return $this->parseAndCreateTable($trimmed);
        }
        if (preg_match('/^ALTER\s+TABLE\s+`([^`]+)`\s+ADD\s+`([^`]+)`\s+(.*)$/is', $trimmed, $m)) {
            $table = $m[1];
            $col = $m[2];
            $def = $m[3];
            if (!isset($this->schema[$table])) {
                return false;
            }
            $this->schema[$table]['columns'][$col] = [
                'notNull' => stripos($def, 'NOT NULL') !== false,
                'hasDefault' => stripos($def, 'DEFAULT ') !== false,
                'autoInc' => false,
            ];
            return true;
        }
        if (preg_match('/^ALTER\s+TABLE\s+`([^`]+)`\s+ADD\s+(UNIQUE\s+)?KEY\s+`([^`]+)`\s*\(([^)]+)\)/is', $trimmed, $m)) {
            $table = $m[1];
            $isUnique = trim($m[2]) !== '';
            $idxName = $m[3];
            preg_match_all('/`([^`]+)`/', $m[4], $cols);
            if ($isUnique) {
                // Check for duplicates before allowing unique index
                $seen = [];
                foreach ($this->tables[$table] as $row) {
                    $k = implode('|', array_map(function ($c) use ($row) { return (string) ($row[$c] ?? ''); }, $cols[1]));
                    if (isset($seen[$k])) {
                        return false;
                    }
                    $seen[$k] = true;
                }
                $this->schema[$table]['uniques'][$idxName] = $cols[1];
            } else {
                $this->schema[$table]['keys'][$idxName] = $cols[1];
            }
            return true;
        }
        // Rate limit UPSERT on mithranagro_attempt
        if (preg_match('/^INSERT\s+INTO\s+`([^`]+mithranagro_attempt)`.*VALUES\s*\(\'([^\']+)\',\s*\'([^\']+)\',\s*(\d+),\s*1\)/is', $trimmed, $m)) {
            $table = $m[1];
            $scope = $m[2];
            $hash = $m[3];
            $bucket = (int) $m[4];
            foreach ($this->tables[$table] as &$row) {
                if ($row['scope'] === $scope && $row['subject_hash'] === $hash && (int) $row['bucket'] === $bucket) {
                    $row['attempts'] = (int) $row['attempts'] + 1;
                    return true;
                }
            }
            unset($row);
            return $this->insert('mithranagro_attempt', [
                'scope' => $scope,
                'subject_hash' => $hash,
                'bucket' => $bucket,
                'attempts' => 1,
            ]);
        }
        // Stock decrement UPDATE on mithranagro_farm_listing
        if (preg_match('/^UPDATE\s+`([^`]+mithranagro_farm_listing)`\s+SET\s+`stock_quantity`\s*=\s*GREATEST\(0,\s*`stock_quantity`\s*-\s*(\d+)\),\s*`date_upd`\s*=\s*\'([^\']+)\'\s*WHERE\s+`id_listing`\s*=\s*(\d+)/is', $trimmed, $m)) {
            $table = $m[1];
            $qty = (int) $m[2];
            $now = $m[3];
            $listingId = (int) $m[4];
            foreach ($this->tables[$table] as &$row) {
                if ((int) $row['id_listing'] === $listingId) {
                    $row['stock_quantity'] = max(0, (int) $row['stock_quantity'] - $qty);
                    $row['date_upd'] = $now;
                }
            }
            unset($row);
            return true;
        }
        throw new RuntimeException('Unhandled Db::execute SQL: ' . $trimmed);
    }

    public function insert($shortTable, array $data)
    {
        if ($this->failNextInsertTable === $shortTable) {
            $this->failNextInsertTable = null;
            return false;
        }
        $table = _DB_PREFIX_ . $shortTable;
        if (!isset($this->schema[$table])) {
            throw new RuntimeException("SCHEMA ERROR: Table `{$table}` does not exist.");
        }
        $cols = $this->schema[$table]['columns'];
        // 1. Validate every inserted column exists in DDL
        foreach (array_keys($data) as $col) {
            if (!isset($cols[$col])) {
                throw new RuntimeException("SCHEMA ERROR: INSERT into `{$table}` references non-existent column `{$col}`.");
            }
        }
        // 2. Assign AUTO_INCREMENT & check all required NOT NULL columns without defaults
        $row = [];
        foreach ($cols as $colName => $meta) {
            if ($meta['autoInc']) {
                $this->autoInc[$table]++;
                $row[$colName] = $this->autoInc[$table];
                $this->lastInsertId = $row[$colName];
            } elseif (array_key_exists($colName, $data)) {
                $row[$colName] = is_string($data[$colName]) ? stripslashes($data[$colName]) : $data[$colName];
            } elseif ($meta['notNull'] && !$meta['hasDefault']) {
                throw new RuntimeException("SCHEMA ERROR: INSERT into `{$table}` omitted required NOT NULL column `{$colName}`.");
            } else {
                $row[$colName] = $meta['notNull'] ? '' : null;
            }
        }
        // 3. Enforce UNIQUE constraints
        foreach ($this->schema[$table]['uniques'] as $idxName => $uCols) {
            if ($idxName === 'PRIMARY') {
                continue;
            }
            $newKey = implode('|', array_map(function ($c) use ($row) { return (string) ($row[$c] ?? ''); }, $uCols));
            foreach ($this->tables[$table] as $existing) {
                $exKey = implode('|', array_map(function ($c) use ($existing) { return (string) ($existing[$c] ?? ''); }, $uCols));
                if ($newKey === $exKey) {
                    throw new RuntimeException("UNIQUE CONSTRAINT VIOLATION on `{$table}`.`{$idxName}` ({$newKey}).");
                }
            }
        }
        $this->tables[$table][] = $row;
        return true;
    }

    public function update($shortTable, array $data, $where)
    {
        $table = _DB_PREFIX_ . $shortTable;
        if (!isset($this->schema[$table])) {
            throw new RuntimeException("SCHEMA ERROR: Table `{$table}` does not exist.");
        }
        $cols = $this->schema[$table]['columns'];
        foreach (array_keys($data) as $col) {
            if (!isset($cols[$col])) {
                throw new RuntimeException("SCHEMA ERROR: UPDATE on `{$table}` references non-existent column `{$col}`.");
            }
        }
        foreach ($this->tables[$table] as &$row) {
            if ($this->matchesSimpleWhere($row, $where)) {
                foreach ($data as $k => $v) {
                    $row[$k] = is_string($v) ? stripslashes($v) : $v;
                }
            }
        }
        unset($row);
        return true;
    }

    private function matchesSimpleWhere(array $row, $where)
    {
        $parts = preg_split('/\s+AND\s+/i', trim($where));
        foreach ($parts as $part) {
            $part = trim($part);
            if (preg_match('/^(?:[a-z]+\.)?`([^`]+)`\s*=\s*\'([^\']*)\'$/i', $part, $m)) {
                if ((string) ($row[$m[1]] ?? '') !== stripslashes($m[2])) {
                    return false;
                }
            } elseif (preg_match('/^(?:[a-z]+\.)?`([^`]+)`\s*!=\s*\'([^\']*)\'$/i', $part, $m)) {
                if ((string) ($row[$m[1]] ?? '') === stripslashes($m[2])) {
                    return false;
                }
            } elseif (preg_match('/^(?:[a-z]+\.)?`([^`]+)`\s+IN\s*\(([^)]+)\)$/i', $part, $m)) {
                preg_match_all('/\'([^\']*)\'/', $m[2], $vals);
                if (!in_array((string) ($row[$m[1]] ?? ''), $vals[1], true)) {
                    return false;
                }
            } elseif (preg_match('/^(?:[a-z]+\.)?`([^`]+)`\s*=\s*(\d+)$/i', $part, $m)) {
                if ((int) ($row[$m[1]] ?? 0) !== (int) $m[2]) {
                    return false;
                }
            } elseif (preg_match('/^(?:[a-z]+\.)?`([^`]+)`\s*>\s*NOW\(\)$/i', $part, $m)) {
                if (strtotime((string) ($row[$m[1]] ?? '1970-01-01')) <= time()) {
                    return false;
                }
            }
        }
        return true;
    }

    public function getValue($sql)
    {
        $trimmed = trim($sql);
        // INFORMATION_SCHEMA.COLUMNS
        if (preg_match('/FROM\s+INFORMATION_SCHEMA\.COLUMNS.*TABLE_NAME\s*=\s*\'([^\']+)\'.*COLUMN_NAME\s*=\s*\'([^\']+)\'/is', $trimmed, $m)) {
            return isset($this->schema[$m[1]]['columns'][$m[2]]) ? 1 : 0;
        }
        // INFORMATION_SCHEMA.STATISTICS
        if (preg_match('/FROM\s+INFORMATION_SCHEMA\.STATISTICS.*TABLE_NAME\s*=\s*\'([^\']+)\'.*INDEX_NAME\s*=\s*\'([^\']+)\'/is', $trimmed, $m)) {
            $has = isset($this->schema[$m[1]]['uniques'][$m[2]]) || isset($this->schema[$m[1]]['keys'][$m[2]]);
            return $has ? 1 : 0;
        }
        // SELECT COUNT(*) FROM table [WHERE ...]
        if (preg_match('/^SELECT\s+COUNT\(\*\)\s+FROM\s+`([^`]+)`(?:\s+WHERE\s+(.*))?$/is', $trimmed, $m)) {
            $table = $m[1];
            $where = $m[2] ?? '';
            $count = 0;
            foreach ($this->tables[$table] ?? [] as $row) {
                if ($where === '' || $this->matchesSimpleWhere($row, $where)) {
                    $count++;
                }
            }
            return $count;
        }
        // SELECT `col` FROM `table` WHERE ...
        if (preg_match('/^SELECT\s+`([^`]+)`\s+FROM\s+`([^`]+)`\s+WHERE\s+(.*)$/is', $trimmed, $m)) {
            $col = $m[1];
            $table = $m[2];
            $where = $m[3];
            if (!isset($this->schema[$table]['columns'][$col])) {
                throw new RuntimeException("SCHEMA ERROR: SELECT `{$col}` from `{$table}` does not exist.");
            }
            foreach ($this->tables[$table] ?? [] as $row) {
                if ($this->matchesSimpleWhere($row, $where)) {
                    return $row[$col];
                }
            }
            return false;
        }
        throw new RuntimeException('Unhandled Db::getValue SQL: ' . $trimmed);
    }

    public function getRow($sql)
    {
        $rows = $this->executeS($sql);
        return (is_array($rows) && !empty($rows)) ? $rows[0] : false;
    }

    public function executeS($sql)
    {
        $trimmed = trim($sql);

        // Duplicate check in upgrade-1.5.0.php
        if (preg_match('/SELECT\s+`id_order`,\s*`id_vendor`,\s*`id_farm`,\s*COUNT\(\*\)\s+AS\s+`dup_count`\s+FROM\s+`([^`]+)`/is', $trimmed, $m)) {
            $table = $m[1];
            $counts = [];
            foreach ($this->tables[$table] ?? [] as $row) {
                $k = $row['id_order'] . '|' . $row['id_vendor'] . '|' . $row['id_farm'];
                if (!isset($counts[$k])) {
                    $counts[$k] = ['id_order' => $row['id_order'], 'id_vendor' => $row['id_vendor'], 'id_farm' => $row['id_farm'], 'dup_count' => 0];
                }
                $counts[$k]['dup_count']++;
            }
            return array_values(array_filter($counts, function ($c) { return $c['dup_count'] > 1; }));
        }

        // Session join query in OperationalMarketplaceApi::requireOpsUser
        if (strpos($trimmed, 'mithranagro_ops_session` s') !== false) {
            preg_match('/token_hash`\s*=\s*\'([^\']+)\'/', $trimmed, $tm);
            $tokenHash = $tm[1] ?? '';
            foreach ($this->tables[_DB_PREFIX_ . 'mithranagro_ops_session'] as $s) {
                if ($s['token_hash'] === $tokenHash && (int) $s['revoked'] === 0 && strtotime($s['expires_at']) > time()) {
                    foreach ($this->tables[_DB_PREFIX_ . 'mithranagro_ops_user'] as $u) {
                        if ((int) $u['id_ops_user'] === (int) $s['id_ops_user'] && (int) $u['active'] === 1) {
                            return [array_merge($u, [
                                'id_ops_user' => $s['id_ops_user'],
                                'session_role' => $s['role'],
                                'password_fingerprint' => $s['password_fingerprint'],
                            ])];
                        }
                    }
                }
            }
            return [];
        }

        // orderSubOrdersPayload multi-join query (validates every referenced column against schema!)
        if (strpos($trimmed, 'mithranagro_suborder` s') !== false && strpos($trimmed, 'mithranagro_vendor` v') !== false) {
            // Strictly validate every `alias`.`col` reference against the real DDL!
            $aliasMap = [
                's' => _DB_PREFIX_ . 'mithranagro_suborder',
                'f' => _DB_PREFIX_ . 'mithranagro_farm',
                'v' => _DB_PREFIX_ . 'mithranagro_vendor',
                'da' => _DB_PREFIX_ . 'mithranagro_delivery_assignment',
                'dp' => _DB_PREFIX_ . 'mithranagro_delivery_partner',
            ];
            preg_match_all('/\b(s|f|v|da|dp)\.`([^`]+)`/', $trimmed, $refs, PREG_SET_ORDER);
            foreach ($refs as $ref) {
                $tbl = $aliasMap[$ref[1]];
                $col = $ref[2];
                if (!isset($this->schema[$tbl]['columns'][$col])) {
                    throw new RuntimeException("SCHEMA ERROR: SELECT references non-existent column `{$ref[1]}`.`{$col}` on `{$tbl}`.");
                }
            }
            preg_match('/s\.`id_order`\s*=\s*(\d+)/', $trimmed, $om);
            $orderId = (int) ($om[1] ?? 0);
            $out = [];
            foreach ($this->tables[_DB_PREFIX_ . 'mithranagro_suborder'] as $s) {
                if ((int) $s['id_order'] !== $orderId) {
                    continue;
                }
                $farm = null;
                foreach ($this->tables[_DB_PREFIX_ . 'mithranagro_farm'] as $f) {
                    if ((int) $f['id_farm'] === (int) $s['id_farm']) {
                        $farm = $f;
                        break;
                    }
                }
                $vendor = null;
                foreach ($this->tables[_DB_PREFIX_ . 'mithranagro_vendor'] as $v) {
                    if ((int) $v['id_vendor'] === (int) $s['id_vendor']) {
                        $vendor = $v;
                        break;
                    }
                }
                $da = null;
                foreach ($this->tables[_DB_PREFIX_ . 'mithranagro_delivery_assignment'] as $a) {
                    if ((int) $a['id_suborder'] === (int) $s['id_suborder']) {
                        $da = $a;
                        break;
                    }
                }
                $dp = null;
                if ($da !== null) {
                    foreach ($this->tables[_DB_PREFIX_ . 'mithranagro_delivery_partner'] as $p) {
                        if ((int) $p['id_delivery_partner'] === (int) $da['id_delivery_partner']) {
                            $dp = $p;
                            break;
                        }
                    }
                }
                $out[] = array_merge($s, [
                    'suborder_farm_name' => $s['farm_name'],
                    'farm_name' => $farm['name'] ?? null,
                    'farm_slug' => $farm['slug'] ?? null,
                    'farm_location' => $farm['location'] ?? null,
                    'vendor_name' => $vendor['business_name'] ?? null,
                    'id_delivery_partner' => $da['id_delivery_partner'] ?? null,
                    'delivery_status' => $da['status'] ?? null,
                    'delivery_partner_name' => $dp['full_name'] ?? null,
                    'delivery_partner_phone' => $dp['phone'] ?? null,
                ]);
            }
            return $out;
        }

        // Delivery jobs join
        if (strpos($trimmed, 'mithranagro_delivery_assignment` a') !== false && strpos($trimmed, 'mithranagro_suborder` s') !== false) {
            preg_match('/a\.`id_delivery_partner`\s*=\s*(\d+)/', $trimmed, $pm);
            $partnerId = (int) ($pm[1] ?? 0);
            $out = [];
            foreach ($this->tables[_DB_PREFIX_ . 'mithranagro_delivery_assignment'] as $a) {
                if ($partnerId > 0 && (int) $a['id_delivery_partner'] !== $partnerId) {
                    continue;
                }
                foreach ($this->tables[_DB_PREFIX_ . 'mithranagro_suborder'] as $s) {
                    if ((int) $s['id_suborder'] === (int) $a['id_suborder']) {
                        $out[] = array_merge($a, [
                            'farm_name' => $s['farm_name'],
                            'suborder_status' => $s['status'],
                            'total' => $s['total'],
                        ]);
                    }
                }
            }
            return $out;
        }

        // Pincode + Zone join in HeadlessCustomerApi & DeliveryNetworkApi
        if (strpos($trimmed, 'mithranagro_serviceable_pincode` p') !== false && strpos($trimmed, 'mithranagro_delivery_zone` z') !== false) {
            preg_match('/p\.`pincode`\s*=\s*\'([^\']+)\'/', $trimmed, $pm);
            $pinFilter = $pm[1] ?? null;
            $out = [];
            foreach ($this->tables[_DB_PREFIX_ . 'mithranagro_serviceable_pincode'] ?? [] as $p) {
                if ($pinFilter !== null && (string) $p['pincode'] !== $pinFilter) {
                    continue;
                }
                $z = null;
                foreach ($this->tables[_DB_PREFIX_ . 'mithranagro_delivery_zone'] ?? [] as $zr) {
                    if ((int) $zr['id_zone'] === (int) $p['id_zone']) {
                        $z = $zr;
                        break;
                    }
                }
                $out[] = array_merge($p, [
                    'zone_name' => $z['name'] ?? '',
                    'is_coimbatore_hub' => $z['is_coimbatore_hub'] ?? 0,
                ]);
            }
            return $out;
        }

        // Order delivery + delivery partner join in HeadlessCustomerApi::orderDeliveryAssignmentPayload
        if (strpos($trimmed, 'mithranagro_order_delivery` od') !== false && strpos($trimmed, 'mithranagro_delivery_partner` dp') !== false) {
            preg_match('/od\.`id_order`\s*=\s*(\d+)/', $trimmed, $om);
            $oid = (int) ($om[1] ?? 0);
            $out = [];
            foreach ($this->tables[_DB_PREFIX_ . 'mithranagro_order_delivery'] ?? [] as $od) {
                if ((int) $od['id_order'] !== $oid) {
                    continue;
                }
                $dp = null;
                foreach ($this->tables[_DB_PREFIX_ . 'mithranagro_delivery_partner'] ?? [] as $p) {
                    if ((int) $p['id_delivery_partner'] === (int) $od['id_delivery_partner']) {
                        $dp = $p;
                        break;
                    }
                }
                $out[] = array_merge($od, [
                    'partner_name' => $dp['full_name'] ?? '',
                    'partner_phone' => $dp['phone'] ?? '',
                    'partner_vehicle' => $dp['vehicle_type'] ?? '',
                ]);
            }
            return $out;
        }

        // Partner pincode + serviceable pincode + zone join in DeliveryNetworkApi::deliveryGetPincodes
        if (strpos($trimmed, 'mithranagro_partner_pincode` pp') !== false) {
            preg_match('/pp\.`id_delivery_partner`\s*=\s*(\d+)/', $trimmed, $pm);
            $pid = (int) ($pm[1] ?? 0);
            $out = [];
            foreach ($this->tables[_DB_PREFIX_ . 'mithranagro_partner_pincode'] ?? [] as $pp) {
                if ((int) $pp['id_delivery_partner'] !== $pid || (int) $pp['active'] !== 1) {
                    continue;
                }
                $sp = null;
                foreach ($this->tables[_DB_PREFIX_ . 'mithranagro_serviceable_pincode'] ?? [] as $s) {
                    if ((string) $s['pincode'] === (string) $pp['pincode']) {
                        $sp = $s;
                        break;
                    }
                }
                $z = null;
                if ($sp !== null) {
                    foreach ($this->tables[_DB_PREFIX_ . 'mithranagro_delivery_zone'] ?? [] as $zr) {
                        if ((int) $zr['id_zone'] === (int) $sp['id_zone']) {
                            $z = $zr;
                            break;
                        }
                    }
                }
                $out[] = [
                    'pincode' => $pp['pincode'],
                    'area_name' => $sp['area_name'] ?? '',
                    'fresh_produce_eligible' => $sp['fresh_produce_eligible'] ?? 1,
                    'warehouse_eligible' => $sp['warehouse_eligible'] ?? 1,
                    'estimated_transit_hours' => $sp['estimated_transit_hours'] ?? 24,
                    'zone_name' => $z['name'] ?? '',
                    'is_coimbatore_hub' => $z['is_coimbatore_hub'] ?? 0,
                ];
            }
            return $out;
        }

        // Simple single-table SELECT
        if (preg_match('/^SELECT\s+(.*?)\s+FROM\s+`([^`]+)`(?:\s+WHERE\s+(.*?))?(?:\s+ORDER\s+BY\s+.*?)?(?:\s+LIMIT\s+\d+)?$/is', $trimmed, $m)) {
            $selectCols = trim($m[1]);
            $table = $m[2];
            $where = isset($m[3]) ? trim($m[3]) : '';
            if (!isset($this->schema[$table])) {
                throw new RuntimeException("SCHEMA ERROR: SELECT from non-existent table `{$table}`.");
            }
            if ($selectCols !== '*') {
                preg_match_all('/`([^`]+)`/', $selectCols, $colMatches);
                foreach ($colMatches[1] as $c) {
                    if (!isset($this->schema[$table]['columns'][$c])) {
                        throw new RuntimeException("SCHEMA ERROR: SELECT references non-existent column `{$c}` on `{$table}`.");
                    }
                }
            }
            $out = [];
            foreach ($this->tables[$table] ?? [] as $row) {
                if ($where === '' || $this->matchesSimpleWhere($row, $where)) {
                    $out[] = $row;
                }
            }
            return $out;
        }

        throw new RuntimeException('Unhandled Db::executeS SQL: ' . $trimmed);
    }
}

require_once __DIR__ . '/../prestashop-module/mithranagroapp/mithranagroapp.php';
require_once __DIR__ . '/../prestashop-module/mithranagroapp/upgrade/upgrade-1.5.0.php';
require_once __DIR__ . '/../prestashop-module/mithranagroapp/upgrade/upgrade-1.6.0.php';
require_once __DIR__ . '/../prestashop-module/mithranagroapp/classes/HeadlessCustomerApi.php';
require_once __DIR__ . '/../prestashop-module/mithranagroapp/classes/OperationalMarketplaceApi.php';

function assertTrue($cond, $msg)
{
    if (!$cond) {
        fwrite(STDERR, "FAIL: {$msg}\n");
        exit(1);
    }
}

function assertThrowsApiCode(callable $fn, $expectedCode, $expectedStatus, $msg)
{
    try {
        $fn();
    } catch (MithranAgroApiException $e) {
        assertTrue(
            $e->getApiCode() === $expectedCode && $e->getHttpStatus() === $expectedStatus,
            "{$msg} — expected ({$expectedCode}, {$expectedStatus}), got ({$e->getApiCode()}, {$e->getHttpStatus()})"
        );
        return;
    }
    assertTrue(false, "{$msg} — expected MithranAgroApiException({$expectedCode}, {$expectedStatus}) but none thrown");
}

function initFreshSchema(Db $db)
{
    $module = new Mithranagroapp();
    $ref = new ReflectionMethod($module, 'installTables');
    assertTrue($ref->invoke($module) === true, 'Fresh installTables() must succeed');
}

/* ===================================================================== */
/*  TEST 1: Fresh install vs. 1.4.0 -> 1.5.0 upgrade schema equivalence  */
/* ===================================================================== */
$freshDb = Db::reset();
initFreshSchema($freshDb);

$upgradeDb = Db::reset();
// Simulate pre-1.5.0 mithranagro_farm (missing id_vendor, approval_status, rejection_reason & id_vendor key)
// and pre-1.5.0 mithranagro_suborder (missing order_vendor_farm unique key)
$upgradeDb->execute("CREATE TABLE IF NOT EXISTS `ps_mithranagro_farm` (
    `id_farm` INT UNSIGNED NOT NULL AUTO_INCREMENT,
    `slug` VARCHAR(128) CHARACTER SET ascii NOT NULL,
    `name` VARCHAR(128) NOT NULL,
    `owner_name` VARCHAR(128) NOT NULL DEFAULT '',
    `location` VARCHAR(160) NOT NULL DEFAULT '',
    `short_description` VARCHAR(400) NOT NULL DEFAULT '',
    `story` TEXT NOT NULL,
    `logo_url` VARCHAR(500) NOT NULL DEFAULT '',
    `cover_url` VARCHAR(500) NOT NULL DEFAULT '',
    `contact_email` VARCHAR(255) NOT NULL DEFAULT '',
    `contact_phone` VARCHAR(32) NOT NULL DEFAULT '',
    `show_contact` TINYINT(1) NOT NULL DEFAULT 0,
    `is_verified` TINYINT(1) NOT NULL DEFAULT 0,
    `verification_note` VARCHAR(255) NOT NULL DEFAULT '',
    `active` TINYINT(1) NOT NULL DEFAULT 0,
    `position` INT UNSIGNED NOT NULL DEFAULT 0,
    `date_add` DATETIME NOT NULL,
    `date_upd` DATETIME NOT NULL,
    PRIMARY KEY (`id_farm`),
    UNIQUE KEY `slug` (`slug`),
    KEY `active_position` (`active`, `position`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");
$upgradeDb->execute("CREATE TABLE IF NOT EXISTS `ps_mithranagro_suborder` (
    `id_suborder` INT UNSIGNED NOT NULL AUTO_INCREMENT,
    `id_order` INT UNSIGNED NOT NULL,
    `id_vendor` INT UNSIGNED NOT NULL DEFAULT 0,
    `id_farm` INT UNSIGNED NOT NULL DEFAULT 0,
    `farm_name` VARCHAR(160) NOT NULL DEFAULT '',
    `status` VARCHAR(32) CHARACTER SET ascii NOT NULL DEFAULT 'placed',
    `subtotal` DECIMAL(20, 2) NOT NULL DEFAULT 0.00,
    `discount` DECIMAL(20, 2) NOT NULL DEFAULT 0.00,
    `total` DECIMAL(20, 2) NOT NULL DEFAULT 0.00,
    `tracking_json` LONGTEXT NULL,
    `date_add` DATETIME NOT NULL,
    `date_upd` DATETIME NOT NULL,
    PRIMARY KEY (`id_suborder`),
    KEY `id_order` (`id_order`),
    KEY `id_vendor` (`id_vendor`),
    KEY `id_farm` (`id_farm`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");
assertTrue(upgrade_module_1_5_0(new Mithranagroapp()) === true, 'upgrade_module_1_5_0() must succeed on clean 1.4.0 DB');
assertTrue(upgrade_module_1_6_0(new Mithranagroapp()) === true, 'upgrade_module_1_6_0() must succeed on 1.5.0 DB');
// Re-running must be idempotent
assertTrue(upgrade_module_1_5_0(new Mithranagroapp()) === true, 'upgrade_module_1_5_0() must be idempotent on re-run');
assertTrue(upgrade_module_1_6_0(new Mithranagroapp()) === true, 'upgrade_module_1_6_0() must be idempotent on re-run');

foreach (['ps_mithranagro_farm', 'ps_mithranagro_suborder', 'ps_mithranagro_ops_session', 'ps_mithranagro_delivery_partner'] as $tbl) {
    $freshCols = array_keys($freshDb->schema[$tbl]['columns']);
    $upgCols = array_keys($upgradeDb->schema[$tbl]['columns']);
    sort($freshCols);
    sort($upgCols);
    assertTrue($freshCols === $upgCols, "Fresh vs upgrade columns must match on {$tbl}");
}
assertTrue(isset($upgradeDb->schema['ps_mithranagro_farm']['keys']['id_vendor']), 'id_vendor index added on mithranagro_farm');
assertTrue(isset($upgradeDb->schema['ps_mithranagro_suborder']['uniques']['order_vendor_farm']), 'order_vendor_farm unique key added');
echo "PASS [1/9]: Fresh-install and 1.4.0->1.5.0 upgrade schemas are equivalent and idempotent\n";

/* ===================================================================== */
/*  TEST 2: Migration halts safely on duplicate sub-orders               */
/* ===================================================================== */
$dupDb = Db::reset();
PrestaShopLogger::reset();
$dupDb->execute("CREATE TABLE IF NOT EXISTS `ps_mithranagro_suborder` (
    `id_suborder` INT UNSIGNED NOT NULL AUTO_INCREMENT,
    `id_order` INT UNSIGNED NOT NULL,
    `id_vendor` INT UNSIGNED NOT NULL DEFAULT 0,
    `id_farm` INT UNSIGNED NOT NULL DEFAULT 0,
    `farm_name` VARCHAR(160) NOT NULL DEFAULT '',
    `status` VARCHAR(32) CHARACTER SET ascii NOT NULL DEFAULT 'placed',
    `subtotal` DECIMAL(20, 2) NOT NULL DEFAULT 0.00,
    `discount` DECIMAL(20, 2) NOT NULL DEFAULT 0.00,
    `total` DECIMAL(20, 2) NOT NULL DEFAULT 0.00,
    `tracking_json` LONGTEXT NULL,
    `date_add` DATETIME NOT NULL,
    `date_upd` DATETIME NOT NULL,
    PRIMARY KEY (`id_suborder`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");
$dupDb->insert('mithranagro_suborder', [
    'id_order' => 77, 'id_vendor' => 1, 'id_farm' => 2, 'farm_name' => 'Green Valley',
    'status' => 'placed', 'subtotal' => 100, 'discount' => 0, 'total' => 100, 'date_add' => '2026-11-26 10:00:00', 'date_upd' => '2026-11-26 10:00:00',
]);
$dupDb->insert('mithranagro_suborder', [
    'id_order' => 77, 'id_vendor' => 1, 'id_farm' => 2, 'farm_name' => 'Green Valley',
    'status' => 'placed', 'subtotal' => 100, 'discount' => 0, 'total' => 100, 'date_add' => '2026-11-26 10:01:00', 'date_upd' => '2026-11-26 10:01:00',
]);
assertTrue(upgrade_module_1_5_0(new Mithranagroapp()) === false, 'Migration must return false when duplicate sub-orders exist');
assertTrue(count($dupDb->tables['ps_mithranagro_suborder']) === 2, 'Migration must NOT delete or merge duplicate sub-orders');
assertTrue(!empty(PrestaShopLogger::$logs) && strpos(PrestaShopLogger::$logs[0]['message'], 'id_order=77') !== false, 'Duplicate details must be logged');
echo "PASS [2/9]: Migration detects duplicate sub-orders, logs conflict, preserves rows, and returns false\n";

/* ===================================================================== */
/*  TEST 3 & 4: Transactional sub-order creation, rollback, & retrieval  */
/* ===================================================================== */
$db = Db::reset();
initFreshSchema($db);
PrestaShopLogger::reset();

$now = date('Y-m-d H:i:s');
$db->insert('mithranagro_vendor', [
    'id_customer' => 0, 'business_name' => 'Green Valley Organics', 'slug' => 'green-valley',
    'email' => 'vendor1@agro.test', 'phone' => '9876543210', 'status' => 'approved', 'date_add' => $now, 'date_upd' => $now,
]);
$db->insert('mithranagro_vendor', [
    'id_customer' => 0, 'business_name' => 'Sunrise Harvests', 'slug' => 'sunrise-harvests',
    'email' => 'vendor2@agro.test', 'phone' => '9876543211', 'status' => 'approved', 'date_add' => $now, 'date_upd' => $now,
]);
$db->insert('mithranagro_farm', [
    'id_vendor' => 1, 'slug' => 'green-valley-farm', 'name' => 'Green Valley Farm', 'owner_name' => 'Green Valley Organics',
    'location' => 'Coimbatore', 'short_description' => 'Fresh organic', 'story' => 'Organic farm', 'active' => 1,
    'approval_status' => 'approved', 'date_add' => $now, 'date_upd' => $now,
]);
$db->insert('mithranagro_farm', [
    'id_vendor' => 2, 'slug' => 'sunrise-farm', 'name' => 'Sunrise Farm', 'owner_name' => 'Sunrise Harvests',
    'location' => 'Madurai', 'short_description' => 'Natural', 'story' => 'Family farm', 'active' => 1,
    'approval_status' => 'approved', 'date_add' => $now, 'date_upd' => $now,
]);
$db->insert('mithranagro_farm_listing', [
    'id_product' => 101, 'id_vendor' => 1, 'id_farm' => 1, 'selling_price' => 120.0, 'mrp' => 150.0,
    'approved_discount_percent' => 5.0, 'stock_quantity' => 20, 'fulfillment_category' => 'fresh_produce', 'approval_status' => 'approved', 'active' => 1, 'date_add' => $now, 'date_upd' => $now,
]);
$db->insert('mithranagro_farm_listing', [
    'id_product' => 102, 'id_vendor' => 2, 'id_farm' => 2, 'selling_price' => 80.0, 'mrp' => 95.0,
    'approved_discount_percent' => 0.0, 'stock_quantity' => 15, 'fulfillment_category' => 'fresh_produce', 'approval_status' => 'approved', 'active' => 1, 'date_add' => $now, 'date_upd' => $now,
]);

$fakeOrder = new class {
    public $id = 5001;
    public $reference = 'AGRO5001';
    public $total_discounts_tax_incl = 20.0;
    public function getProducts()
    {
        return [
            ['product_id' => 101, 'product_quantity' => 2, 'unit_price_tax_incl' => 120.0, 'total_price_tax_incl' => 240.0, 'product_name' => 'Organic Tomatoes'],
            ['product_id' => 102, 'product_quantity' => 1, 'unit_price_tax_incl' => 80.0, 'total_price_tax_incl' => 80.0, 'product_name' => 'Farm Mangoes'],
        ];
    }
};

$customerApi = new HeadlessCustomerApi(new Mithranagroapp(), null);
$recMethod = new ReflectionMethod($customerApi, 'recordOrderSubOrdersTransactionally');
$payMethod = new ReflectionMethod($customerApi, 'orderSubOrdersPayload');

// Test rollback on failure first (order 5002)
$failOrder = new class {
    public $id = 5002;
    public $reference = 'AGRO5002';
    public $total_discounts_tax_incl = 0.0;
    public function getProducts()
    {
        return [['product_id' => 101, 'product_quantity' => 3, 'unit_price_tax_incl' => 120.0, 'total_price_tax_incl' => 360.0, 'product_name' => 'Organic Tomatoes']];
    }
};
$db->failNextInsertTable = 'mithranagro_suborder_item';
$recMethod->invoke($customerApi, $failOrder, [['productId' => 101, 'farmListingId' => 1]]);
assertTrue(count($db->tables['ps_mithranagro_suborder']) === 0, 'Rollback must leave 0 sub-orders');
assertTrue((int) $db->tables['ps_mithranagro_farm_listing'][0]['stock_quantity'] === 20, 'Rollback must restore listing stock to 20');
assertTrue(count(PrestaShopLogger::$logs) === 1, 'Rollback must log sanitized error');

// Now run successful multi-farm sub-order creation
$recMethod->invoke($customerApi, $fakeOrder, [
    ['productId' => 101, 'farmListingId' => 1],
    ['productId' => 102, 'farmListingId' => 2],
]);
assertTrue(count($db->tables['ps_mithranagro_suborder']) === 2, 'Must create 2 farm sub-orders');
assertTrue(count($db->tables['ps_mithranagro_suborder_item']) === 2, 'Must create 2 sub-order items with id_order and mrp');
assertTrue((int) $db->tables['ps_mithranagro_suborder_item'][0]['id_order'] === 5001, 'Sub-order item id_order populated');
assertTrue((float) $db->tables['ps_mithranagro_suborder_item'][0]['mrp'] === 150.0, 'Sub-order item mrp populated');
assertTrue((int) $db->tables['ps_mithranagro_farm_listing'][0]['stock_quantity'] === 18, 'Listing 1 stock decremented 20 -> 18');
assertTrue((int) $db->tables['ps_mithranagro_farm_listing'][1]['stock_quantity'] === 14, 'Listing 2 stock decremented 15 -> 14');

// Duplicate retry prevention
$recMethod->invoke($customerApi, $fakeOrder, [['productId' => 101, 'farmListingId' => 1]]);
assertTrue(count($db->tables['ps_mithranagro_suborder']) === 2, 'Duplicate call must not create duplicate sub-orders');
assertTrue((int) $db->tables['ps_mithranagro_farm_listing'][0]['stock_quantity'] === 18, 'Duplicate call must not double-decrement stock');

// Retrieval via orderSubOrdersPayload (validates v.business_name and all columns!)
$subPayload = $payMethod->invoke($customerApi, 5001, 'AGRO5001');
assertTrue(count($subPayload) === 2, 'orderSubOrdersPayload returns 2 sub-orders');
assertTrue($subPayload[0]['vendorName'] === 'Green Valley Organics', 'vendorName resolved from v.business_name');
assertTrue($subPayload[0]['reference'] === 'AGRO5001-S1', 'Derived sub-order reference matches parent order');
assertTrue($subPayload[0]['trackingNote'] === 'Order placed and awaiting farm confirmation.', 'Tracking note decoded from tracking_json');
echo "PASS [3-4/9]: Transactional sub-order creation, stock decrement, rollback+logging, dedup, and orderSubOrdersPayload verified\n";

/* ===================================================================== */
/*  TEST 5: Login rate limiting & password-change session invalidation   */
/* ===================================================================== */
$opsApi = new OperationalMarketplaceApi();
$adminPass = 'AdminStrong#2026';
$vendor1Pass = 'VendorOne#2026';
$vendor2Pass = 'VendorTwo#2026';

$db->insert('mithranagro_ops_user', [
    'role' => 'super_admin', 'id_customer' => 0, 'id_vendor' => 0, 'id_delivery_partner' => 0,
    'email' => 'admin@agro.test', 'password_hash' => password_hash($adminPass, PASSWORD_DEFAULT),
    'full_name' => 'Super Admin', 'phone' => '9000000001', 'active' => 1, 'date_add' => $now, 'date_upd' => $now,
]);
$db->insert('mithranagro_ops_user', [
    'role' => 'vendor', 'id_customer' => 0, 'id_vendor' => 1, 'id_delivery_partner' => 0,
    'email' => 'vendor1@agro.test', 'password_hash' => password_hash($vendor1Pass, PASSWORD_DEFAULT),
    'full_name' => 'Vendor One', 'phone' => '9876543210', 'active' => 1, 'date_add' => $now, 'date_upd' => $now,
]);
$db->insert('mithranagro_ops_user', [
    'role' => 'vendor', 'id_customer' => 0, 'id_vendor' => 2, 'id_delivery_partner' => 0,
    'email' => 'vendor2@agro.test', 'password_hash' => password_hash($vendor2Pass, PASSWORD_DEFAULT),
    'full_name' => 'Vendor Two', 'phone' => '9876543211', 'active' => 1, 'date_add' => $now, 'date_upd' => $now,
]);

$_SERVER['REMOTE_ADDR'] = '127.0.0.1';
for ($i = 0; $i < 5; $i++) {
    assertThrowsApiCode(
        function () use ($opsApi) {
            $opsApi->handle('ops:login', ['email' => 'ghost@agro.test', 'password' => 'wrong', 'role' => 'vendor']);
        },
        'invalid_credentials',
        401,
        'Failed login attempt ' . ($i + 1) . ' returns 401 without leaking account existence'
    );
}
assertThrowsApiCode(
    function () use ($opsApi) {
        $opsApi->handle('ops:login', ['email' => 'ghost@agro.test', 'password' => 'wrong', 'role' => 'vendor']);
    },
    'rate_limited',
    429,
    '6th login attempt triggers 429 rate_limited'
);

$adminLogin = $opsApi->handle('ops:login', ['email' => 'admin@agro.test', 'password' => $adminPass, 'role' => 'super_admin']);
$adminToken = $adminLogin['token'];
$_SERVER['HTTP_AUTHORIZATION'] = 'Bearer ' . $adminToken;
$sess = $opsApi->handle('ops:session', []);
assertTrue($sess['user']['role'] === 'super_admin', 'Admin session valid before password change');

// Password change invalidates existing session immediately
$db->update('mithranagro_ops_user', ['password_hash' => password_hash('NewAdmin#2026', PASSWORD_DEFAULT)], '`id_ops_user` = 1');
assertThrowsApiCode(
    function () use ($opsApi) { $opsApi->handle('ops:session', []); },
    'unauthorized',
    401,
    'Existing session must be invalidated after password change'
);
// Re-login with new password
$adminLogin2 = $opsApi->handle('ops:login', ['email' => 'admin@agro.test', 'password' => 'NewAdmin#2026', 'role' => 'super_admin']);
$adminToken = $adminLogin2['token'];
$_SERVER['HTTP_AUTHORIZATION'] = 'Bearer ' . $adminToken;
echo "PASS [5/9]: Login rate limiting (429) and password-change session invalidation (401) verified\n";

/* ===================================================================== */
/*  TEST 6: Super Admin decision field (no collision with action)        */
/* ===================================================================== */
$decVendor = $opsApi->handle('ops:admin:vendors:decide', [
    'action' => 'ops:admin:vendors:decide',
    'vendorId' => 1,
    'decision' => 'approve',
]);
assertTrue($decVendor['success'] === true && $decVendor['status'] === 'approved', 'ops:admin:vendors:decide uses decision field cleanly');
$decFarm = $opsApi->handle('ops:admin:farms:decide', [
    'action' => 'ops:admin:farms:decide',
    'farmId' => 1,
    'decision' => 'approve',
]);
assertTrue($decFarm['success'] === true && $decFarm['status'] === 'approved', 'ops:admin:farms:decide uses decision field cleanly');
assertTrue(count($db->tables['ps_mithranagro_approval_audit']) === 2, 'Approval decisions logged in mithranagro_approval_audit');
echo "PASS [6/9]: Super Admin decision field has no collision with dispatch action and writes audit trail\n";

/* ===================================================================== */
/*  TEST 7: Delivery Partner registration, approval, provisioning & lock */
/* ===================================================================== */
$reg = $opsApi->handle('ops:delivery:register', [
    'fullName' => 'Ravi Kumar',
    'email' => 'ravi.delivery@agro.test',
    'phone' => '9876501234',
    'vehicleType' => 'E-Bike',
    'serviceZone' => 'Coimbatore North',
]);
$partnerId = (int) $reg['deliveryPartnerId'];
assertTrue($reg['status'] === 'pending', 'New delivery partner starts pending (not auto-activated)');
assertThrowsApiCode(
    function () use ($opsApi) {
        $opsApi->handle('ops:login', ['email' => 'ravi.delivery@agro.test', 'password' => 'Delivery#2026', 'role' => 'delivery']);
    },
    'invalid_credentials',
    401,
    'Pending delivery partner cannot login before Super Admin approval'
);

// Super Admin approves -> provisions ops_user with role=delivery linked to id_delivery_partner
$_SERVER['HTTP_AUTHORIZATION'] = 'Bearer ' . $adminToken;
$approved = $opsApi->handle('ops:admin:delivery-partners:decide', [
    'action' => 'ops:admin:delivery-partners:decide',
    'deliveryPartnerId' => $partnerId,
    'decision' => 'approve',
    'password' => 'Delivery#2026',
]);
assertTrue($approved['status'] === 'approved' && (int) $approved['opsUserId'] > 0, 'Approval provisions delivery ops_user');
$opsCountAfterFirst = count($db->tables['ps_mithranagro_ops_user']);
// Re-approving must NOT provision a duplicate ops_user
$opsApi->handle('ops:admin:delivery-partners:decide', [
    'action' => 'ops:admin:delivery-partners:decide',
    'deliveryPartnerId' => $partnerId,
    'decision' => 'approve',
]);
assertTrue(count($db->tables['ps_mithranagro_ops_user']) === $opsCountAfterFirst, 'Re-approval must not provision duplicate ops_user');

// Approved partner can log in
$delivLogin = $opsApi->handle('ops:login', ['email' => 'ravi.delivery@agro.test', 'password' => 'Delivery#2026', 'role' => 'delivery']);
$delivToken = $delivLogin['token'];
assertTrue($delivLogin['user']['deliveryPartnerId'] === (string) $partnerId, 'Delivery ops_user linked to exact id_delivery_partner');

// Super Admin assigns sub-order 1 to Ravi
$_SERVER['HTTP_AUTHORIZATION'] = 'Bearer ' . $adminToken;
$assign = $opsApi->handle('ops:admin:delivery:assign', ['subOrderId' => 1, 'deliveryPartnerId' => $partnerId, 'pickupNote' => 'Gate 2']);
assertTrue($assign['success'] === true, 'Super Admin assigns delivery partner');

// Suspending revokes partner's existing sessions immediately
$opsApi->handle('ops:admin:delivery-partners:decide', [
    'action' => 'ops:admin:delivery-partners:decide',
    'deliveryPartnerId' => $partnerId,
    'decision' => 'suspend',
    'reason' => 'Inactive vehicle docs',
]);
$_SERVER['HTTP_AUTHORIZATION'] = 'Bearer ' . $delivToken;
assertThrowsApiCode(
    function () use ($opsApi) { $opsApi->handle('ops:delivery:jobs:list', []); },
    'unauthorized',
    401,
    'Suspended delivery partner session is immediately revoked'
);
echo "PASS [7/9]: Delivery partner approval provisions linked account once, and suspension revokes access\n";

/* ===================================================================== */
/*  TEST 8: Pending discount workflow (submit -> reject -> approve)      */
/* ===================================================================== */
$v1Login = $opsApi->handle('ops:login', ['email' => 'vendor1@agro.test', 'password' => $vendor1Pass, 'role' => 'vendor']);
$v1Token = $v1Login['token'];
$_SERVER['HTTP_AUTHORIZATION'] = 'Bearer ' . $v1Token;

// Invalid discount (> 90%) rejected
assertThrowsApiCode(
    function () use ($opsApi) {
        $opsApi->handle('ops:vendor:listings:save', ['productId' => 101, 'farmId' => 1, 'discountPercent' => 95]);
    },
    'invalid_input',
    400,
    'Discount > 90% must be rejected'
);

// Valid 15% discount stays pending; live approved_discount_percent remains 5.0
$discSub = $opsApi->handle('ops:vendor:listings:save', ['productId' => 101, 'farmId' => 1, 'discountPercent' => 15]);
assertTrue($discSub['status'] === 'pending_discount_approval', 'Submitted discount enters pending_discount_approval');
assertTrue((float) $db->tables['ps_mithranagro_farm_listing'][0]['approved_discount_percent'] === 5.0, 'Live discount unchanged while pending');
assertTrue((float) $db->tables['ps_mithranagro_farm_listing'][0]['pending_discount_percent'] === 15.0, 'Pending discount stored');

// Super Admin rejects -> live discount stays 5.0, selling_price stays 120.0, stock stays 18
$_SERVER['HTTP_AUTHORIZATION'] = 'Bearer ' . $adminToken;
$opsApi->handle('ops:admin:approvals:decide', [
    'action' => 'ops:admin:approvals:decide',
    'listingId' => 1,
    'decision' => 'reject',
    'reason' => 'Margin too low',
]);
assertTrue((float) $db->tables['ps_mithranagro_farm_listing'][0]['approved_discount_percent'] === 5.0, 'Rejected discount preserves previous approved discount');
assertTrue($db->tables['ps_mithranagro_farm_listing'][0]['pending_discount_percent'] === null, 'Pending discount cleared on reject');
assertTrue((float) $db->tables['ps_mithranagro_farm_listing'][0]['selling_price'] === 120.0, 'Selling price preserved on reject');

// Seller submits 12% -> Super Admin approves -> live approved_discount_percent becomes 12.0
$_SERVER['HTTP_AUTHORIZATION'] = 'Bearer ' . $v1Token;
$opsApi->handle('ops:vendor:listings:save', ['productId' => 101, 'farmId' => 1, 'discountPercent' => 12]);
$_SERVER['HTTP_AUTHORIZATION'] = 'Bearer ' . $adminToken;
$opsApi->handle('ops:admin:approvals:decide', [
    'action' => 'ops:admin:approvals:decide',
    'listingId' => 1,
    'decision' => 'approve',
]);
assertTrue((float) $db->tables['ps_mithranagro_farm_listing'][0]['approved_discount_percent'] === 12.0, 'Approved discount becomes active (12.0%)');
assertTrue($db->tables['ps_mithranagro_farm_listing'][0]['pending_discount_percent'] === null, 'Pending discount cleared on approve');
echo "PASS [8/9]: Pending discount validation, rejection preservation, and approval activation verified\n";

/* ===================================================================== */
/*  TEST 9: Vendor & Delivery Partner strict isolation                   */
/* ===================================================================== */
$v2Login = $opsApi->handle('ops:login', ['email' => 'vendor2@agro.test', 'password' => $vendor2Pass, 'role' => 'vendor']);
$_SERVER['HTTP_AUTHORIZATION'] = 'Bearer ' . $v2Login['token'];
assertThrowsApiCode(
    function () use ($opsApi) {
        $opsApi->handle('ops:vendor:farms:save', ['farmId' => 1, 'name' => 'Hijacked Farm', 'location' => 'X']);
    },
    'forbidden',
    403,
    'Vendor 2 cannot edit Vendor 1 farm'
);
assertThrowsApiCode(
    function () use ($opsApi) {
        $opsApi->handle('ops:vendor:inventory:update', ['listingId' => 1, 'stockQuantity' => 999]);
    },
    'forbidden',
    403,
    'Vendor 2 cannot update Vendor 1 inventory'
);
assertThrowsApiCode(
    function () use ($opsApi) {
        $opsApi->handle('ops:vendor:suborders:get', ['subOrderId' => 1]);
    },
    'forbidden',
    403,
    'Vendor 2 cannot view Vendor 1 sub-order'
);
assertThrowsApiCode(
    function () use ($opsApi) {
        $opsApi->handle('ops:admin:vendors:decide', ['vendorId' => 1, 'decision' => 'suspend']);
    },
    'forbidden',
    403,
    'Vendor cannot call Super Admin approval endpoints'
);

// Delivery Partner B cannot update Delivery Partner A's assignment
$regB = $opsApi->handle('ops:delivery:register', [
    'fullName' => 'Suresh Delivery',
    'email' => 'suresh.delivery@agro.test',
    'phone' => '9876509999',
    'vehicleType' => 'Van',
    'serviceZone' => 'Madurai',
]);
$partnerBId = (int) $regB['deliveryPartnerId'];
$_SERVER['HTTP_AUTHORIZATION'] = 'Bearer ' . $adminToken;
$opsApi->handle('ops:admin:delivery-partners:decide', [
    'deliveryPartnerId' => $partnerBId,
    'decision' => 'approve',
    'password' => 'PartnerB#2026',
]);
$delivBLogin = $opsApi->handle('ops:login', ['email' => 'suresh.delivery@agro.test', 'password' => 'PartnerB#2026', 'role' => 'delivery']);
$_SERVER['HTTP_AUTHORIZATION'] = 'Bearer ' . $delivBLogin['token'];
assertThrowsApiCode(
    function () use ($opsApi, $assign) {
        $opsApi->handle('ops:delivery:jobs:update-status', [
            'assignmentId' => (int) $assign['assignmentId'],
            'status' => 'delivered',
            'note' => 'Hijack attempt',
        ]);
    },
    'forbidden',
    403,
    'Delivery Partner B cannot update Delivery Partner A assignment'
);
echo "PASS [9/9]: Strict vendor, delivery partner, and Super Admin role isolation verified\n";

/* ===================================================================== */
/*  TEST 10-15 (v1.6.0): Unified Pincode Delivery Network & Warehouse    */
/* ===================================================================== */
// Test 10: upgrade_module_1_6_0() idempotency & Coimbatore Central Hub seeding
assertTrue(upgrade_module_1_6_0(new Mithranagroapp()) === true, 'upgrade_module_1_6_0() must succeed');
assertTrue(upgrade_module_1_6_0(new Mithranagroapp()) === true, 'upgrade_module_1_6_0() must be idempotent');
assertTrue(count($db->tables['ps_mithranagro_delivery_zone']) >= 1, 'Coimbatore Central Hub zone seeded');

// Test 11: Super Admin creates Madurai intercity zone + pincodes & maps partners
$_SERVER['HTTP_AUTHORIZATION'] = 'Bearer ' . $adminToken;
$mduZone = $opsApi->handle('ops:admin:zones:save', [
    'code' => 'MDU-Z1',
    'name' => 'Madurai Central',
    'city' => 'Madurai',
    'district' => 'Madurai',
    'isCoimbatoreHub' => false,
]);
$mduZoneId = (int) $mduZone['zoneId'];
$opsApi->handle('ops:admin:pincodes:save', [
    'pincode' => '625001',
    'zoneId' => $mduZoneId,
    'areaName' => 'Madurai Town',
    'freshProduceEligible' => true,
    'warehouseEligible' => true,
    'estimatedTransitHours' => 30,
]);
$opsApi->handle('ops:admin:pincodes:save', [
    'pincode' => '641001',
    'zoneId' => 1,
    'areaName' => 'Coimbatore Town',
    'freshProduceEligible' => true,
    'warehouseEligible' => true,
    'estimatedTransitHours' => 4,
]);
// Map Partner B to Madurai 625001 ONLY (not 641001)
$opsApi->handle('ops:admin:partners:pincodes:save', [
    'deliveryPartnerId' => $partnerBId,
    'pincodes' => ['625001'],
]);
// Add a warehouse listing (product 201) for Vendor 1
$db->insert('mithranagro_farm_listing', [
    'id_product' => 201, 'id_vendor' => 1, 'id_farm' => 1, 'selling_price' => 450.0, 'mrp' => 500.0,
    'approved_discount_percent' => 0.0, 'stock_quantity' => 10, 'fulfillment_category' => 'warehouse',
    'approval_status' => 'approved', 'active' => 1, 'date_add' => $now, 'date_upd' => $now,
]);

// Test 12: Mixed Parent Order (#6001 for Madurai 625001) splits into Fresh (24h) + Coimbatore Warehouse batches
$mixedOrder = new class {
    public $id = 6001;
    public $reference = 'AGRO6001';
    public $delivery_pincode = '625001';
    public $date_add = '2026-11-26 10:00:00';
    public $total_discounts_tax_incl = 0.0;
    public function getProducts()
    {
        return [
            ['product_id' => 101, 'product_quantity' => 2, 'unit_price_tax_incl' => 120.0, 'total_price_tax_incl' => 240.0, 'product_name' => 'Organic Tomatoes'],
            ['product_id' => 201, 'product_quantity' => 1, 'unit_price_tax_incl' => 450.0, 'total_price_tax_incl' => 450.0, 'product_name' => 'Cold-Pressed Groundnut Oil'],
        ];
    }
};
$recMethod->invoke($customerApi, $mixedOrder, [
    ['productId' => 101, 'farmListingId' => 1],
    ['productId' => 201, 'farmListingId' => 3],
]);
$batches6001 = array_values(array_filter($db->tables['ps_mithranagro_delivery_batch'], function ($b) { return (int) $b['id_order'] === 6001; }));
assertTrue(count($batches6001) === 2, 'Mixed order #6001 must create 2 separate delivery batches (Fresh + Warehouse)');
$freshBatch = $batches6001[0]['category'] === 'fresh_produce' ? $batches6001[0] : $batches6001[1];
$whBatch = $batches6001[0]['category'] === 'warehouse' ? $batches6001[0] : $batches6001[1];
assertTrue($freshBatch['sla_deadline_at'] === '2026-11-27 10:00:00', 'Fresh produce 24h SLA calculated strictly server-side');
assertTrue($whBatch['sla_deadline_at'] === null, 'Warehouse batch must not promise an arbitrary delivery date');

// Assisted assignment picks Partner B (authorized for 625001)
$assigned6001 = $opsApi->handle('ops:admin:orders:assign-delivery', ['orderId' => 6001, 'mode' => 'assisted']);
assertTrue((int) $assigned6001['deliveryPartnerId'] === $partnerBId, 'Assisted assignment selects authorized Madurai partner');

// Unauthorized pincode assignment rejected (re-approve Partner A for 641001 only, then try assigning to 625001)
$opsApi->handle('ops:admin:delivery-partners:decide', ['deliveryPartnerId' => $partnerId, 'decision' => 'approve']);
$opsApi->handle('ops:admin:partners:pincodes:save', ['deliveryPartnerId' => $partnerId, 'pincodes' => ['641001']]);
assertThrowsApiCode(
    function () use ($opsApi, $partnerId) {
        $opsApi->handle('ops:admin:orders:assign-delivery', ['orderId' => 6001, 'mode' => 'manual', 'deliveryPartnerId' => $partnerId]);
    },
    'pincode_not_authorized',
    403,
    'Partner mapped only to 641001 cannot be assigned to 625001 order'
);

// Test 13: Integrity Rule #4 (Seller Handover Gate) & independent Fresh batch completion
$freshBatchItems = array_values(array_filter($db->tables['ps_mithranagro_batch_item'], function ($bi) use ($freshBatch) {
    return (int) $bi['id_batch'] === (int) $freshBatch['id_batch'];
}));
$freshItemId = (int) $freshBatchItems[0]['id_batch_item'];
$freshSubOrderId = (int) $freshBatchItems[0]['id_suborder'];

$_SERVER['HTTP_AUTHORIZATION'] = 'Bearer ' . $delivBLogin['token'];
assertThrowsApiCode(
    function () use ($opsApi, $freshItemId) {
        $opsApi->handle('ops:delivery:collection:confirm', ['batchItemId' => $freshItemId]);
    },
    'precondition_failed',
    409,
    'Partner cannot mark item collected before seller handover (Integrity Rule #4)'
);

// Seller confirms handover
$_SERVER['HTTP_AUTHORIZATION'] = 'Bearer ' . $v1Token;
$ho = $opsApi->handle('ops:vendor:handover:confirm', ['subOrderId' => $freshSubOrderId]);
assertTrue($ho['collectionStatus'] === 'seller_handed_over', 'Seller handover confirmed');

// Partner B collects and delivers Fresh Produce batch independently while Warehouse batch is still awaiting packing
$_SERVER['HTTP_AUTHORIZATION'] = 'Bearer ' . $delivBLogin['token'];
$col = $opsApi->handle('ops:delivery:collection:confirm', ['batchItemId' => $freshItemId]);
assertTrue($col['batchStatus'] === 'ready_for_delivery', 'Fresh batch becomes ready_for_delivery after all items collected');
$freshDone = $opsApi->handle('ops:delivery:batch:complete', [
    'batchId' => (int) $freshBatch['id_batch'],
    'status' => 'delivered',
    'proofNote' => 'Handed to customer at gate',
]);
assertTrue($freshDone['parentDeliveryStatus'] === 'partially_delivered', 'Parent order moves to partially_delivered when 1 of 2 batches completes');

// Test 14: Integrity Rule #5 (Warehouse products cannot be received/delivered before destination arrival)
assertThrowsApiCode(
    function () use ($opsApi, $whBatch) {
        $opsApi->handle('ops:delivery:warehouse:receive', ['batchId' => (int) $whBatch['id_batch']]);
    },
    'precondition_failed',
    409,
    'Partner cannot receive Madurai warehouse batch before destination arrival (Integrity Rule #5)'
);
assertThrowsApiCode(
    function () use ($opsApi, $whBatch) {
        $opsApi->handle('ops:delivery:batch:complete', ['batchId' => (int) $whBatch['id_batch'], 'status' => 'delivered']);
    },
    'precondition_failed',
    409,
    'Partner cannot deliver warehouse batch before destination arrival'
);

// Super Admin dispatches from Coimbatore -> arrives in Madurai
$whDispatches = array_values(array_filter($db->tables['ps_mithranagro_warehouse_dispatch'], function ($d) use ($whBatch) {
    return (int) $d['id_batch'] === (int) $whBatch['id_batch'];
}));
$dispatchId = (int) $whDispatches[0]['id_dispatch'];
$_SERVER['HTTP_AUTHORIZATION'] = 'Bearer ' . $adminToken;
$opsApi->handle('ops:admin:warehouse:update', ['dispatchId' => $dispatchId, 'status' => 'packed']);
$opsApi->handle('ops:admin:warehouse:update', [
    'dispatchId' => $dispatchId,
    'status' => 'dispatched_from_coimbatore',
    'transportCarrier' => 'TN Agro Express',
    'transportReference' => 'CBE-MDU-9981',
]);
$opsApi->handle('ops:admin:warehouse:update', ['dispatchId' => $dispatchId, 'status' => 'arrived_at_destination']);

// Same assigned partner (Partner B) receives and delivers Warehouse batch -> parent order becomes delivered!
$_SERVER['HTTP_AUTHORIZATION'] = 'Bearer ' . $delivBLogin['token'];
$whRec = $opsApi->handle('ops:delivery:warehouse:receive', ['batchId' => (int) $whBatch['id_batch']]);
assertTrue($whRec['status'] === 'ready_for_delivery', 'Warehouse batch ready_for_delivery after arrival & partner handover');
$whDone = $opsApi->handle('ops:delivery:batch:complete', [
    'batchId' => (int) $whBatch['id_batch'],
    'status' => 'delivered',
    'proofNote' => 'Delivered sealed carton',
]);
assertTrue($whDone['parentDeliveryStatus'] === 'delivered', 'Parent order moves to delivered once all batches complete');

// Verify Customer App orderDeliveryBatchesPayload & orderDeliveryAssignmentPayload
$assignPayMethod = new ReflectionMethod($customerApi, 'orderDeliveryAssignmentPayload');
$batchPayMethod = new ReflectionMethod($customerApi, 'orderDeliveryBatchesPayload');
$custAssign = $assignPayMethod->invoke($customerApi, 6001);
$custBatches = $batchPayMethod->invoke($customerApi, 6001);
assertTrue($custAssign['status'] === 'delivered' && $custAssign['deliveryPartnerId'] === (string) $partnerBId, 'Customer App sees unified parent delivery assignment');
assertTrue(count($custBatches) === 2, 'Customer App sees both Fresh and Coimbatore Warehouse batches');

// Test 15: Integrity Rule #7 (Partner A cannot access Partner B's parent order #6001)
$delivALogin = $opsApi->handle('ops:login', ['email' => 'ravi.delivery@agro.test', 'password' => 'Delivery#2026', 'role' => 'delivery']);
$_SERVER['HTTP_AUTHORIZATION'] = 'Bearer ' . $delivALogin['token'];
assertThrowsApiCode(
    function () use ($opsApi) {
        $opsApi->handle('ops:delivery:orders:get', ['orderId' => 6001]);
    },
    'forbidden',
    403,
    'Unauthorized delivery partner cannot access another partner parent order (Integrity Rule #7)'
);
echo "PASS [10-15/20]: Unified pincode delivery, 24h Fresh + Coimbatore Warehouse batches, Rules #1-#10 verified\n";

/* ===================================================================== */
/*  TEST 16-20 (Phase 4.2.3): Classification, Reconciliation, Reassign,  */
/*  Availability/Capacity, Idempotent Retry, & Cross-Vendor Handover     */
/* ===================================================================== */
// Test 16: Fulfilment classification enforcement
$_SERVER['HTTP_AUTHORIZATION'] = 'Bearer ' . $v1Token;
assertThrowsApiCode(
    function () use ($opsApi) {
        $opsApi->handle('ops:vendor:listings:save', ['productId' => 301, 'farmId' => 1, 'sellingPrice' => 90, 'stockQuantity' => 5]);
    },
    'invalid_input',
    400,
    'New listing missing fulfillmentCategory must be rejected (400)'
);
assertThrowsApiCode(
    function () use ($opsApi) {
        $opsApi->handle('ops:vendor:listings:save', ['productId' => 301, 'farmId' => 1, 'sellingPrice' => 90, 'stockQuantity' => 5, 'fulfillmentCategory' => 'unknown_type']);
    },
    'invalid_input',
    400,
    'New listing with invalid fulfillmentCategory must be rejected (400)'
);
$newLst = $opsApi->handle('ops:vendor:listings:save', [
    'productId' => 301, 'farmId' => 1, 'sellingPrice' => 90, 'stockQuantity' => 5, 'fulfillmentCategory' => 'fresh_produce',
]);
$_SERVER['HTTP_AUTHORIZATION'] = 'Bearer ' . $adminToken;
$opsApi->handle('ops:admin:approvals:decide', [
    'listingId' => (int) $newLst['listingId'],
    'decision' => 'approve',
    'fulfillmentCategory' => 'warehouse',
]);
$updated301 = array_values(array_filter($db->tables['ps_mithranagro_farm_listing'], function ($r) use ($newLst) {
    return (int) $r['id_listing'] === (int) $newLst['listingId'];
}));
assertTrue($updated301[0]['fulfillment_category'] === 'warehouse', 'Super Admin can correct fulfillmentCategory on approval');

// Test 16b: Legacy unclassified listing ('') and invalid listing ('bad_cat') are NEVER silently classified as fresh_produce or warehouse
$db->insert('mithranagro_farm_listing', [
    'id_product' => 302, 'id_vendor' => 1, 'id_farm' => 1, 'selling_price' => 110.0, 'mrp' => 120.0,
    'approved_discount_percent' => 0.0, 'stock_quantity' => 8, 'fulfillment_category' => '', 'approval_status' => 'approved', 'active' => 1, 'date_add' => $now, 'date_upd' => $now,
]);
$legacyListingId = (int) $db->Insert_ID();
$db->insert('mithranagro_farm_listing', [
    'id_product' => 303, 'id_vendor' => 1, 'id_farm' => 1, 'selling_price' => 130.0, 'mrp' => 140.0,
    'approved_discount_percent' => 0.0, 'stock_quantity' => 8, 'fulfillment_category' => 'legacy_invalid', 'approval_status' => 'approved', 'active' => 1, 'date_add' => $now, 'date_upd' => $now,
]);
$invalidListingId = (int) $db->Insert_ID();

$assertClassMethod = new ReflectionMethod($customerApi, 'assertCheckoutFulfillmentClassified');
assertThrowsApiCode(
    function () use ($assertClassMethod, $customerApi, $legacyListingId) {
        $assertClassMethod->invoke($customerApi, [['productId' => 302, 'farmListingId' => $legacyListingId]]);
    },
    'unclassified_fulfillment_category',
    409,
    'Legacy unclassified listing must be rejected for checkout eligibility (409)'
);
assertThrowsApiCode(
    function () use ($assertClassMethod, $customerApi, $invalidListingId) {
        $assertClassMethod->invoke($customerApi, [['productId' => 303, 'farmListingId' => $invalidListingId]]);
    },
    'unclassified_fulfillment_category',
    409,
    'Invalid fulfillment_category listing must be rejected for checkout eligibility (409)'
);
$legacyOrder = new class {
    public $id = 6099;
    public $reference = 'AGRO6099';
    public $delivery_pincode = '625001';
    public $date_add = '2026-11-26 12:00:00';
    public $total_discounts_tax_incl = 0.0;
    public function getProducts()
    {
        return [['product_id' => 302, 'product_quantity' => 1, 'unit_price_tax_incl' => 110.0, 'total_price_tax_incl' => 110.0, 'product_name' => 'Legacy Item']];
    }
};
assertThrowsApiCode(
    function () use ($recMethod, $customerApi, $legacyOrder, $legacyListingId) {
        $recMethod->invoke($customerApi, $legacyOrder, [['productId' => 302, 'farmListingId' => $legacyListingId]]);
    },
    'unclassified_fulfillment_category',
    409,
    'Unclassified listing must NOT be silently classified as fresh_produce or warehouse during order split'
);
// Super Admin cannot approve an unclassified listing without explicitly setting fulfillmentCategory
assertThrowsApiCode(
    function () use ($opsApi, $legacyListingId) {
        $opsApi->handle('ops:admin:approvals:decide', ['listingId' => $legacyListingId, 'decision' => 'approve']);
    },
    'invalid_input',
    400,
    'Super Admin must explicitly classify an unclassified listing before approving'
);
// Once Super Admin classifies it explicitly as warehouse, checkout eligibility succeeds
$opsApi->handle('ops:admin:approvals:decide', [
    'listingId' => $legacyListingId,
    'decision' => 'approve',
    'fulfillmentCategory' => 'warehouse',
]);
$assertClassMethod->invoke($customerApi, [['productId' => 302, 'farmListingId' => $legacyListingId]]);

// Test 17: Batch & quantity reconciliation for order #6001
$subQtySum = 0;
foreach ($db->tables['ps_mithranagro_suborder_item'] as $si) {
    if ((int) $si['id_order'] === 6001) {
        $subQtySum += (int) $si['quantity'];
    }
}
$batchQtySum = 0;
foreach ($db->tables['ps_mithranagro_batch_item'] as $bi) {
    if ((int) $bi['id_order'] === 6001) {
        $batchQtySum += (int) $bi['quantity'];
    }
}
assertTrue($subQtySum === 3 && $batchQtySum === 3, 'Batch item quantities must exactly reconcile with suborder and parent order quantities (3 === 3)');

// Test 18: Authorized reassignment + audit history + access switch
$opsApi->handle('ops:admin:partners:pincodes:save', ['deliveryPartnerId' => $partnerId, 'pincodes' => ['641001', '625001']]);
$reassigned = $opsApi->handle('ops:admin:orders:assign-delivery', [
    'orderId' => 6001,
    'mode' => 'manual',
    'deliveryPartnerId' => $partnerId,
    'reason' => 'Vehicle breakdown',
]);
assertTrue($reassigned['reassigned'] === true, 'Reassignment returns reassigned=true');
$reassignLogs = array_values(array_filter($db->tables['ps_mithranagro_delivery_history'], function ($h) {
    return (int) $h['id_order'] === 6001 && (string) $h['event_type'] === 'reassigned';
}));
assertTrue(count($reassignLogs) === 1, 'Reassignment recorded in mithranagro_delivery_history');
$_SERVER['HTTP_AUTHORIZATION'] = 'Bearer ' . $delivBLogin['token'];
assertThrowsApiCode(
    function () use ($opsApi) { $opsApi->handle('ops:delivery:orders:get', ['orderId' => 6001]); },
    'forbidden',
    403,
    'Previous partner loses access immediately after reassignment'
);

// Test 19: Idempotent collection retry + partner availability offline skips assisted allocation
$_SERVER['HTTP_AUTHORIZATION'] = 'Bearer ' . $delivALogin['token'];
$idem = $opsApi->handle('ops:delivery:collection:confirm', ['batchItemId' => $freshItemId]);
assertTrue(!empty($idem['idempotent']), 'Retrying collection confirmation on already-collected item is idempotent');
$opsApi->handle('ops:delivery:availability:update', ['availabilityStatus' => 'offline']);
$_SERVER['HTTP_AUTHORIZATION'] = 'Bearer ' . $delivBLogin['token'];
$opsApi->handle('ops:delivery:availability:update', ['availabilityStatus' => 'offline']);
$order6002 = new class {
    public $id = 6002;
    public $reference = 'AGRO6002';
    public $delivery_pincode = '625001';
    public $date_add = '2026-11-26 11:00:00';
    public $total_discounts_tax_incl = 0.0;
    public function getProducts()
    {
        return [['product_id' => 101, 'product_quantity' => 1, 'unit_price_tax_incl' => 120.0, 'total_price_tax_incl' => 120.0, 'product_name' => 'Organic Tomatoes']];
    }
};
$recMethod->invoke($customerApi, $order6002, [['productId' => 101, 'farmListingId' => 1]]);
$_SERVER['HTTP_AUTHORIZATION'] = 'Bearer ' . $adminToken;
assertThrowsApiCode(
    function () use ($opsApi) { $opsApi->handle('ops:admin:orders:assign-delivery', ['orderId' => 6002, 'mode' => 'assisted']); },
    'no_eligible_partner',
    409,
    'Assisted assignment returns 409 when all pincode partners are offline'
);

// Test 20: Cross-vendor handover isolation & vendor cannot assign delivery
$_SERVER['HTTP_AUTHORIZATION'] = 'Bearer ' . $v2Login['token'];
assertThrowsApiCode(
    function () use ($opsApi, $freshSubOrderId) {
        $opsApi->handle('ops:vendor:handover:confirm', ['subOrderId' => $freshSubOrderId]);
    },
    'forbidden',
    403,
    'Vendor 2 cannot confirm handover for Vendor 1 suborder'
);
assertThrowsApiCode(
    function () use ($opsApi) {
        $opsApi->handle('ops:admin:orders:assign-delivery', ['orderId' => 6002, 'mode' => 'assisted']);
    },
    'forbidden',
    403,
    'Vendor cannot call parent-order delivery assignment'
);
echo "PASS [16-20/20]: Fulfilment classification, quantity reconciliation, reassignment, offline capacity, idempotency, & cross-vendor isolation verified\n";
echo "\nALL 20 PHP RUNTIME & SCHEMA VERIFICATION TESTS PASSED.\n";
