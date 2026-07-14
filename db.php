<?php
/**
 * Database & Cache Management for AyuCoin Explorer
 * Handles MariaDB PDO connection, schema initialization, and custom Redis client
 */

declare(strict_types=1);

require_once __DIR__ . '/config.php';

class Database {
    private static ?PDO $pdo = null;

    /**
     * Get Database connection instance (Singleton)
     */
    public static function getConnection(): PDO {
        if (self::$pdo === null) {
            try {
                $dsn = 'mysql:host=' . DB_HOST . ';port=' . DB_PORT . ';dbname=' . DB_NAME . ';charset=utf8mb4';
                self::$pdo = new PDO($dsn, DB_USER, DB_PASS);
                self::$pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
                self::$pdo->setAttribute(PDO::ATTR_DEFAULT_FETCH_MODE, PDO::FETCH_ASSOC);
                
                // Check if schema is initialized
                $stmt = self::$pdo->query("SHOW TABLES LIKE 'price'");
                if ($stmt->rowCount() === 0) {
                    self::initializeSchema();
                }
            } catch (PDOException $e) {
                // Prevent details leak to user
                if (DEBUG_MODE) {
                    throw new RuntimeException("Database Connection Error: " . $e->getMessage());
                } else {
                    error_log("DB Connection Failure: " . $e->getMessage());
                    die("Database connection failed. Please try again later.");
                }
            }
        }
        return self::$pdo;
    }

    /**
     * Create tables if they do not exist (MariaDB Schema)
     */
    private static function initializeSchema(): void {
        $db = self::$pdo;
        if (!$db) return;

        // Blocks Table
        $db->exec("CREATE TABLE IF NOT EXISTS blocks (
            height INT PRIMARY KEY,
            hash VARCHAR(64) UNIQUE NOT NULL,
            time INT NOT NULL,
            difficulty DOUBLE NOT NULL,
            tx_count INT NOT NULL,
            size INT NOT NULL
        )");

        // Transactions Table
        $db->exec("CREATE TABLE IF NOT EXISTS transactions (
            txid VARCHAR(64) PRIMARY KEY,
            blockhash VARCHAR(64) NOT NULL,
            blockheight INT NOT NULL,
            time INT NOT NULL,
            total_out DOUBLE NOT NULL,
            fee DOUBLE NOT NULL,
            INDEX idx_tx_blockheight (blockheight),
            INDEX idx_tx_blockhash (blockhash)
        )");

        // Inputs (VIN)
        $db->exec("CREATE TABLE IF NOT EXISTS vin (
            id INT AUTO_INCREMENT PRIMARY KEY,
            txid VARCHAR(64) NOT NULL,
            coinbase TEXT,
            prev_txid VARCHAR(64),
            prev_vout INT,
            INDEX idx_vin_txid (txid)
        )");

        // Outputs (VOUT)
        $db->exec("CREATE TABLE IF NOT EXISTS vout (
            txid VARCHAR(64) NOT NULL,
            n INT NOT NULL,
            value DOUBLE NOT NULL,
            address VARCHAR(64),
            spent_txid VARCHAR(64),
            PRIMARY KEY (txid, n),
            INDEX idx_vout_txid (txid),
            INDEX idx_vout_address (address)
        )");

        // Address Statistics/Balances
        $db->exec("CREATE TABLE IF NOT EXISTS addresses (
            address VARCHAR(64) PRIMARY KEY,
            balance DOUBLE NOT NULL DEFAULT 0.0,
            received DOUBLE NOT NULL DEFAULT 0.0,
            sent DOUBLE NOT NULL DEFAULT 0.0
        )");

        // Settings / State Metadata
        $db->exec("CREATE TABLE IF NOT EXISTS settings (
            `key` VARCHAR(64) PRIMARY KEY,
            `value` TEXT NOT NULL
        )");

        // Price Table (Daily record)
        $db->exec("CREATE TABLE IF NOT EXISTS price (
            `date` DATE PRIMARY KEY,
            `time` TIME NOT NULL,
            `webuy` DOUBLE NOT NULL,
            `wesell` DOUBLE NOT NULL,
            `backing_amount` DOUBLE NOT NULL,
            `supply` DOUBLE NOT NULL,
            `btc_price_myr` DOUBLE NOT NULL,
            `updated_at` DATETIME NOT NULL
        )");

        // Insert initial sync state
        $stmt = $db->prepare("INSERT IGNORE INTO settings (`key`, `value`) VALUES ('sync_height', '-1')");
        $stmt->execute();
    }
}

