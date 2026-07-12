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

// Database Settings
define('DB_PATH', __DIR__ . '/explorer.db');

// General Explorer Settings
define('COIN_NAME', 'AyuCoin');
define('COIN_SYMBOL', 'AYU');
define('EXPLORER_NAME', 'AyuCoin Explorer');
define('TOTAL_SUPPLY', 720000);

// Demo Mode: If true, uses mock database content when daemon is unreachable
define('DEMO_MODE', false); 

// Enable detailed error logging (errors will not be output directly to users in production)
define('DEBUG_MODE', true);
