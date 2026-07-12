<?php
/**
 * Frontend Controller and Router for AyuCoin Blockchain Explorer
 */

declare(strict_types=1);

require_once __DIR__ . '/config.php';
require_once __DIR__ . '/db.php';
require_once __DIR__ . '/rpc.php';

try {
    $db = Database::getConnection();
} catch (Exception $e) {
    die("Error connecting to database. Please check sync script execution status.");
}

// Global XSS escaping helper
function esc(mixed $value): string {
    return htmlspecialchars((string)($value ?? ''), ENT_QUOTES, 'UTF-8');
}

// URL Rewrite Router
$requestUri = parse_url($_SERVER['REQUEST_URI'], PHP_URL_PATH);
$path = trim($requestUri, '/');
$parts = explode('/', $path);

// Route /api/* requests directly to api.php
if (($parts[0] ?? '') === 'api') {
    define('API_EXECUTE', true);
    require_once __DIR__ . '/api.php';
    exit;
}

// Search Processor with redirection to clean URLs
$searchQuery = trim($_GET['q'] ?? '');
if ($searchQuery !== '') {
    if (is_numeric($searchQuery)) {
        header("Location: /block/" . (int)$searchQuery);
        exit;
    } elseif (preg_match('/^[a-fA-F0-9]{64}$/', $searchQuery)) {
        $stmt = $db->prepare("SELECT height FROM blocks WHERE hash = ?");
        $stmt->execute([$searchQuery]);
        if ($stmt->fetch()) {
            header("Location: /block/" . $searchQuery);
            exit;
        }
        
        $stmtTx = $db->prepare("SELECT txid FROM transactions WHERE txid = ?");
        $stmtTx->execute([$searchQuery]);
        if ($stmtTx->fetch()) {
            header("Location: /tx/" . $searchQuery);
            exit;
        }
        $searchError = "Hash not found in blockchain database.";
    } elseif (preg_match('/^[a-zA-Z0-9]{26,45}$/', $searchQuery)) {
        header("Location: /address/" . $searchQuery);
        exit;
    } else {
        $searchError = "Invalid search query format.";
    }
}

$view = 'dashboard';
$blockParam = null;
$txParam = null;
$addrParam = null;

// Determine parameters from URL parts (Clean URLs)
if (($parts[0] ?? '') === 'block' && isset($parts[1])) {
    $view = 'block';
    $blockParam = $parts[1];
} elseif (($parts[0] ?? '') === 'tx' && isset($parts[1])) {
    $view = 'tx';
    $txParam = $parts[1];
} elseif (($parts[0] ?? '') === 'address' && isset($parts[1])) {
    $view = 'address';
    $addrParam = $parts[1];
} elseif (($parts[0] ?? '') === 'richlist') {
    $view = 'richlist';
}

// Fallback support for query string parameter routes
if ($blockParam === null && isset($_GET['block'])) {
    $view = 'block';
    $blockParam = $_GET['block'];
}
if ($txParam === null && isset($_GET['tx'])) {
    $view = 'tx';
    $txParam = $_GET['tx'];
}
if ($addrParam === null && isset($_GET['address'])) {
    $view = 'address';
    $addrParam = $_GET['address'];
}
if ($view === 'dashboard' && ($_GET['view'] ?? '') === 'richlist') {
    $view = 'richlist';
}

// Fetch general network stats for header/sidebar
$stats = [];
try {
    // We fetch stats dynamically from API helper
    require_once __DIR__ . '/api.php';
    $stats = getStats($db);
} catch (Exception $e) {
    $stats = [
        'coin' => COIN_NAME,
        'symbol' => COIN_SYMBOL,
        'height' => 0,
        'difficulty' => 0.0,
        'hashrate' => 'N/A',
        'supply' => 0.0,
        'addresses' => 0,
        'transactions' => 0,
        'last_updated' => time()
    ];
}
?>
<!DOCTYPE html>
<html lang="ms">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title><?= esc(EXPLORER_NAME) ?></title>
    <meta name="description" content="Explore AyuCoin Blockchain Blocks, Transactions, and Address statistics in real-time.">
    <!-- Google Fonts for premium modern typography -->
    <link rel="preconnect" href="https://fonts.googleapis.com">
    <link rel="preconnect" href="https://fonts.gstatic.com" crossorigin>
    <link href="https://fonts.googleapis.com/css2?family=Space+Grotesk:wght@300;400;500;600;700&family=Outfit:wght@200;300;400;500;600;700&display=swap" rel="stylesheet">
    <link rel="stylesheet" href="/assets/css/style.css">
    <!-- Three.js Library loaded securely -->
    <script src="https://cdnjs.cloudflare.com/ajax/libs/three.js/r128/three.min.js" 
            crossorigin="anonymous" referrerpolicy="no-referrer"></script>
