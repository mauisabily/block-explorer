<?php
/**
 * CLI Price Synchronization Script for AyuCoin Explorer
 * Should be executed via cron job every hour.
 */

declare(strict_types=1);

// Prevent access via web browser for security
if (php_sapi_name() !== 'cli') {
    http_response_code(403);
    die("Forbidden: This script can only be run via CLI.");
}

require_once __DIR__ . '/config.php';
require_once __DIR__ . '/db.php';

function getBtcPriceMyr(): float {
    $defaultPrice = 295000.0;
    
    // 1. Coingecko
    $url = 'https://api.coingecko.com/api/v3/simple/price?ids=bitcoin&vs_currencies=myr';
    $ch = curl_init();
    curl_setopt($ch, CURLOPT_URL, $url);
    curl_setopt($ch, CURLOPT_RETURNTRANSFER, true);
    curl_setopt($ch, CURLOPT_TIMEOUT, 5);
    curl_setopt($ch, CURLOPT_USERAGENT, 'Mozilla/5.0 (Windows NT 10.0; Win64; x64)');
    $res = curl_exec($ch);
    
    if ($res) {
        $data = json_decode($res, true);
        if (isset($data['bitcoin']['myr'])) {
            return (float)$data['bitcoin']['myr'];
        }
    }
    
    // 2. Fallback to blockchain.info + exchange rate
    $url = 'https://blockchain.info/ticker';
    $ch = curl_init();
    curl_setopt($ch, CURLOPT_URL, $url);
    curl_setopt($ch, CURLOPT_RETURNTRANSFER, true);
    curl_setopt($ch, CURLOPT_TIMEOUT, 5);
    $res = curl_exec($ch);
    
    if ($res) {
        $data = json_decode($res, true);
        if (isset($data['USD']['last'])) {
            $usdPrice = (float)$data['USD']['last'];
            return $usdPrice * 4.72; // default exchange rate fallback
        }
    }
    
    return $defaultPrice;
}

try {
    $db = Database::getConnection();
    echo "Starting Price Sync...\n";

    // Get current supply by database query
    $stmtSupply = $db->query("
        SELECT SUM(vout.value) 
        FROM vout 
        INNER JOIN vin ON vout.txid = vin.txid 
        WHERE vin.coinbase IS NOT NULL
    ");
    $currentSupply = (float)($stmtSupply->fetchColumn() ?? 0.0);
    if ($currentSupply <= 0) {
        $currentSupply = 564917.83; // fallback if DB empty
    }

    $btcPriceMyr = getBtcPriceMyr();
    $backingBtc = 0.49;
    $maxSupply = 720000.0;

    $webuy = ($backingBtc / $maxSupply) * $btcPriceMyr;
    $wesell = ($backingBtc / $currentSupply) * $btcPriceMyr;

    $today = date('Y-m-d');
    $nowTime = date('H:i:s');
    $nowDatetime = date('Y-m-d H:i:s');

    $stmtPrice = $db->prepare("
        REPLACE INTO price (`date`, `time`, `webuy`, `wesell`, `backing_amount`, `supply`, `btc_price_myr`, `updated_at`) 
        VALUES (?, ?, ?, ?, ?, ?, ?, ?)
    ");
    $stmtPrice->execute([
        $today,
        $nowTime,
        $webuy,
        $wesell,
        $backingBtc,
        $currentSupply,
        $btcPriceMyr,
        $nowDatetime
    ]);

    echo "Price Sync Successful:\n";
    echo "Date/Time: $nowDatetime\n";
    echo "BTC Price: RM " . number_format($btcPriceMyr, 2) . "\n";
    echo "Supply   : " . number_format($currentSupply, 2) . " AYU\n";
    echo "webuy    : RM " . number_format($webuy, 4) . " (max supply)\n";
    echo "wesell   : RM " . number_format($wesell, 4) . " (current supply)\n";

} catch (Exception $e) {
    echo "Price Sync Error: " . $e->getMessage() . "\n";
    exit(1);
}
