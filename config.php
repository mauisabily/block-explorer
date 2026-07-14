<?php
/**
 * Configuration File for AyuCoin Blockchain Explorer
 */

// Strict typing for PHP 8.4
declare(strict_types=1);

// JSON-RPC Wallet Configuration (Provided by User)
define('RPC_USER', 'yourname');
define('RPC_PASS', 'MustLongPasswordWithNumber');
define('RPC_HOST', '192.168.1.211');
define('RPC_PORT', '32720');

// Database Settings (MariaDB)
define('DB_HOST', '127.0.0.1');
define('DB_PORT', 3306);
define('DB_USER', 'block_ayucoin');
define('DB_PASS', '3746b7a930c5a8');
define('DB_NAME', 'block_ayucoin');

// Redis Settings
define('REDIS_ENABLED', true);
define('REDIS_HOST', '127.0.0.1');
define('REDIS_PORT', 6379);
define('REDIS_PASS', '398d1fc8c9df7c80');
define('REDIS_TIMEOUT', 1.5);

// General Explorer Settings
define('COIN_NAME', 'AyuCoin');
define('COIN_SYMBOL', 'AYU');
define('EXPLORER_NAME', 'AyuCoin Explorer');
define('TOTAL_SUPPLY', 720000);

// Demo Mode: If true, uses mock database content when daemon is unreachable
define('DEMO_MODE', false); 

// Enable detailed error logging (errors will not be output directly to users in production)
define('DEBUG_MODE', true);
