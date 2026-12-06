<?php
// config.php - MySQL Database System (Production Multi-Tenant Edition)

class MysqlDB {
    private static $pdo = null;
    private $db;

    private static $dotEnvCache = null;

    private static function loadDotEnv() {
        if (self::$dotEnvCache !== null) return self::$dotEnvCache;
        self::$dotEnvCache = [];
        $envFile = __DIR__ . '/.env';
        if (file_exists($envFile)) {
            $lines = @file($envFile, FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES);
            if (is_array($lines)) {
                foreach ($lines as $line) {
                    $line = trim($line);
                    if ($line === '' || str_starts_with($line, '#') || strpos($line, '=') === false) continue;
                    [$k, $v] = explode('=', $line, 2);
                    $k = trim($k);
                    $v = trim($v);
                    if ((str_starts_with($v, '"') && str_ends_with($v, '"')) || (str_starts_with($v, "'") && str_ends_with($v, "'"))) {
                        $v = substr($v, 1, -1);
                    }
                    self::$dotEnvCache[$k] = $v;
                }
            }
        }
        return self::$dotEnvCache;
    }

    private static function getEnvVar($key, $default = null, $aliases = []) {
        $keys = array_merge([$key], $aliases);
        $dotEnv = self::loadDotEnv();
        foreach ($keys as $k) {
            $val = getenv($k);
            if ($val !== false && $val !== '') return trim($val);
            if (isset($_ENV[$k]) && $_ENV[$k] !== '') return trim((string)$_ENV[$k]);
            if (isset($_SERVER[$k]) && $_SERVER[$k] !== '') return trim((string)$_SERVER[$k]);
            if (isset($dotEnv[$k]) && $dotEnv[$k] !== '') return trim((string)$dotEnv[$k]);
        }
        return $default;
    }

    public function __construct() {
        if (self::$pdo === null) {
            $host   = self::getEnvVar('DB_HOST', 'localhost');
            $port   = self::getEnvVar('DB_PORT', '3306');
            $dbname = self::getEnvVar('DB_NAME', 'laundry_db', ['DB_DATABASE']);
            $user   = self::getEnvVar('DB_USER', 'root', ['DB_USERNAME']);
            $pass   = self::getEnvVar('DB_PASS', '', ['DB_PASSWORD']);

            $dsn = "mysql:host={$host};port={$port};dbname={$dbname};charset=utf8mb4";
            $options = [
                PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
                PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
                PDO::ATTR_EMULATE_PREPARES => false,
            ];

            // Aktifkan TLS/SSL otomatis untuk TiDB Cloud atau jika DB_SSL=true
            $useSsl = self::getEnvVar('DB_SSL', '');
            $isTiDb = stripos($host, 'tidbcloud.com') !== false || (string)$port === '4000';
            $usedCa = 'none';
            if ($useSsl === 'true' || $useSsl === '1' || $isTiDb) {
                $caCandidates = array_filter([
                    self::getEnvVar('DB_SSL_CA', ''),
                    __DIR__ . '/isrgrootx1.pem',
                    '/etc/ssl/certs/ca-certificates.crt',
                    '/etc/pki/tls/certs/ca-bundle.crt',
                    '/etc/ssl/cert.pem',
                    'C:/laragon/etc/ssl/cacert.pem',
                ]);
                foreach ($caCandidates as $caPath) {
                    if (file_exists($caPath)) {
                        $options[PDO::MYSQL_ATTR_SSL_CA] = $caPath;
                        $usedCa = $caPath;
                        break;
                    }
                }
                if (self::getEnvVar('DB_SSL_VERIFY', 'true') === 'false') {
                    $options[PDO::MYSQL_ATTR_SSL_VERIFY_SERVER_CERT] = false;
                }
            }

            try {
                self::$pdo = new PDO($dsn, $user, $pass, $options);
            } catch (PDOException $e) {
                $hasPrefix = strpos($user, '.') !== false ? 'yes' : 'no';
                $diag = sprintf(
                    ' [host=%s, port=%s, db=%s, user_len=%d, user_has_dot=%s, pass_len=%d, ssl_ca=%s]',
                    $host,
                    $port,
                    $dbname,
                    strlen($user),
                    $hasPrefix,
                    strlen($pass),
                    $usedCa
                );
                die("Koneksi Database Gagal: " . $e->getMessage() . $diag);
            }
        }
        $this->db = self::$pdo;
    }

    public function getConnection() {
        return $this->db;
    }

