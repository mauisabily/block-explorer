<?php
/**
 * JSON-RPC Client for AyuCoin Daemon
 */

declare(strict_types=1);

require_once __DIR__ . '/config.php';

class AyuCoinRPC {
    private string $url;
    private string $username;
    private string $password;

    public function __construct() {
        $this->url = sprintf('http://%s:%s/', RPC_HOST, RPC_PORT);
        $this->username = RPC_USER;
        $this->password = RPC_PASS;
    }

    /**
     * Call RPC Daemon method
     * 
     * @param string $method
     * @param array $params
     * @return mixed
     * @throws RuntimeException
     */
    public function call(string $method, array $params = []): mixed {
        if (class_exists('RedisCache') && RedisCache::get('ayu_rpc_offline') !== null) {
            throw new RuntimeException("RPC Daemon is offline (cached status).");
        }

        if (DEMO_MODE) {
            return $this->getMockData($method, $params);
        }

        $payload = json_encode([
            'jsonrpc' => '1.0',
            'id' => 'ayu_explorer',
            'method' => $method,
            'params' => $params
        ], JSON_THROW_ON_ERROR);

        $ch = curl_init($this->url);
        if ($ch === false) {
            throw new RuntimeException("Failed to initialize cURL context.");
        }

        curl_setopt($ch, CURLOPT_RETURNTRANSFER, true);
        curl_setopt($ch, CURLOPT_POST, true);
        curl_setopt($ch, CURLOPT_POSTFIELDS, $payload);
        curl_setopt($ch, CURLOPT_USERPWD, "{$this->username}:{$this->password}");
        curl_setopt($ch, CURLOPT_HTTPHEADER, ['Content-Type: application/json']);
        curl_setopt($ch, CURLOPT_TIMEOUT, 5);
        curl_setopt($ch, CURLOPT_CONNECTTIMEOUT, 2);

        $response = curl_exec($ch);
        $error = curl_error($ch);
        $httpCode = curl_getinfo($ch, CURLINFO_HTTP_CODE);

        if ($response === false) {
            if (class_exists('RedisCache')) {
                RedisCache::set('ayu_rpc_offline', '1', 60);
            }
            throw new RuntimeException("cURL RPC Request Failed: " . $error);
        }

        if ($httpCode !== 200 && $httpCode !== 404 && $httpCode !== 500) {
            throw new RuntimeException("RPC HTTP Status Error: " . $httpCode);
        }

        $decoded = json_decode((string)$response, true);
        if (json_last_error() !== JSON_ERROR_NONE) {
            throw new RuntimeException("Failed to decode RPC JSON response.");
        }

        if (isset($decoded['error']) && $decoded['error'] !== null) {
            throw new RuntimeException("RPC Daemon Error: " . ($decoded['error']['message'] ?? 'Unknown Error'));
        }

        return $decoded['result'] ?? null;
    }

    /**
     * Provide mock data for visual demonstration when daemon is offline
     */
    private function getMockData(string $method, array $params): mixed {
        // Deterministic mock data generation
        return match ($method) {
            'getinfo' => [
                'version' => 1040001,
                'protocolversion' => 70002,
                'walletversion' => 60000,
                'balance' => 12504.12356,
                'blocks' => 150,
                'timeoffset' => 0,
                'connections' => 8,
                'proxy' => '',
                'difficulty' => 1.45892,
                'testnet' => false,
                'keypoololdest' => 1514764800,
                'keypoolsize' => 101,
                'paytxfee' => 0.0001,
                'relayfee' => 0.0001,
                'errors' => ''
            ],
            'getmininginfo' => [
                'blocks' => 150,
                'currentblocksize' => 1024,
                'currentblocktx' => 1,
                'difficulty' => 1.45892,
                'errors' => '',
                'genproclimit' => -1,
                'networkhashps' => 4589000, // 4.58 MH/s
                'pooledtx' => 0,
                'testnet' => false,
                'chain' => 'main'
            ],
            'getblockcount' => 150,
            'getblockhash' => $this->mockBlockHash((int)($params[0] ?? 0)),
            'getblock' => $this->mockBlock($params[0] ?? ''),
            'getrawtransaction' => !empty($params[1]) ? $this->mockDecodeRawTransaction($params[0] ?? '') : $this->mockRawTransaction($params[0] ?? ''),
            'decoderawtransaction' => $this->mockDecodeRawTransaction($params[0] ?? ''),
            'getstakinginfo' => [
                'netstakeweight' => 453925
            ],
            default => null
        };
    }