</head>
<body>
    <!-- Glassmorphism Background Glow Blobs -->
    <div class="glass-glow-blob blob-1"></div>
    <div class="glass-glow-blob blob-2"></div>
    <div class="glass-glow-blob blob-3"></div>

    <!-- Header Navbar -->
    <header class="navbar">
        <div class="nav-container">
            <a href="/" class="brand">
                <img src="https://avatars.githubusercontent.com/u/23132077?v=4" alt="AyuCoin Logo" class="logo-img" width="72">
                <span class="logo-text"><?= esc(COIN_NAME) ?></span>
                <span class="logo-sub">EXPLORER</span>
            </a>
            
            <nav class="nav-links">
                <a href="/" class="<?= $view === 'dashboard' ? 'active' : '' ?>">Dashboard</a>
                <a href="/richlist" class="<?= $view === 'richlist' ? 'active' : '' ?>">Richlist</a>
            </nav>

            <form action="/" method="get" class="search-form">
                <input type="text" name="q" placeholder="Cari block height, hash, txid, atau address..." required 
                       value="<?= isset($searchError) ? esc($searchQuery) : '' ?>">
                <button type="submit">Cari</button>
            </form>
        </div>
    </header>

    <?php if (isset($searchError)): ?>
        <div class="container warning-box">
            <p>⚠️ <strong>Ralat Pencarian:</strong> <?= esc($searchError) ?></p>
        </div>
    <?php endif; ?>

    <!-- Main Container -->
    <main class="main-content">
        
        <?php if ($view === 'dashboard'): ?>
            <!-- Dashboard View -->
            
            <!-- 3D Chain Visualization Hero -->
            <section class="hero-viz">
                <div class="hero-overlay"></div>
                <div id="threejs-canvas-container"></div>
                <div class="hero-text">
                    <h1>AYU Blockchain Visualizer</h1>
                    <p>Interaksi 3D masa-nyata bagi blok rantai AyuCoin. Gerakkan tetikus anda untuk berinteraksi.</p>
                </div>
            </section>

            <div class="container">
                <!-- Stats Row -->
                <section class="stats-grid">
                    <div class="stat-card">
                        <div class="stat-icon">⛓️</div>
                        <div class="stat-info">
                            <span class="stat-label">Tinggi Blok</span>
                            <span class="stat-value" id="stat-height"><?= esc($stats['height']) ?></span>
                        </div>
                    </div>
                    <div class="stat-card">
                        <div class="stat-icon">⚒️</div>
                        <div class="stat-info">
                            <span class="stat-label">Kesukaran PoS / PoW</span>
                            <span class="stat-value" style="font-size: 1.1rem; line-height: 1.3;">
                                PoS: <?= number_format($stats['difficulty_pos'] ?? 0, 5) ?><br>
                                PoW: <?= number_format($stats['difficulty_pow'] ?? 0, 5) ?>
                            </span>
                        </div>
                    </div>
                    <div class="stat-card">
                        <div class="stat-icon">⚖️</div>
                        <div class="stat-info">
                            <span class="stat-label">Berat Stake Rangkaian</span>
                            <span class="stat-value"><?= number_format($stats['netstakeweight']) ?></span>
                        </div>
                    </div>
                    <div class="stat-card">
                        <div class="stat-icon">🪙</div>
                        <div class="stat-info">
                            <span class="stat-label">Bekalan Syiling (Supply)</span>
                            <span class="stat-value" style="font-size: 1.1rem; line-height: 1.3;">
                                <?= number_format($stats['supply'], 2) ?> / <?= number_format(TOTAL_SUPPLY) ?><br>
                                <span style="font-size: 0.9rem; color: var(--primary-color);">
                                    <?= number_format(($stats['supply'] / TOTAL_SUPPLY) * 100, 2) ?>% Terbit
                                </span>
                            </span>
                        </div>
                    </div>
                </section>

                <!-- Two-Column Recent Blocks & Transactions -->
                <div class="dashboard-columns">
                    <!-- Column 1: Recent Blocks -->
                    <div class="card column-card">
                        <div class="card-header">
                            <h2>Blok Terkini</h2>
                            <span class="badge">Live</span>
                        </div>
                        <div class="table-wrapper">
                            <table>
                                <thead>
                                    <tr>
                                        <th>Tinggi</th>
                                        <th>Hash</th>
                                        <th>Masa</th>
                                        <th>Transaksi</th>
                                        <th>Saiz (kB)</th>
                                    </tr>
                                </thead>
                                <tbody id="latest-blocks-table">
                                    <?php
                                    $stmt = $db->query("SELECT * FROM blocks ORDER BY height DESC LIMIT 10");
                                    $blocks = $stmt->fetchAll();
                                    if (empty($blocks)): ?>
                                        <tr>
                                            <td colspan="5" class="text-muted text-center">Tiada data blok. Jalankan sync.php dahulu.</td>
                                        </tr>
                                    <?php else:
                                        foreach ($blocks as $b): ?>
                                            <tr>
                                                <td><a href="/block/<?= $b['height'] ?>" class="btn-link"><?= esc($b['height']) ?></a></td>
                                                <td><span class="text-hash" title="<?= esc($b['hash']) ?>"><?= esc(substr($b['hash'], 0, 16)) ?>...</span></td>
                                                <td><?= date('Y-m-d H:i:s', (int)$b['time']) ?></td>
                                                <td><?= esc($b['tx_count']) ?></td>
                                                <td><?= number_format($b['size'] / 1024, 2) ?></td>
                                            </tr>
                                        <?php endforeach;
                                    endif; ?>
                                </tbody>
                            </table>
                        </div>
                    </div>

                    <!-- Column 2: Recent Transactions -->
                    <div class="card column-card">
                        <div class="card-header">
                            <h2>Transaksi Terkini</h2>
                        </div>
                        <div class="table-wrapper">
                            <table>
                                <thead>
                                    <tr>
                                        <th>TxID</th>
                                        <th>Masa</th>
                                        <th>Jumlah Keluar</th>
                                        <th>Yuran</th>
                                    </tr>
                                </thead>
                                <tbody id="latest-tx-table">
                                    <?php
                                    $stmt = $db->query("SELECT * FROM transactions ORDER BY time DESC LIMIT 10");
                                    $txs = $stmt->fetchAll();
                                    if (empty($txs)): ?>
                                        <tr>
                                            <td colspan="4" class="text-muted text-center">Tiada transaksi direkodkan.</td>
                                        </tr>
                                    <?php else:
                                        foreach ($txs as $t): ?>
                                            <tr>
                                                <td><a href="/tx/<?= esc($t['txid']) ?>" class="btn-link" title="<?= esc($t['txid']) ?>"><?= esc(substr($t['txid'], 0, 16)) ?>...</a></td>
                                                <td><?= date('Y-m-d H:i:s', (int)$t['time']) ?></td>
                                                <td><?= number_format($t['total_out'], 4) ?> <?= esc($stats['symbol']) ?></td>
                                                <td><?= number_format($t['fee'], 6) ?> <?= esc($stats['symbol']) ?></td>
                                            </tr>
                                        <?php endforeach;
                                    endif; ?>
                                </tbody>
                            </table>
                        </div>
                    </div>
                </div>
            </div>

        <?php elseif ($view === 'block'): ?>
            <!-- Block Detail View -->
            <?php
            // Fetch Block Details from API helper
            $_GET['hash_or_height'] = $blockParam;
            $blockDetails = getBlockDetails($db);
            if (isset($blockDetails['error'])): ?>
                <div class="container warning-box">
                    <h2>Ralat</h2>
                    <p><?= esc($blockDetails['error']) ?></p>
                    <a href="/" class="btn">Kembali ke Dashboard</a>
                </div>
            <?php else: ?>
                <div class="container">
                    <div class="card detail-card">
                        <div class="card-header">
                            <h2>Maklumat Blok #<?= esc($blockDetails['height']) ?></h2>
                            <div class="block-navigation">
                                <?php if ($blockDetails['height'] > 0): ?>
                                    <a href="/block/<?= $blockDetails['height'] - 1 ?>" class="btn btn-outline" style="padding: 0.4rem 0.8rem; font-size: 0.9rem; margin-right: 0.3rem;">◀ Prev</a>
                                <?php endif; ?>
                                <?php if ($blockDetails['height'] < $stats['height']): ?>
                                    <a href="/block/<?= $blockDetails['height'] + 1 ?>" class="btn btn-outline" style="padding: 0.4rem 0.8rem; font-size: 0.9rem; margin-right: 0.8rem;">Next ▶</a>
                                <?php endif; ?>
                                <a href="/" class="btn btn-outline" style="padding: 0.4rem 1.2rem; font-size: 0.9rem;">Kembali</a>
                            </div>
                        </div>
                        
                        <div class="detail-grid">
                            <div class="detail-row">
                                <span class="detail-label">Hash Blok</span>
                                <span class="detail-val text-hash"><?= esc($blockDetails['hash']) ?></span>
                            </div>
                            <div class="detail-row">
                                <span class="detail-label">Ketinggian (Height)</span>
                                <span class="detail-val"><?= esc($blockDetails['height']) ?></span>
                            </div>
                            <div class="detail-row">
                                <span class="detail-label">Masa Blok</span>
                                <span class="detail-val"><?= date('Y-m-d H:i:s', (int)$blockDetails['time']) ?> (<?= esc($blockDetails['time']) ?>)</span>
                            </div>
                            <div class="detail-row">
                                <span class="detail-label">Kesukaran (Difficulty)</span>
                                <span class="detail-val"><?= number_format($blockDetails['difficulty'], 6) ?></span>
                            </div>
                            <div class="detail-row">
                                <span class="detail-label">Saiz</span>
                                <span class="detail-val"><?= number_format($blockDetails['size']) ?> bait (<?= number_format($blockDetails['size'] / 1024, 2) ?> KB)</span>
                            </div>
                            <div class="detail-row">
                                <span class="detail-label">Bilangan Transaksi</span>
                                <span class="detail-val"><?= esc($blockDetails['tx_count']) ?></span>
                            </div>
                        </div>
                    </div>

                    <!-- Transactions inside the block -->
                    <div class="card list-card">
                        <div class="card-header">
                            <h3>Transaksi Dalam Blok Ini</h3>
                        </div>
                        <div class="table-wrapper">
                            <table>
                                <thead>
                                    <tr>
                                        <th>TxID</th>
                                        <th>Jumlah Keluar</th>
                                        <th>Yuran</th>
                                    </tr>
                                </thead>
                                <tbody>
                                    <?php foreach ($blockDetails['transactions'] as $tx): ?>
                                        <tr>
                                            <td><a href="/tx/<?= esc($tx['txid']) ?>" class="btn-link text-hash"><?= esc($tx['txid']) ?></a></td>
                                            <td><?= number_format($tx['total_out'], 4) ?> <?= esc($stats['symbol']) ?></td>
                                            <td><?= number_format($tx['fee'], 6) ?> <?= esc($stats['symbol']) ?></td>
                                        </tr>
                                    <?php endforeach; ?>
                                </tbody>
                            </table>
                        </div>
                    </div>
                </div>
            <?php endif; ?>

        <?php elseif ($view === 'tx'): ?>
            <!-- Transaction Detail View -->
            <?php
            $_GET['txid'] = $txParam;
            $txDetails = getTransactionDetails($db);
            if (isset($txDetails['error'])): ?>
                <div class="container warning-box">
                    <h2>Ralat</h2>
                    <p><?= esc($txDetails['error']) ?></p>
                    <a href="/" class="btn">Kembali ke Dashboard</a>
                </div>
            <?php else: ?>
                <div class="container">
                    <div class="card detail-card">
                        <div class="card-header">
                            <h2>Transaksi Maklumat</h2>
                            <a href="/block/<?= $txDetails['blockheight'] ?>" class="btn btn-outline">Blok #<?= esc($txDetails['blockheight']) ?></a>
                        </div>
                        
                        <div class="detail-grid">
                            <div class="detail-row">
                                <span class="detail-label">TxID</span>
                                <span class="detail-val text-hash"><?= esc($txDetails['txid']) ?></span>
                            </div>
                            <div class="detail-row">
                                <span class="detail-label">Ketinggian Blok</span>
                                <span class="detail-val"><a href="/block/<?= $txDetails['blockheight'] ?>" class="btn-link"><?= esc($txDetails['blockheight']) ?></a></span>
                            </div>
                            <div class="detail-row">
                                <span class="detail-label">Masa Rekod</span>
                                <span class="detail-val"><?= date('Y-m-d H:i:s', (int)$txDetails['time']) ?></span>
                            </div>
                            <div class="detail-row">
                                <span class="detail-label">Jumlah Hantaran</span>
                                <span class="detail-val highlight-val"><?= number_format($txDetails['total_out'], 4) ?> <?= esc($stats['symbol']) ?></span>
                            </div>
                            <div class="detail-row">
                                <span class="detail-label">Yuran Transaksi</span>
                                <span class="detail-val"><?= number_format($txDetails['fee'], 6) ?> <?= esc($stats['symbol']) ?></span>
                            </div>
                        </div>
                    </div>

                    <!-- Inputs & Outputs Details -->
                    <div class="tx-io-columns">
                        <!-- Inputs -->
                        <div class="card io-card">
                            <div class="card-header font-secondary">
                                <h3>Input (Masukan)</h3>
                            </div>
                            <div class="io-list">
                                <?php if (empty($txDetails['inputs'])): ?>
                                    <div class="io-item text-muted">Tiada input (biasanya terjadi jika ia transaksi Coinbase).</div>
                                <?php else: ?>
                                    <?php foreach ($txDetails['inputs'] as $in): ?>
                                        <div class="io-item">
                                            <?php if ($in['coinbase'] !== null): ?>
                                                <span class="badge badge-coinbase">Coinbase</span>
                                                <div class="text-hash font-mono text-muted"><?= esc($in['coinbase']) ?></div>
                                            <?php else: ?>
                                                <div class="io-address">
                                                    <a href="/address/<?= esc($in['address']) ?>" class="btn-link text-hash"><?= esc($in['address']) ?></a>
                                                </div>
                                                <div class="io-value">
                                                    <?= number_format((float)$in['value'], 4) ?> <?= esc($stats['symbol']) ?>
                                                    <span class="text-muted font-mono" style="font-size:0.8rem;">(dari tx <?= esc(substr($in['prev_txid'],0,8)) ?>...)</span>
                                                </div>
                                            <?php endif; ?>
                                        </div>
                                    <?php endforeach; ?>
                                <?php endif; ?>
                            </div>
                        </div>

                        <!-- Outputs -->
                        <div class="card io-card">
                            <div class="card-header font-secondary">
                                <h3>Output (Keluaran)</h3>
                            </div>
                            <div class="io-list">
                                <?php foreach ($txDetails['outputs'] as $out): ?>
                                    <div class="io-item">
                                        <div class="io-address">
                                            <?php if ($out['address']): ?>
                                                <a href="/address/<?= esc($out['address']) ?>" class="btn-link text-hash"><?= esc($out['address']) ?></a>
                                            <?php else: ?>
                                                <span class="text-muted">Alamat Tidak Dikenali / Skrip Tersendiri</span>
                                            <?php endif; ?>
                                        </div>
                                        <div class="io-value">
                                            <?= number_format((float)$out['value'], 4) ?> <?= esc($stats['symbol']) ?>
                                            <?php if ($out['spent_txid']): ?>
                                                <span class="badge badge-spent" title="Spent in transaction <?= esc($out['spent_txid']) ?>">Spent</span>
                                            <?php else: ?>
                                                <span class="badge badge-unspent">Unspent</span>
                                            <?php endif; ?>
                                        </div>
                                    </div>
                                <?php endforeach; ?>
                            </div>
                        </div>
                    </div>
                </div>
            <?php endif; ?>

        <?php elseif ($view === 'address'): ?>
            <!-- Address Detail View -->
            <?php
            // Pagination parameters
            $limit = (int)($_GET['limit'] ?? 10);
            if (!in_array($limit, [10, 25, 50])) {
                $limit = 10;
            }
            $page = max(1, (int)($_GET['page'] ?? 1));
            $offset = ($page - 1) * $limit;

            // Get total transaction count for this address
            $stmtCount = $db->prepare("
                SELECT COUNT(DISTINCT t.txid) 
                FROM transactions t
                INNER JOIN (
                    SELECT txid FROM vout WHERE address = :address
                    UNION
                    SELECT vin.txid FROM vin 
                    INNER JOIN vout ON vin.prev_txid = vout.txid AND vin.prev_vout = vout.n 
                    WHERE vout.address = :address
                ) u ON t.txid = u.txid
            ");
            $stmtCount->execute([':address' => $addrParam]);
            $totalAddressTxs = (int)($stmtCount->fetchColumn() ?? 0);

            $totalPages = max(1, (int)ceil($totalAddressTxs / $limit));
            $page = min($page, $totalPages);
            $offset = ($page - 1) * $limit;

            // Fetch Address Stats
            $stmtAddr = $db->prepare("SELECT * FROM addresses WHERE address = ?");
            $stmtAddr->execute([$addrParam]);
            $addrDetails = $stmtAddr->fetch();

            if (!$addrDetails) {
                $addrDetails = [
                    'address' => $addrParam,
                    'balance' => 0.0,
                    'received' => 0.0,
                    'sent' => 0.0
                ];
            }

            // Fetch Address Transactions using pagination limit and offset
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
            $stmtTx->bindValue(':address', $addrParam);
            $stmtTx->bindValue(':limit', $limit, PDO::PARAM_INT);
            $stmtTx->bindValue(':offset', $offset, PDO::PARAM_INT);
            $stmtTx->execute();
            $addrTxs = $stmtTx->fetchAll() ?: [];
            
            if (isset($addrDetails['error'])): ?>
                <div class="container warning-box">
                    <h2>Ralat</h2>
                    <p><?= esc($addrDetails['error']) ?></p>
                    <a href="/" class="btn">Kembali ke Dashboard</a>
                </div>
            <?php else: ?>
                <div class="container">
                    <div class="card detail-card">
                        <div class="card-header">
                            <h2>Alamat: <?= esc($addrDetails['address']) ?></h2>
                            <a href="/" class="btn btn-outline">Kembali</a>
                        </div>
                        
                        <div class="detail-grid">
                            <div class="detail-row">
                                <span class="detail-label">Baki Semasa (Balance)</span>
                                <span class="detail-val highlight-val"><?= number_format($addrDetails['balance'], 4) ?> <?= esc($stats['symbol']) ?></span>
                            </div>
                            <div class="detail-row">
                                <span class="detail-label">Jumlah Diterima (Total Received)</span>
                                <span class="detail-val text-success"><?= number_format($addrDetails['received'], 4) ?> <?= esc($stats['symbol']) ?></span>
                            </div>
                            <div class="detail-row">
                                <span class="detail-label">Jumlah Dihantar (Total Sent)</span>
                                <span class="detail-val text-danger"><?= number_format($addrDetails['sent'], 4) ?> <?= esc($stats['symbol']) ?></span>
                            </div>
                        </div>
                    </div>

                    <!-- Address Transaction History -->
                    <div class="card list-card">
                        <div class="card-header">
                            <h3>Sejarah Transaksi Alamat (<?= number_format($totalAddressTxs) ?> Rekod)</h3>
                            <div class="pagination-controls" style="display: flex; align-items: center; gap: 1rem;">
                                <!-- Limit Selector -->
                                <label style="font-size: 0.85rem; color: var(--text-muted); display: flex; align-items: center; gap: 0.3rem;">Tunjuk:
                                    <select onchange="location = '/address/<?= esc($addrParam) ?>?limit=' + this.value + '&page=1'" 
                                            style="background: var(--bg-dark); color: #fff; border: 1px solid var(--border-color); border-radius: 4px; padding: 0.2rem 0.5rem; font-family: var(--font-heading); outline: none; cursor: pointer;">
                                        <option value="10" <?= $limit === 10 ? 'selected' : '' ?>>10</option>
                                        <option value="25" <?= $limit === 25 ? 'selected' : '' ?>>25</option>
                                        <option value="50" <?= $limit === 50 ? 'selected' : '' ?>>50</option>
                                    </select>
                                </label>

                                <!-- Page Selector Navigation -->
                                <div style="display: flex; gap: 0.3rem;">
                                    <?php if ($page > 1): ?>
                                        <a href="/address/<?= esc($addrParam) ?>?limit=<?= $limit ?>&page=<?= $page - 1 ?>" class="btn btn-outline" style="padding: 0.2rem 0.6rem; font-size: 0.8rem;">◀</a>
                                    <?php else: ?>
                                        <span class="btn btn-outline" style="padding: 0.2rem 0.6rem; font-size: 0.8rem; opacity: 0.4; cursor: not-allowed;">◀</span>
                                    <?php endif; ?>

                                    <span style="font-size: 0.85rem; color: var(--text-muted); align-self: center; padding: 0 0.2rem;">Halaman <?= $page ?> / <?= $totalPages ?></span>

                                    <?php if ($page < $totalPages): ?>
                                        <a href="/address/<?= esc($addrParam) ?>?limit=<?= $limit ?>&page=<?= $page + 1 ?>" class="btn btn-outline" style="padding: 0.2rem 0.6rem; font-size: 0.8rem;">▶</a>
                                    <?php else: ?>
                                        <span class="btn btn-outline" style="padding: 0.2rem 0.6rem; font-size: 0.8rem; opacity: 0.4; cursor: not-allowed;">▶</span>
                                    <?php endif; ?>
                                </div>
                            </div>
                        </div>
                        <div class="table-wrapper">
                            <table>
                                <thead>
                                    <tr>
                                        <th>TxID</th>
                                        <th>Tinggi Blok</th>
                                        <th>Masa</th>
                                        <th>Jenis</th>
                                        <th>Amaun Bersih (Net)</th>
                                    </tr>
                                </thead>
                                <tbody>
                                    <?php if (empty($addrTxs)): ?>
                                        <tr>
                                            <td colspan="5" class="text-muted text-center">Tiada transaksi dijumpai untuk alamat ini.</td>
                                        </tr>
                                    <?php else: ?>
                                        <?php foreach ($addrTxs as $tx): 
                                            // Calculate received in this transaction for this address
                                            $stmtRecvVal = $db->prepare("SELECT SUM(value) FROM vout WHERE txid = ? AND address = ?");
                                            $stmtRecvVal->execute([$tx['txid'], $addrDetails['address']]);
                                            $receivedVal = (float)($stmtRecvVal->fetchColumn() ?? 0.0);

                                            // Calculate sent in this transaction for this address
                                            $stmtSentVal = $db->prepare("
                                                SELECT SUM(vout.value) 
                                                FROM vin 
                                                INNER JOIN vout ON vin.prev_txid = vout.txid AND vin.prev_vout = vout.n 
                                                WHERE vin.txid = ? AND vout.address = ?
                                            ");
                                            $stmtSentVal->execute([$tx['txid'], $addrDetails['address']]);
                                            $sentVal = (float)($stmtSentVal->fetchColumn() ?? 0.0);

                                            $netVal = $receivedVal - $sentVal;
                                            
                                            if ($netVal > 0.00000001) {
                                                $badge = '<span class="badge badge-unspent">IN</span>';
                                                $class = 'text-success';
                                                $amtText = '+' . number_format($netVal, 4);
                                            } elseif ($netVal < -0.00000001) {
                                                $badge = '<span class="badge badge-spent">OUT</span>';
                                                $class = 'text-danger';
                                                $amtText = '-' . number_format(abs($netVal), 4);
                                            } else {
                                                // Neutral (e.g. transfer to self or no balance net movement)
                                                $badge = '<span class="badge badge-coinbase">SELF</span>';
                                                $class = 'text-muted';
                                                $amtText = '0.0000';
                                            }
                                            ?>
                                            <tr>
                                                <td><a href="/tx/<?= esc($tx['txid']) ?>" class="btn-link text-hash"><?= esc($tx['txid']) ?></a></td>
                                                <td><a href="/block/<?= $tx['blockheight'] ?>" class="btn-link"><?= esc($tx['blockheight']) ?></a></td>
                                                <td><?= date('Y-m-d H:i:s', (int)$tx['time']) ?></td>
                                                <td><?= $badge ?></td>
                                                <td class="<?= $class ?> font-mono"><strong><?= $amtText ?> <?= esc($stats['symbol']) ?></strong></td>
                                            </tr>
                                        <?php endforeach; ?>
                                    <?php endif; ?>
                                </tbody>
                            </table>
                        </div>
                    </div>
                </div>
            <?php endif; ?>

        <?php elseif ($view === 'richlist'): ?>
            <!-- Richlist View -->
            <?php
            $richlist = getRichlist($db);
            ?>
            <div class="container">
                <div class="card list-card">
                    <div class="card-header">
                        <h2>Top Alamat Kaya (Richlist)</h2>
                        <span class="badge">Top 50</span>
                    </div>
                    <div class="table-wrapper">
                        <table>
                            <thead>
                                <tr>
                                    <th>Pangkat</th>
                                    <th>Alamat Dompet</th>
                                    <th>Baki (Balance)</th>
                                    <th>Jumlah Diterima</th>
                                    <th>Jumlah Dihantar</th>
                                </tr>
                            </thead>
                            <tbody>
                                <?php if (empty($richlist)): ?>
                                    <tr>
                                        <td colspan="5" class="text-muted text-center">Tiada alamat dengan baki positif ditemui. Pastikan sync.php telah dijalankan.</td>
                                    </tr>
                                <?php else:
                                    $rank = 1;
                                    foreach ($richlist as $row): ?>
                                        <tr>
                                            <td><strong>#<?= $rank++ ?></strong></td>
                                            <td><a href="/address/<?= esc($row['address']) ?>" class="btn-link text-hash"><?= esc($row['address']) ?></a></td>
                                            <td class="highlight-val"><?= number_format($row['balance'], 4) ?> <?= esc($stats['symbol']) ?></td>
                                            <td class="text-success"><?= number_format($row['received'], 4) ?> <?= esc($stats['symbol']) ?></td>
                                            <td class="text-danger"><?= number_format($row['sent'], 4) ?> <?= esc($stats['symbol']) ?></td>
                                        </tr>
                                    <?php endforeach;
                                endif; ?>
                            </tbody>
                        </table>
                    </div>
                </div>
            </div>
        <?php endif; ?>

    </main>

    <!-- Footer -->
    <footer class="footer">
        <div class="footer-container">
            <p>&copy; <?= date('Y') ?> AyuCoin Explorer. Dibina menggunakan PHP + SQLite3 + Three.js.</p>
            <p class="footer-sub text-muted">Daemon Status: <span class="status-indicator"></span> Aktif (DEMO: <?= DEMO_MODE ? 'Ya' : 'Tidak' ?>)</p>
        </div>
    </footer>

    <!-- Three.js Visualizer initialization & interactive scripts -->
    <?php if ($view === 'dashboard'): ?>
        <script src="/assets/js/blockchain-viz.js?v=<?= time() ?>"></script>
    <?php endif; ?>
    <script src="/assets/js/explorer.js?v=<?= time() ?>"></script>
</body>
</html>
