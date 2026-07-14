<?php
/**
 * Frontend JSON API for AyuCoin Explorer
 */

declare(strict_types=1);

require_once __DIR__ . '/config.php';
require_once __DIR__ . '/db.php';
require_once __DIR__ . '/rpc.php';

// Only execute if requested as API directly or via routing controller
$isDirectApi = (basename($_SERVER['SCRIPT_FILENAME']) === 'api.php');
$isApiRoute = defined('API_EXECUTE');

if ($isDirectApi || $isApiRoute) {
    header('Content-Type: application/json');
    header('X-Content-Type-Options: nosniff');
    header('X-Frame-Options: SAMEORIGIN');
    header('Access-Control-Allow-Origin: *'); // For local development

    try {
        $db = Database::getConnection();
    } catch (Exception $e) {
        echo json_encode(['error' => 'Database connection failed'], JSON_THROW_ON_ERROR);
        exit;
    }

    // Determine action and parameters from GET or URL path
    $action = $_GET['action'] ?? '';
    
    // Override action using URL path (useful for URL rewrites like /api/stats)
    $requestUri = parse_url($_SERVER['REQUEST_URI'], PHP_URL_PATH);
    $path = trim($requestUri, '/');
    $parts = explode('/', $path);
    if (($parts[0] ?? '') === 'api' && isset($parts[1])) {
        $action = $parts[1];
        // Populate parameters based on action
        if ($action === 'block' && isset($parts[2])) {
            $_GET['hash_or_height'] = $parts[2];
        } elseif ($action === 'tx' && isset($parts[2])) {
            $_GET['txid'] = $parts[2];
        } elseif ($action === 'address' && isset($parts[2])) {
            $_GET['address'] = $parts[2];
        }
    }

    try {
        $response = match ($action) {
            'stats' => getStats($db),
            'blocks' => getBlocks($db),
            'block' => getBlockDetails($db),
            'tx' => getTransactionDetails($db),
            'address' => getAddressDetails($db),
            'richlist' => getRichlist($db),
            'chart' => getChartData($db),
            default => ['error' => 'Invalid action parameter']
        };
        echo json_encode($response, JSON_THROW_ON_ERROR | JSON_PRETTY_PRINT);
    } catch (Exception $e) {
        error_log("API Error: " . $e->getMessage());
        echo json_encode(['error' => 'An error occurred processing your request'], JSON_THROW_ON_ERROR);
    }
    exit;
}


/**
 * Fetch general statistics of the blockchain
 */
function getCacheVersion(): string {
    return RedisCache::get('ayu_cache_version') ?? '0';
}