    private function mockBlockHash(int $height): string {
        return hash('sha256', "ayucoin_block_" . $height);
    }

    private function mockBlock(string $hashOrHeight): array {
        $height = 100;
        if (is_numeric($hashOrHeight)) {
            $height = (int)$hashOrHeight;
        } else {
            // Deduce height from mock hashes
            for ($i = 0; $i <= 150; $i++) {
                if ($this->mockBlockHash($i) === $hashOrHeight) {
                    $height = $i;
                    break;
                }
            }
        }

        $hash = $this->mockBlockHash($height);
        $prevHash = $height > 0 ? $this->mockBlockHash($height - 1) : "";
        $nextHash = $height < 150 ? $this->mockBlockHash($height + 1) : "";
        
        $txList = [
            hash('sha256', "tx_coinbase_" . $height)
        ];
        
        // Add random transaction ids
        if ($height % 3 === 0) {
            $txList[] = hash('sha256', "tx_user_a_" . $height);
        }
        if ($height % 5 === 0) {
            $txList[] = hash('sha256', "tx_user_b_" . $height);
        }

        return [
            'hash' => $hash,
            'confirmations' => 150 - $height + 1,
            'size' => 250 + count($txList) * 120,
            'height' => $height,
            'version' => 1,
            'merkleroot' => hash('sha256', "merkleroot_" . $height),
            'tx' => $txList,
            'time' => 1783850000 + ($height * 600), // ~10 minutes per block
            'nonce' => 1293829 + $height,
            'bits' => '1d00ffff',
            'difficulty' => 1.45892,
            'chainwork' => sprintf('%064x', $height * 1000),
            'previousblockhash' => $prevHash,
            'nextblockhash' => $nextHash
        ];
    }

    private function mockRawTransaction(string $txid): string {
        return bin2hex("raw_tx_data_" . $txid);
    }

    private function mockDecodeRawTransaction(string $txid): array {
        // Standard addresses for demonstration
        $addresses = [
            'AbR86zD7vL91M8Wwz71B9KzLq6t9L1XwN3',
            'AeP86zD7vL91M8Wwz71B9KzLq6t9L1XwM9',
            'AfQ26zD7vL91M8Wwz71B9KzLq6t9L1XwP4',
            'Ab116zD7vL91M8Wwz71B9KzLq6t9L1XwB7'
        ];

        // Seed to make transaction generation deterministic based on txid hash
        $seed = hexdec(substr($txid, 0, 8));
        
        $isCoinbase = (str_contains($txid, 'coinbase'));
        $totalOut = ($isCoinbase) ? 50.0 : ($seed % 1000) / 10.0;
        
        $vin = [];
        if ($isCoinbase) {
            $vin[] = [
                'coinbase' => '04ffff001d010440417975436f696e2047656e6573697320426c6f636b',
                'sequence' => 4294967295
            ];
        } else {
            $prevTx = hash('sha256', "prev_tx_" . $seed);
            $vin[] = [
                'txid' => $prevTx,
                'vout' => 0,
                'scriptSig' => ['asm' => '30450221...', 'hex' => '473045...'],
                'sequence' => 4294967295
            ];
        }

        $vout = [];
        if ($isCoinbase) {
            $vout[] = [
                'value' => $totalOut,
                'n' => 0,
                'scriptPubKey' => [
                    'asm' => 'OP_DUP OP_HASH160 ... OP_EQUALVERIFY OP_CHECKSIG',
                    'hex' => '76a914...',
                    'reqSigs' => 1,
                    'type' => 'pubkeyhash',
                    'addresses' => [$addresses[$seed % 4]]
                ]
            ];
        } else {
            // Split transaction output into receiver and change
            $receiverAddress = $addresses[($seed + 1) % 4];
            $changeAddress = $addresses[($seed + 2) % 4];
            
            $vout[] = [
                'value' => $totalOut * 0.9,
                'n' => 0,
                'scriptPubKey' => [
                    'reqSigs' => 1,
                    'type' => 'pubkeyhash',
                    'addresses' => [$receiverAddress]
                ]
            ];
            
            $vout[] = [
                'value' => $totalOut * 0.1,
                'n' => 1,
                'scriptPubKey' => [
                    'reqSigs' => 1,
                    'type' => 'pubkeyhash',
                    'addresses' => [$changeAddress]
                ]
            ];
        }

        return [
            'txid' => $txid,
            'version' => 1,
            'locktime' => 0,
            'vin' => $vin,
            'vout' => $vout
        ];
    }
}
