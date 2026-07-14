<?php
/**
 * CLI Blockchain Synchronization Script for AyuCoin Explorer
 * Should be executed via cron job or daemon runner.
 */

declare(strict_types=1);

// Prevent access via web browser for security
if (php_sapi_name() !== 'cli') {
    http_response_code(403);
    die("Forbidden: This script can only be run via CLI.");
}

require_once __DIR__ . '/config.php';
require_once __DIR__ . '/db.php';
require_once __DIR__ . '/rpc.php';


try {
    $db = Database::getConnection();
    $rpc = new AyuCoinRPC();
} catch (Exception $e) {
    echo "Initialization Error: " . $e->getMessage() . "\n";
    exit(1);
}

// Get current sync height from DB
$stmt = $db->prepare("SELECT `value` FROM settings WHERE `key` = 'sync_height'");
$stmt->execute();
$syncHeight = (int)($stmt->fetchColumn() ?? -1);

echo "Starting Sync. Current local height: $syncHeight\n";

try {
    // Get current network block count
    try {
        $networkHeight = (int)$rpc->call('getblockcount');
        echo "Current Network block height: $networkHeight\n";
    } catch (Exception $rpcEx) {
        $networkHeight = $syncHeight;
        echo "RPC daemon is currently offline. Skipping block synchronization. Error: " . $rpcEx->getMessage() . "\n";
    }

    $endBlock = $syncHeight;
    if ($syncHeight < $networkHeight) {
        // Limit chunk of blocks per execution to prevent timeouts/memory issues
        $batchLimit = 100;
        $startBlock = $syncHeight + 1;
        $endBlock = min($networkHeight, $startBlock + $batchLimit - 1);

    echo "Syncing blocks $startBlock to $endBlock...\n";

    for ($height = $startBlock; $height <= $endBlock; $height++) {
        $db->beginTransaction();

        $blockHash = $rpc->call('getblockhash', [$height]);
        if (!$blockHash) {
            throw new RuntimeException("Could not retrieve block hash for height $height");
        }

        $block = $rpc->call('getblock', [$blockHash]);
        if (!$block) {
            throw new RuntimeException("Could not retrieve block details for hash $blockHash");
        }

        // Insert Block
        $stmt = $db->prepare("REPLACE INTO blocks (height, hash, time, difficulty, tx_count, size) VALUES (?, ?, ?, ?, ?, ?)");
        $stmt->execute([
            $block['height'],
            $block['hash'],
            $block['time'],
            $block['difficulty'],
            count($block['tx']),
            $block['size']
        ]);

        // Process Transactions
        foreach ($block['tx'] as $txIndex => $txid) {
            $tx = null;
            try {
                // Try fetching directly decoded transaction
                $tx = $rpc->call('getrawtransaction', [$txid, 1]);
            } catch (Exception $e) {
                // Fallback: Fetch hex and decode
                try {
                    $hex = $rpc->call('getrawtransaction', [$txid]);
                    if ($hex) {
                        $tx = $rpc->call('decoderawtransaction', [$hex]);
                    }
                } catch (Exception $e2) {
                    echo "Warning: Failed to fetch transaction $txid: " . $e2->getMessage() . "\n";
                }
            }

            if (!$tx) {
                // Fallback for mock data or basic setups where getrawtransaction fails
                // Let's create a placeholder transaction
                $tx = [
                    'txid' => $txid,
                    'vin' => [],
                    'vout' => []
                ];
            }

            $isCoinbase = false;
            if (isset($tx['vin'][0]['coinbase'])) {
                $isCoinbase = true;
            }

            // Calculate total outputs
            $totalOut = 0.0;
            $outputsData = [];
            foreach ($tx['vout'] as $vout) {
                $value = (float)$vout['value'];
                $n = (int)$vout['n'];
                
                // Get target address
                $address = null;
                if (isset($vout['scriptPubKey']['addresses'][0])) {
                    $address = $vout['scriptPubKey']['addresses'][0];
                } elseif (isset($vout['scriptPubKey']['address'])) {
                    $address = $vout['scriptPubKey']['address'];
                }
                
                $totalOut += $value;
                $outputsData[] = [
                    'n' => $n,
                    'value' => $value,
                    'address' => $address
                ];
            }

            // Calculate fee and process inputs (vin)
            $totalIn = 0.0;
            $fee = 0.0;
            $inputsData = [];

            if (!$isCoinbase) {
                foreach ($tx['vin'] as $vin) {
                    if (isset($vin['txid'])) {
                        $prevTxid = $vin['txid'];
                        $prevVout = (int)$vin['vout'];
                        
                        // Look up previous output to find value and address
                        $stmtPrev = $db->prepare("SELECT value, address FROM vout WHERE txid = ? AND n = ?");
                        $stmtPrev->execute([$prevTxid, $prevVout]);
                        $prevOut = $stmtPrev->fetch();
                        
                        if ($prevOut) {
                            $val = (float)$prevOut['value'];
                            $totalIn += $val;
                            $addr = $prevOut['address'];
                            
                            // Decrease spender address balance and increase its sent total
                            if ($addr) {
                                $stmtAddrUpdate = $db->prepare("
                                    INSERT INTO addresses (address, balance, sent) 
                                    VALUES (?, 0.0, 0.0) 
                                    ON DUPLICATE KEY UPDATE balance = balance - ?, sent = sent + ?
                                ");
                                $stmtAddrUpdate->execute([$addr, $val, $val]);
                            }
                            
                            // Mark previous output as spent
                            $stmtSpend = $db->prepare("UPDATE vout SET spent_txid = ? WHERE txid = ? AND n = ?");
                            $stmtSpend->execute([$txid, $prevTxid, $prevVout]);
                        }
                        
                        $inputsData[] = [
                            'coinbase' => null,
                            'prev_txid' => $prevTxid,
                            'prev_vout' => $prevVout
                        ];
                    }
                }
                $fee = max(0.0, $totalIn - $totalOut);
            } else {
                // Coinbase transaction
                $inputsData[] = [
                    'coinbase' => $tx['vin'][0]['coinbase'] ?? 'coinbase',
                    'prev_txid' => null,
                    'prev_vout' => null
                ];
            }

            // Insert Transaction record
            $stmtTx = $db->prepare("REPLACE INTO transactions (txid, blockhash, blockheight, time, total_out, fee) VALUES (?, ?, ?, ?, ?, ?)");
            $stmtTx->execute([
                $txid,
                $block['hash'],
                $block['height'],
                $block['time'],
                $totalOut,
                $fee
            ]);

            // Save Inputs (vin)
            $stmtVin = $db->prepare("INSERT INTO vin (txid, coinbase, prev_txid, prev_vout) VALUES (?, ?, ?, ?)");
            foreach ($inputsData as $input) {
                $stmtVin->execute([
                    $txid,
                    $input['coinbase'],
                    $input['prev_txid'],
                    $input['prev_vout']
                ]);
            }

            // Save Outputs (vout) & Update Recipient Balances
            $stmtVout = $db->prepare("REPLACE INTO vout (txid, n, value, address, spent_txid) VALUES (?, ?, ?, ?, NULL)");
            $stmtAddrReceived = $db->prepare("
                INSERT INTO addresses (address, balance, received) 
                VALUES (?, ?, ?) 
                ON DUPLICATE KEY UPDATE balance = balance + ?, received = received + ?
            ");
            
            foreach ($outputsData as $output) {
                $stmtVout->execute([
                    $txid,
                    $output['n'],
                    $output['value'],
                    $output['address']
                ]);

                if ($output['address']) {
                    $stmtAddrReceived->execute([
                        $output['address'],
                        $output['value'],
                        $output['value'],
                        $output['value'],
                        $output['value']
                    ]);
                }
            }
        }

        // Update Sync Height
        $stmtSync = $db->prepare("UPDATE settings SET `value` = ? WHERE `key` = 'sync_height'");
        $stmtSync->execute([$height]);

        $db->commit();
        echo "Successfully indexed block $height / $networkHeight\n";
    }

        echo "Sync Batch Completed. Current local height: $endBlock\n";
        
        // Increment cache version on successful sync so all caches are invalidated
        $v = RedisCache::get('ayu_cache_version');
        $nextV = $v !== null ? (int)$v + 1 : 1;
        RedisCache::set('ayu_cache_version', (string)$nextV);
    } else {
        echo "Already synchronized. Local: $syncHeight, Network: $networkHeight\n";
    }


} catch (Exception $e) {
    if (isset($db) && $db->inTransaction()) {
        $db->rollBack();
    }
    echo "Sync Error: " . $e->getMessage() . "\n";
    exit(1);
}