function getStats(PDO $db): array {
    $version = getCacheVersion();
    $cacheKey = "ayu_stats_{$version}";
    $cached = RedisCache::get($cacheKey);
    if ($cached !== null) {
        $data = json_decode($cached, true);
        if (is_array($data)) {
            return $data;
        }
    }

    // Get latest block height
    $stmt = $db->query("SELECT MAX(height) FROM blocks");
    $height = (int)($stmt->fetchColumn() ?? 0);

    // Get block details for latest
    $latestBlock = ['difficulty' => 0.0, 'time' => time()];
    if ($height > 0) {
        $stmt = $db->prepare("SELECT difficulty, time FROM blocks WHERE height = ?");
        $stmt->execute([$height]);
        $res = $stmt->fetch();
        if ($res) {
            $latestBlock = $res;
        }
    }

    // Supply: Sum of all outputs created in coinbase transactions
    $stmtSupply = $db->query("
        SELECT SUM(value) FROM vout 
        WHERE txid IN (SELECT DISTINCT txid FROM vin WHERE coinbase IS NOT NULL)
    ");
    $supply = (float)($stmtSupply->fetchColumn() ?? 0.0);

    // Address count
    $stmtAddresses = $db->query("SELECT COUNT(*) FROM addresses");
    $addressCount = (int)$stmtAddresses->fetchColumn();

    // Tx count
    $stmtTx = $db->query("SELECT COUNT(*) FROM transactions");
    $txCount = (int)$stmtTx->fetchColumn();

    // File caching logic for RPC stats to prevent slow page loads when daemon is offline
    $cacheDir = __DIR__ . '/cache';
    if (!is_dir($cacheDir)) {
        @mkdir($cacheDir, 0755, true);
    }
    $cacheFile = $cacheDir . '/rpc_stats.json';
    
    // Default mock/fallback values
    $difficultyPow = 0.0;
    $difficultyPos = 0.0;
    $netstakeweight = 453925;
    $connections = 2;

    $useRpc = true;
    
    // Check if the JSON cache file is less than 10 minutes (600 seconds) old
    if (file_exists($cacheFile) && (time() - filemtime($cacheFile)) < 600) {
        $cacheData = json_decode((string)@file_get_contents($cacheFile), true);
        if (is_array($cacheData)) {
            $difficultyPow = (float)($cacheData['difficulty_pow'] ?? 0.0);
            $difficultyPos = (float)($cacheData['difficulty_pos'] ?? 0.0);
            $netstakeweight = (int)($cacheData['netstakeweight'] ?? 453925);
            $connections = (int)($cacheData['connections'] ?? 2);
            if (isset($cacheData['supply']) && (float)$cacheData['supply'] > 0) {
                $supply = (float)$cacheData['supply'];
            }
            $useRpc = false; // Skip RPC call!
        }
    }

    if ($useRpc && !DEMO_MODE) {
        try {
            $rpc = new AyuCoinRPC();
            
            // Get difficulties and moneysupply from getinfo
            $info = $rpc->call('getinfo');
            if (isset($info['difficulty'])) {
                if (is_array($info['difficulty'])) {
                    $difficultyPow = (float)($info['difficulty']['proof-of-work'] ?? 0.0);
                    $difficultyPos = (float)($info['difficulty']['proof-of-stake'] ?? 0.0);
                } else {
                    $difficultyPow = (float)$info['difficulty'];
                    $difficultyPos = (float)$info['difficulty'];
                }
            }
            if (isset($info['moneysupply'])) {
                $supply = (float)$info['moneysupply'];
            }
            if (isset($info['connections'])) {
                $connections = (int)$info['connections'];
            }

            // Get network stake weight from getstakinginfo
            $stakingInfo = $rpc->call('getstakinginfo');
            if (isset($stakingInfo['netstakeweight'])) {
                $netstakeweight = (int)$stakingInfo['netstakeweight'];
            }

            // Save to JSON cache file
            $cacheData = [
                'difficulty_pow' => $difficultyPow,
                'difficulty_pos' => $difficultyPos,
                'netstakeweight' => $netstakeweight,
                'connections' => $connections,
                'supply' => $supply,
                'updated_at' => time()
            ];
            @file_put_contents($cacheFile, json_encode($cacheData));
        } catch (Exception $e) {
            // RPC failed (daemon offline). Touch the cache file so we don't try again for 10 minutes.
            if (file_exists($cacheFile)) {
                @touch($cacheFile);
                // Load whatever was in the file previously
                $cacheData = json_decode((string)@file_get_contents($cacheFile), true);
                if (is_array($cacheData)) {
                    $difficultyPow = (float)($cacheData['difficulty_pow'] ?? $difficultyPow);
                    $difficultyPos = (float)($cacheData['difficulty_pos'] ?? $difficultyPos);
                    $netstakeweight = (int)($cacheData['netstakeweight'] ?? $netstakeweight);
                    $connections = (int)($cacheData['connections'] ?? $connections);
                    if (isset($cacheData['supply']) && (float)$cacheData['supply'] > 0) {
                        $supply = (float)$cacheData['supply'];
                    }
                }
            } else {
                // If the file doesn't exist, create it with fallback data and touch/save it
                $cacheData = [
                    'difficulty_pow' => $difficultyPow,
                    'difficulty_pos' => $difficultyPos,
                    'netstakeweight' => $netstakeweight,
                    'connections' => $connections,
                    'supply' => $supply,
                    'updated_at' => time()
                ];
                @file_put_contents($cacheFile, json_encode($cacheData));
            }
        }
    }

    if ($difficultyPow === 0.0 && $difficultyPos === 0.0) {
        $difficultyPow = (float)$latestBlock['difficulty'];
        $difficultyPos = (float)$latestBlock['difficulty'];
    }

    $stats = [
        'coin' => COIN_NAME,
        'symbol' => COIN_SYMBOL,
        'height' => $height,
        'difficulty' => $difficultyPos, // default fallback
        'difficulty_pow' => $difficultyPow,
        'difficulty_pos' => $difficultyPos,
        'netstakeweight' => $netstakeweight,
        'connections' => $connections,
        'supply' => $supply,
        'addresses' => $addressCount,
        'transactions' => $txCount,
        'last_updated' => (int)$latestBlock['time']
    ];

    RedisCache::set($cacheKey, json_encode($stats), 10);

    return $stats;
}

/**
 * Fetch list of recent blocks
 */
function getBlocks(PDO $db): array {
    $limit = min(50, max(1, (int)($_GET['limit'] ?? 10)));
    $offset = max(0, (int)($_GET['offset'] ?? 0));

    $stmt = $db->prepare("
        SELECT height, hash, time, difficulty, tx_count, size 
        FROM blocks 
        ORDER BY height DESC 
        LIMIT :limit OFFSET :offset
    ");
    $stmt->bindValue(':limit', $limit, PDO::PARAM_INT);
    $stmt->bindValue(':offset', $offset, PDO::PARAM_INT);
    $stmt->execute();
    return $stmt->fetchAll() ?: [];
}

/**
 * Fetch detailed block information along with transactions
 */
function getBlockDetails(PDO $db): array {
    $param = $_GET['hash_or_height'] ?? '';
    if ($param === '') {
        return ['error' => 'Missing block hash or height'];
    }

    if (is_numeric($param)) {
        $stmt = $db->prepare("SELECT * FROM blocks WHERE height = ?");
        $stmt->execute([(int)$param]);
    } else {
        $stmt = $db->prepare("SELECT * FROM blocks WHERE hash = ?");
        $stmt->execute([$param]);
    }

    $block = $stmt->fetch();
    if (!$block) {
        return ['error' => 'Block not found'];
    }

    // Fetch transactions in this block
    $stmtTx = $db->prepare("
        SELECT txid, time, total_out, fee 
        FROM transactions 
        WHERE blockhash = ? 
        ORDER BY total_out DESC
    ");
    $stmtTx->execute([$block['hash']]);
    $block['transactions'] = $stmtTx->fetchAll() ?: [];

    return $block;
}

/**
 * Fetch transaction details, inputs and outputs
 */
function getTransactionDetails(PDO $db): array {
    $txid = $_GET['txid'] ?? '';
    if ($txid === '') {
        return ['error' => 'Missing transaction ID (txid)'];
    }

    $stmt = $db->prepare("SELECT * FROM transactions WHERE txid = ?");
    $stmt->execute([$txid]);
    $tx = $stmt->fetch();
    if (!$tx) {
        return ['error' => 'Transaction not found'];
    }

    // Fetch Inputs (vin)
    $stmtVin = $db->prepare("
        SELECT vin.*, vout.value, vout.address 
        FROM vin 
        LEFT JOIN vout ON vin.prev_txid = vout.txid AND vin.prev_vout = vout.n 
        WHERE vin.txid = ?
    ");
    $stmtVin->execute([$txid]);
    $tx['inputs'] = $stmtVin->fetchAll() ?: [];

    // Fetch Outputs (vout)
    $stmtVout = $db->prepare("SELECT * FROM vout WHERE txid = ? ORDER BY n ASC");
    $stmtVout->execute([$txid]);
    $tx['outputs'] = $stmtVout->fetchAll() ?: [];

    return $tx;
}

/**
 * Fetch address details: balance and transaction history
 */
function getAddressDetails(PDO $db): array {
    $address = $_GET['address'] ?? '';
    if ($address === '') {
        return ['error' => 'Missing address parameter'];
    }

    // Validate address format (alphanumeric check to prevent injection/breakouts)
    if (!preg_match('/^[a-zA-Z0-9]{26,45}$/', $address)) {
        return ['error' => 'Invalid address format'];
    }

    $stmt = $db->prepare("SELECT * FROM addresses WHERE address = ?");
    $stmt->execute([$address]);
    $addrStats = $stmt->fetch();

    if (!$addrStats) {
        $addrStats = [
            'address' => $address,
            'balance' => 0.0,
            'received' => 0.0,
            'sent' => 0.0
        ];
    }

    $limit = min(50, max(1, (int)($_GET['limit'] ?? 20)));
    $offset = max(0, (int)($_GET['offset'] ?? 0));

    // Get list of txids involving this address (received or sent)
    $stmtTx = $db->prepare("
        SELECT DISTINCT t.txid, t.blockheight, t.time, t.total_out 
        FROM transactions t
        INNER JOIN (
            SELECT txid FROM vout WHERE address = :address
            UNION
            SELECT vin.txid FROM vin 
            INNER JOIN vout ON vin.prev_txid = vout.txid AND vin.prev_vout = vout.n 
            WHERE vout.address = :address
        ) u ON t.txid = u.txid
        ORDER BY t.time DESC
        LIMIT :limit OFFSET :offset
    ");
    $stmtTx->bindValue(':address', $address);
    $stmtTx->bindValue(':limit', $limit, PDO::PARAM_INT);
    $stmtTx->bindValue(':offset', $offset, PDO::PARAM_INT);
    $stmtTx->execute();
    
    $addrStats['transactions'] = $stmtTx->fetchAll() ?: [];

    return $addrStats;
}

/**
 * Fetch top richlist
 */
function getRichlist(PDO $db): array {
    $limit = min(100, max(1, (int)($_GET['limit'] ?? 50)));
    $offset = max(0, (int)($_GET['offset'] ?? 0));

    $version = getCacheVersion();
    $cacheKey = "ayu_richlist_{$limit}_{$offset}_{$version}";
    $cached = RedisCache::get($cacheKey);
    if ($cached !== null) {
        $data = json_decode($cached, true);
        if (is_array($data)) {
            return $data;
        }
    }

    $stmt = $db->prepare("
        SELECT address, balance, received, sent 
        FROM addresses 
        WHERE balance > 0 
        ORDER BY balance DESC 
        LIMIT :limit OFFSET :offset
    ");
    $stmt->bindValue(':limit', $limit, PDO::PARAM_INT);
    $stmt->bindValue(':offset', $offset, PDO::PARAM_INT);
    $stmt->execute();
    $result = $stmt->fetchAll() ?: [];

    RedisCache::set($cacheKey, json_encode($result), 60);

    return $result;
}

/**
 * Fetch historical chart data matching user rules
 */
function getChartData(PDO $db): array {
    $timeframe = $_GET['timeframe'] ?? '7D';
    if (!in_array($timeframe, ['1D', '7D', '30D', '1Y', 'ALL'])) {
        $timeframe = '7D';
    }

    $cacheKey = "ayu_chart_data_{$timeframe}";
    $cached = RedisCache::get($cacheKey);
    if ($cached !== null) {
        $decoded = json_decode($cached, true);
        if (is_array($decoded)) {
            return $decoded;
        }
    }

    // 1. Try to read from local price table first
    $dbPoints = [];
    try {
        if ($timeframe === '1D') {
            // Select up to 24 hourly points
            $stmt = $db->query("SELECT * FROM price ORDER BY `date` DESC, `time` DESC LIMIT 24");
            $dbPoints = $stmt->fetchAll() ?: [];
            // Sort chronologically (oldest to newest)
            usort($dbPoints, function($a, $b) {
                return strcmp($a['date'] . ' ' . $a['time'], $b['date'] . ' ' . $b['time']);
            });
        } elseif ($timeframe === '7D' || $timeframe === '30D') {
            $limit = ($timeframe === '7D') ? 7 : 30;
            // Select closest point to 5:00 PM (17:00:00 = 61200 seconds) for each day
            $stmt = $db->prepare("
                SELECT p1.* 
                FROM price p1
                INNER JOIN (
                    SELECT `date`, MIN(ABS(TIME_TO_SEC(`time`) - 61200)) as min_diff
                    FROM price
                    GROUP BY `date`
                ) p2 ON p1.`date` = p2.`date` AND ABS(TIME_TO_SEC(p1.`time`) - 61200) = p2.min_diff
                ORDER BY p1.`date` DESC
                LIMIT :limit
            ");
            $stmt->bindValue(':limit', $limit, PDO::PARAM_INT);
            $stmt->execute();
            $dbPoints = $stmt->fetchAll() ?: [];
            // Sort chronologically
            usort($dbPoints, function($a, $b) {
                return strcmp($a['date'], $b['date']);
            });
        } elseif ($timeframe === '1Y') {
            // Select closest point to 5:00 PM for each day up to 365 days
            $stmt = $db->query("
                SELECT p1.* 
                FROM price p1
                INNER JOIN (
                    SELECT `date`, MIN(ABS(TIME_TO_SEC(`time`) - 61200)) as min_diff
                    FROM price
                    GROUP BY `date`
                ) p2 ON p1.`date` = p2.`date` AND ABS(TIME_TO_SEC(p1.`time`) - 61200) = p2.min_diff
                ORDER BY p1.`date` DESC
                LIMIT 365
            ");
            $dbPoints = $stmt->fetchAll() ?: [];
            usort($dbPoints, function($a, $b) {
                return strcmp($a['date'], $b['date']);
            });
        } else { // ALL
            $stmt = $db->query("
                SELECT p1.* 
                FROM price p1
                INNER JOIN (
                    SELECT `date`, MIN(ABS(TIME_TO_SEC(`time`) - 61200)) as min_diff
                    FROM price
                    GROUP BY `date`
                ) p2 ON p1.`date` = p2.`date` AND ABS(TIME_TO_SEC(p1.`time`) - 61200) = p2.min_diff
                ORDER BY p1.`date` ASC
            ");
            $dbPoints = $stmt->fetchAll() ?: [];
        }
    } catch (Exception $e) {
        error_log("DB Chart query failed: " . $e->getMessage());
    }

    // Determine if we have enough local data to fulfill the request
    $requiredCount = match ($timeframe) {
        '1D' => 24,
        '7D' => 7,
        '30D' => 30,
        '1Y' => 180,
        'ALL' => 1
    };

    if (count($dbPoints) >= $requiredCount) {
        $labels = [];
        $webuyPrices = [];
        $wesellPrices = [];
        
        foreach ($dbPoints as $pt) {
            $dateStr = $pt['date'];
            $timeStr = $pt['time'];
            
            if ($timeframe === '1D') {
                $labels[] = date('H:i', strtotime($timeStr));
            } else if ($timeframe === '7D' || $timeframe === '30D') {
                $labels[] = date('M d', strtotime($dateStr));
            } else {
                $labels[] = date('y M', strtotime($dateStr));
            }
            
            $webuyPrices[] = (float)$pt['webuy'];
            $wesellPrices[] = (float)$pt['wesell'];
        }

        $res = [
            'labels' => $labels,
            'webuy' => $webuyPrices,
            'wesell' => $wesellPrices,
            'source' => 'local_db'
        ];
        
        RedisCache::set($cacheKey, json_encode($res), 600);
        return $res;
    }

    // 2. Fallback: Fetch historical BTC price from Coingecko API and process/filter it on the server
    $btcPriceMyr = 295000.0;
    $btcPriceUsd = 62000.0;
    try {
        $stats = getStats($db);
        if (isset($stats['btc_myr']) && $stats['btc_myr'] > 0) {
            $btcPriceMyr = (float)$stats['btc_myr'];
        }
        if (isset($stats['btc_usd']) && $stats['btc_usd'] > 0) {
            $btcPriceUsd = (float)$stats['btc_usd'];
        }
    } catch (Exception $e) {}
    $exchangeRate = $btcPriceMyr / $btcPriceUsd;

    $days = match ($timeframe) {
        '1D' => 1,
        '7D' => 7,
        '30D' => 30,
        '1Y' => 365,
        'ALL' => 'max'
    };

    $prices = [];
    try {
        $url = "https://api.coingecko.com/api/v3/coins/bitcoin/market_chart?vs_currency=usd&days={$days}";
        $ch = curl_init();
        curl_setopt($ch, CURLOPT_URL, $url);
        curl_setopt($ch, CURLOPT_RETURNTRANSFER, true);
        curl_setopt($ch, CURLOPT_TIMEOUT, 5);
        curl_setopt($ch, CURLOPT_USERAGENT, 'Mozilla/5.0');
        $res = curl_exec($ch);
        if ($res) {
            $data = json_decode($res, true);
            if (isset($data['prices']) && is_array($data['prices'])) {
                $prices = $data['prices'];
            }
        }
    } catch (Exception $e) {}

    // If Coingecko fails, generate mock data
    if (empty($prices)) {
        $pointsCount = match ($timeframe) {
            '1D' => 24,
            '7D' => 7,
            '30D' => 30,
            '1Y' => 12,
            'ALL' => 50
        };
        $now = time() * 1000;
        $gap = match ($timeframe) {
            '1D' => 3600 * 1000,
            '7D' => 24 * 3600 * 1000,
            '30D' => 24 * 3600 * 1000,
            '1Y' => 30 * 24 * 3600 * 1000,
            'ALL' => 60 * 24 * 3600 * 1000
        };
        $startBtc = $btcPriceUsd * 0.9;
        for ($i = $pointsCount; $i >= 0; $i--) {
            $startBtc += (rand(-20, 25) / 1000) * $btcPriceUsd;
            $prices[] = [$now - ($i * $gap), $startBtc];
        }
    }

    $filteredPoints = [];
    if ($timeframe === '1D') {
        $hourlyGroups = [];
        foreach ($prices as $point) {
            $ts = (int)($point[0] / 1000);
            $hourKey = date('Y-m-d H', $ts);
            if (!isset($hourlyGroups[$hourKey])) {
                $hourlyGroups[$hourKey] = $point;
            }
        }
        $filteredPoints = array_values($hourlyGroups);
        if (count($filteredPoints) > 24) {
            $filteredPoints = array_slice($filteredPoints, -24);
        }
    } elseif ($timeframe === '7D' || $timeframe === '30D') {
        $limit = ($timeframe === '7D') ? 7 : 30;
        $dailyGroups = [];
        foreach ($prices as $point) {
            $ts = (int)($point[0] / 1000);
            $dateKey = date('Y-m-d', $ts);
            $dailyGroups[$dateKey][] = $point;
        }
        
        foreach ($dailyGroups as $dateKey => $points) {
            $targetTs = strtotime($dateKey . ' 17:00:00');
            $closestPoint = null;
            $minDiff = null;
            foreach ($points as $point) {
                $ptTs = (int)($point[0] / 1000);
                $diff = abs($ptTs - $targetTs);
                if ($minDiff === null || $diff < $minDiff) {
                    $minDiff = $diff;
                    $closestPoint = $point;
                }
            }
            if ($closestPoint) {
                $filteredPoints[] = $closestPoint;
            }
        }
        
        if (count($filteredPoints) > $limit) {
            $filteredPoints = array_slice($filteredPoints, -$limit);
        }
    } else {
        $step = max(1, (int)(count($prices) / 30));
        for ($i = 0; $i < count($prices); $i += $step) {
            $filteredPoints[] = $prices[$i];
        }
        if (count($prices) > 0 && (count($prices) - 1) % $step !== 0) {
            $filteredPoints[] = $prices[count($prices) - 1];
        }
    }

    $backingBtc = 0.49;
    $maxSupply = 720000.0;
    
    $stmtSupply = $db->query("SELECT SUM(value) FROM vout INNER JOIN vin ON vout.txid = vin.txid WHERE vin.coinbase IS NOT NULL");
    $currentSupply = (float)($stmtSupply->fetchColumn() ?? 564917.83);
    if ($currentSupply <= 0) $currentSupply = 564917.83;

    $rateWebuy = $backingBtc / $maxSupply;
    $rateWesell = $backingBtc / $currentSupply;

    $labels = [];
    $webuyPrices = [];
    $wesellPrices = [];

    foreach ($filteredPoints as $point) {
        $ts = (int)($point[0] / 1000);
        $btcUsdPrice = (float)$point[1];
        $btcMyr = $btcUsdPrice * $exchangeRate;

        if ($timeframe === '1D') {
            $labels[] = date('H:i', $ts);
        } else if ($timeframe === '7D' || $timeframe === '30D') {
            $labels[] = date('M d', $ts);
        } else {
            $labels[] = date('y M', $ts);
        }

        $webuyPrices[] = round($btcMyr * $rateWebuy, 4);
        $wesellPrices[] = round($btcMyr * $rateWesell, 4);
    }

    $res = [
        'labels' => $labels,
        'webuy' => $webuyPrices,
        'wesell' => $wesellPrices,
        'source' => 'coingecko'
    ];

    RedisCache::set($cacheKey, json_encode($res), 900);
    return $res;
}
