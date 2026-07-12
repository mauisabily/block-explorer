<?php
/**
 * Database Management for AyuCoin Explorer
 * Handles SQLite3 PDO connection and schema initialization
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
            $dbExists = file_exists(DB_PATH);
            try {
                self::$pdo = new PDO('sqlite:' . DB_PATH);
                self::$pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
                self::$pdo->setAttribute(PDO::ATTR_DEFAULT_FETCH_MODE, PDO::FETCH_ASSOC);
                
                // Enable foreign keys and WAL mode for SQLite performance
                self::$pdo->exec('PRAGMA foreign_keys = ON;');
                self::$pdo->exec('PRAGMA journal_mode = WAL;');
                
                if (!$dbExists) {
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
     * Create tables if they do not exist
     */
    private static function initializeSchema(): void {
        $db = self::$pdo;
        if (!$db) return;

        // Blocks Table
        $db->exec("CREATE TABLE IF NOT EXISTS blocks (
            height INTEGER PRIMARY KEY,
            hash TEXT UNIQUE NOT NULL,
            time INTEGER NOT NULL,
            difficulty REAL NOT NULL,
            tx_count INTEGER NOT NULL,
            size INTEGER NOT NULL
        )");

        // Transactions Table
        $db->exec("CREATE TABLE IF NOT EXISTS transactions (
            txid TEXT PRIMARY KEY,
            blockhash TEXT NOT NULL,
            blockheight INTEGER NOT NULL,
            time INTEGER NOT NULL,
            total_out REAL NOT NULL,
            fee REAL NOT NULL,
            FOREIGN KEY (blockheight) REFERENCES blocks(height) ON DELETE CASCADE
        )");

        // Inputs (VIN)
        $db->exec("CREATE TABLE IF NOT EXISTS vin (
            id INTEGER PRIMARY KEY AUTOINCREMENT,
            txid TEXT NOT NULL,
            coinbase TEXT,
            prev_txid TEXT,
            prev_vout INTEGER,
            FOREIGN KEY (txid) REFERENCES transactions(txid) ON DELETE CASCADE
        )");

        // Outputs (VOUT)
        $db->exec("CREATE TABLE IF NOT EXISTS vout (
            txid TEXT NOT NULL,
            n INTEGER NOT NULL,
            value REAL NOT NULL,
            address TEXT,
            spent_txid TEXT,
            PRIMARY KEY (txid, n),
            FOREIGN KEY (txid) REFERENCES transactions(txid) ON DELETE CASCADE
        )");

        // Address Statistics/Balances
        $db->exec("CREATE TABLE IF NOT EXISTS addresses (
            address TEXT PRIMARY KEY,
            balance REAL NOT NULL DEFAULT 0.0,
            received REAL NOT NULL DEFAULT 0.0,
            sent REAL NOT NULL DEFAULT 0.0
        )");

        // Settings / State Metadata
        $db->exec("CREATE TABLE IF NOT EXISTS settings (
            key TEXT PRIMARY KEY,
            value TEXT NOT NULL
        )");

        // Insert initial sync state
        $stmt = $db->prepare("INSERT OR IGNORE INTO settings (key, value) VALUES ('sync_height', '-1')");
        $stmt->execute();

        // Create indexes for search performance
        $db->exec("CREATE INDEX IF NOT EXISTS idx_blocks_hash ON blocks(hash)");
        $db->exec("CREATE INDEX IF NOT EXISTS idx_tx_blockhash ON transactions(blockhash)");
        $db->exec("CREATE INDEX IF NOT EXISTS idx_tx_blockheight ON transactions(blockheight)");
        $db->exec("CREATE INDEX IF NOT EXISTS idx_vin_txid ON vin(txid)");
        $db->exec("CREATE INDEX IF NOT EXISTS idx_vout_txid ON vout(txid)");
        $db->exec("CREATE INDEX IF NOT EXISTS idx_vout_address ON vout(address)");
    }
}