/**
 * Lightweight, zero-dependency RESP protocol client for Redis
 */
class RedisClient {
    private $socket = null;
    private string $host;
    private int $port;
    private ?string $password;
    private float $timeout;

    public function __construct(string $host, int $port, ?string $password = null, float $timeout = REDIS_TIMEOUT) {
        $this->host = $host;
        $this->port = $port;
        $this->password = $password;
        $this->timeout = $timeout;
    }

    private function connect(): bool {
        if ($this->socket !== null) {
            return true;
        }
        
        // Suppress errors and handle connection issues gracefully
        $this->socket = @fsockopen($this->host, $this->port, $errno, $errstr, $this->timeout);
        if (!$this->socket) {
            error_log("Redis connection failed to {$this->host}:{$this->port} - {$errstr} ({$errno})");
            return false;
        }

        stream_set_timeout($this->socket, (int)$this->timeout, (int)(($this->timeout - (int)$this->timeout) * 1000000));

        if (!empty($this->password)) {
            try {
                $response = $this->execute(['AUTH', $this->password]);
                if ($response !== 'OK' && $response !== '+OK') {
                    error_log("Redis auth failed");
                    $this->close();
                    return false;
                }
            } catch (Exception $e) {
                error_log("Redis auth exception: " . $e->getMessage());
                $this->close();
                return false;
            }
        }
        return true;
    }

    public function close(): void {
        if ($this->socket !== null) {
            @fclose($this->socket);
            $this->socket = null;
        }
    }

    public function execute(array $args) {
        if (!REDIS_ENABLED) {
            return null;
        }

        if (!$this->connect()) {
            return null;
        }

        $cmd = '*' . count($args) . "\r\n";
        foreach ($args as $arg) {
            $cmd .= '$' . strlen((string)$arg) . "\r\n" . $arg . "\r\n";
        }

        $written = @fwrite($this->socket, $cmd);
        if ($written === false) {
            error_log("Redis write failed, reconnecting...");
            $this->close();
            if (!$this->connect()) return null;
            @fwrite($this->socket, $cmd);
        }

        try {
            return $this->readResponse();
        } catch (Exception $e) {
            error_log("Redis read error: " . $e->getMessage());
            return null;
        }
    }

    private function readResponse() {
        $line = @fgets($this->socket);
        if ($line === false || $line === '') {
            throw new RuntimeException("Empty response from Redis server");
        }
        
        $type = $line[0];
        $value = substr($line, 1, -2);
        
        switch ($type) {
            case '+': // Simple string
                return $value;
            case ':': // Integer
                return (int)$value;
            case '-': // Error
                throw new RuntimeException("Redis error response: " . $value);
            case '$': // Bulk string
                $size = (int)$value;
                if ($size === -1) {
                    return null;
                }
                $data = '';
                while (strlen($data) < $size) {
                    $chunk = @fread($this->socket, $size - strlen($data));
                    if ($chunk === false || $chunk === '') {
                        throw new RuntimeException("Connection broken while reading bulk string");
                    }
                    $data .= $chunk;
                }
                @fread($this->socket, 2); // Consume trailing \r\n
                return $data;
            case '*': // Multi-bulk (Array)
                $count = (int)$value;
                if ($count === -1) {
                    return null;
                }
                $results = [];
                for ($i = 0; $i < $count; $i++) {
                    $results[] = $this->readResponse();
                }
                return $results;
        }
        return null;
    }

    public function __destruct() {
        $this->close();
    }
}

/**
 * Singleton cache wrapper for Redis Client
 */
class RedisCache {
    private static ?RedisClient $client = null;

    public static function getClient(): ?RedisClient {
        if (!REDIS_ENABLED) {
            return null;
        }
        if (self::$client === null) {
            self::$client = new RedisClient(REDIS_HOST, REDIS_PORT, REDIS_PASS);
        }
        return self::$client;
    }

    public static function get(string $key): ?string {
        $client = self::getClient();
        if (!$client) return null;
        return $client->execute(['GET', $key]);
    }

    public static function set(string $key, string $value, int $ttl = 0): bool {
        $client = self::getClient();
        if (!$client) return false;
        if ($ttl > 0) {
            return (bool)$client->execute(['SET', $key, $value, 'EX', $ttl]);
        }
        return (bool)$client->execute(['SET', $key, $value]);
    }

    public static function del(string $key): bool {
        $client = self::getClient();
        if (!$client) return false;
        return (bool)$client->execute(['DEL', $key]);
    }
}
