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
function getStats(PDO $db): array {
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

    // Fetch difficulties & network details dynamically from RPC if online
    $difficultyPow = 0.0;
    $difficultyPos = 0.0;
    $netstakeweight = 453925; // Default mock weight

    if (!DEMO_MODE) {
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

            // Get network stake weight from getstakinginfo
            $stakingInfo = $rpc->call('getstakinginfo');
            if (isset($stakingInfo['netstakeweight'])) {
                $netstakeweight = (int)$stakingInfo['netstakeweight'];
            }
        } catch (Exception $e) {
            // Keep default mock / DB fallbacks
        }
    }

    if ($difficultyPow === 0.0 && $difficultyPos === 0.0) {
        $difficultyPow = (float)$latestBlock['difficulty'];
        $difficultyPos = (float)$latestBlock['difficulty'];
    }

    return [
        'coin' => COIN_NAME,
        'symbol' => COIN_SYMBOL,
        'height' => $height,
        'difficulty' => $difficultyPos, // default fallback
        'difficulty_pow' => $difficultyPow,
        'difficulty_pos' => $difficultyPos,
        'netstakeweight' => $netstakeweight,
        'supply' => $supply,
        'addresses' => $addressCount,
        'transactions' => $txCount,
        'last_updated' => (int)$latestBlock['time']
    ];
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
        ORDER BY rowid ASC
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
    return $stmt->fetchAll() ?: [];
}