    /**
     * Membaca semua data dari tabel tertentu
     */
    public function read($table) {
        $allowed = ['users', 'orders', 'customers', 'services', 'parfums', 'transactions', 'settings', 'outlets', 'staff'];
        if (!in_array($table, $allowed)) return [];

        try {
            $stmt = $this->db->query("SELECT * FROM `{$table}`");
            $rows = $stmt->fetchAll();
            return array_map([$this, 'decodeJsonFields'], $rows);
        } catch (PDOException $e) {
            error_log("Database read error on table {$table}: " . $e->getMessage());
            return [];
        }
    }

    /**
     * Membaca data yang terfilter berdasarkan owner_id (Multi-Tenancy)
     */
    public function readFiltered($table) {
        $allowed = ['users', 'orders', 'customers', 'services', 'parfums', 'transactions', 'settings', 'outlets', 'staff'];
        if (!in_array($table, $allowed)) return [];

        $role = $_SESSION['role'] ?? 'staff';
        $owner_id = $_SESSION['owner_id'] ?? null;

        try {
            if ($role === 'superadmin') {
                $stmt = $this->db->query("SELECT * FROM `{$table}`");
                $rows = $stmt->fetchAll();
            } else {
                if ($table === 'users') {
                    $stmt = $this->db->prepare("SELECT * FROM `users` WHERE `owner_id` = :owner_id OR `id` = :owner_id");
                    $stmt->execute(['owner_id' => $owner_id]);
                } else {
                    $stmt = $this->db->prepare("SELECT * FROM `{$table}` WHERE `owner_id` = :owner_id");
                    $stmt->execute(['owner_id' => $owner_id]);
                }
                $rows = $stmt->fetchAll();
            }
            return array_map([$this, 'decodeJsonFields'], $rows);
        } catch (PDOException $e) {
            error_log("Database readFiltered error on table {$table}: " . $e->getMessage());
            return [];
        }
    }

    /**
     * Insert satu data baru ke tabel
     */
    public function insert($table, $newData) {
        $allowed = ['users', 'orders', 'customers', 'services', 'parfums', 'transactions', 'settings', 'outlets', 'staff'];
        if (!in_array($table, $allowed)) return false;

        if (!isset($newData["id"])) {
            $newData["id"] = (string)(time() . rand(1000, 9999));
        }

        $prepared = $this->prepareDataForDb($table, $newData);
        $columns = array_keys($prepared);
        $colSql = implode(', ', array_map(function($c) { return "`$c`"; }, $columns));
        $placeholders = implode(', ', array_map(function($c) { return ":$c"; }, $columns));

        $sql = "INSERT INTO `{$table}` ({$colSql}) VALUES ({$placeholders})";
        try {
            $stmt = $this->db->prepare($sql);
            $stmt->execute($prepared);
            return $newData['id'];
        } catch (PDOException $e) {
            error_log("Database insert error on table {$table}: " . $e->getMessage());
            return false;
        }
    }

    /**
     * Update data berdasarkan ID
     */
    public function update($table, $id, $updateData) {
        $allowed = ['users', 'orders', 'customers', 'services', 'parfums', 'transactions', 'settings', 'outlets', 'staff'];
        if (!in_array($table, $allowed)) return false;

        $prepared = $this->prepareDataForDb($table, $updateData);
        $setClauses = [];
        foreach ($prepared as $col => $val) {
            if ($col === 'id') continue;
            $setClauses[] = "`{$col}` = :{$col}";
        }

        if (empty($setClauses)) return true;

        $prepared['__target_id'] = $id;
        $sql = "UPDATE `{$table}` SET " . implode(', ', $setClauses) . " WHERE `id` = :__target_id";
        try {
            $stmt = $this->db->prepare($sql);
            return $stmt->execute($prepared);
        } catch (PDOException $e) {
            error_log("Database update error on table {$table}: " . $e->getMessage());
            return false;
        }
    }

    /**
     * Hapus data berdasarkan ID
     */
    public function delete($table, $id) {
        $allowed = ['users', 'orders', 'customers', 'services', 'parfums', 'transactions', 'settings', 'outlets', 'staff'];
        if (!in_array($table, $allowed)) return false;

        try {
            $stmt = $this->db->prepare("DELETE FROM `{$table}` WHERE `id` = :id");
            return $stmt->execute(['id' => $id]);
        } catch (PDOException $e) {
            error_log("Database delete error on table {$table}: " . $e->getMessage());
            return false;
        }
    }

    /**
     * Bulk write / sync untuk kompabilitas penuh dengan kode yang memakai $db->write($table, $data)
     */
    public function write($table, $data) {
        $allowed = ['users', 'orders', 'customers', 'services', 'parfums', 'transactions', 'settings', 'outlets', 'staff'];
        if (!in_array($table, $allowed)) return false;

        if (!is_array($data)) return false;

        $activeIds = [];
        foreach ($data as $row) {
            if (isset($row['id'])) {
                $activeIds[] = (string)$row['id'];
                $this->upsert($table, $row);
            }
        }

        $role = $_SESSION['role'] ?? 'staff';
        $owner_id = $_SESSION['owner_id'] ?? null;

        if (!empty($activeIds)) {
            $inClause = implode(',', array_fill(0, count($activeIds), '?'));
            if ($role === 'superadmin') {
                $stmt = $this->db->prepare("DELETE FROM `{$table}` WHERE `id` NOT IN ({$inClause})");
                $stmt->execute($activeIds);
            } else if ($owner_id) {
                $stmt = $this->db->prepare("DELETE FROM `{$table}` WHERE `owner_id` = ? AND `id` NOT IN ({$inClause})");
                $stmt->execute(array_merge([$owner_id], $activeIds));
            }
        } else {
            if ($role === 'superadmin') {
                $this->db->exec("DELETE FROM `{$table}`");
            } else if ($owner_id) {
                $stmt = $this->db->prepare("DELETE FROM `{$table}` WHERE `owner_id` = ?");
                $stmt->execute([$owner_id]);
            }
        }

        return true;
    }

    /**
     * Upsert (Insert or Update on Duplicate Key)
     */
    private function upsert($table, $row) {
        $prepared = $this->prepareDataForDb($table, $row);
        if (empty($prepared)) return false;

        $columns = array_keys($prepared);
        $colSql = implode(', ', array_map(function($c) { return "`$c`"; }, $columns));
        $placeholders = implode(', ', array_map(function($c) { return ":$c"; }, $columns));
        
        $updateParts = [];
        foreach ($columns as $c) {
            if ($c === 'id') continue;
            $updateParts[] = "`$c` = VALUES(`$c`)";
        }
        $updateSql = !empty($updateParts) ? "ON DUPLICATE KEY UPDATE " . implode(', ', $updateParts) : "ON DUPLICATE KEY UPDATE `id`=`id`";

        $sql = "INSERT INTO `{$table}` ({$colSql}) VALUES ({$placeholders}) {$updateSql}";
        try {
            $stmt = $this->db->prepare($sql);
            return $stmt->execute($prepared);
        } catch (PDOException $e) {
            error_log("Database upsert error on table {$table}: " . $e->getMessage());
            return false;
        }
    }

    /**
     * Helper: membersihkan dan menyesuaikan data sebelum disimpan ke MySQL
     */
    private function prepareDataForDb($table, $data) {
        $clean = [];
        
        static $tableColumnsCache = [];
        if (!isset($tableColumnsCache[$table])) {
            try {
                $stmt = $this->db->query("SHOW COLUMNS FROM `{$table}`");
                $cols = $stmt->fetchAll(PDO::FETCH_COLUMN);
                $tableColumnsCache[$table] = $cols;
            } catch (Exception $e) {
                $tableColumnsCache[$table] = array_keys($data);
            }
        }
        $validColumns = $tableColumnsCache[$table];

        foreach ($data as $key => $val) {
            if (!in_array($key, $validColumns)) continue;

            if (is_array($val) || is_object($val)) {
                $clean[$key] = json_encode($val);
            } else {
                $clean[$key] = $val;
            }
        }
        return $clean;
    }

    /**
     * Helper: mengembalikan field JSON string menjadi array saat dibaca
     */
    private function decodeJsonFields($row) {
        if (!is_array($row)) return $row;

        $jsonFields = ['services', 'items_detail'];
        foreach ($jsonFields as $field) {
            if (isset($row[$field]) && is_string($row[$field])) {
                $trimmed = trim($row[$field]);
                if (str_starts_with($trimmed, '[') || str_starts_with($trimmed, '{')) {
                    $decoded = json_decode($trimmed, true);
                    if ($decoded !== null) {
                        $row[$field] = $decoded;
                    }
                }
            }
        }
        return $row;
    }
}

// Feature flag: ubah ke true untuk mengaktifkan kembali fitur Printer Bluetooth & Cetak Nota
if (!defined('ENABLE_PRINTER_FEATURE')) {
    define('ENABLE_PRINTER_FEATURE', false);
}

// Alias untuk menjaga backward compatibility penuh
class JsonDB extends MysqlDB {}
class Database extends MysqlDB {}
?>