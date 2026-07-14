<?php
/**
 * Frontend Controller and Router for AyuCoin Blockchain Explorer
 */

declare(strict_types=1);

require_once __DIR__ . '/config.php';
require_once __DIR__ . '/lang.php';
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
} elseif (($parts[0] ?? '') === 'harga') {
    $view = 'harga';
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
    <link rel="stylesheet" href="/assets/css/style.css?v=<?= time() ?>">
    <script src="https://cdn.jsdelivr.net/npm/chart.js" crossorigin="anonymous" referrerpolicy="no-referrer"></script>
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
            
            <nav class="nav-links" style="display: flex; align-items: center; gap: 1rem;">
                <a href="/" class="<?= $view === 'dashboard' ? 'active' : '' ?>"><?= __('dashboard') ?></a>
                <a href="/richlist" class="<?= $view === 'richlist' ? 'active' : '' ?>"><?= __('richlist') ?></a>
                
                <!-- Language Selector -->
                <div class="lang-selector" style="display: flex; gap: 0.3rem; margin-left: 0.5rem;">
                    <a href="<?= getLangUrl('bm') ?>" class="btn-lang <?= $currentLang === 'bm' ? 'active' : '' ?>" 
                       style="padding: 0.2rem 0.5rem; font-size: 0.75rem; border-radius: 4px; border: 1px solid <?= $currentLang === 'bm' ? 'var(--primary-color)' : 'var(--border-color)' ?>; color: <?= $currentLang === 'bm' ? '#fff' : 'var(--text-muted)' ?>; background: <?= $currentLang === 'bm' ? 'rgba(0, 242, 254, 0.15)' : 'transparent' ?>; text-decoration: none; font-family: var(--font-heading); font-weight: bold; cursor: pointer;">BM</a>
                    <a href="<?= getLangUrl('en') ?>" class="btn-lang <?= $currentLang === 'en' ? 'active' : '' ?>" 
                       style="padding: 0.2rem 0.5rem; font-size: 0.75rem; border-radius: 4px; border: 1px solid <?= $currentLang === 'en' ? 'var(--primary-color)' : 'var(--border-color)' ?>; color: <?= $currentLang === 'en' ? '#fff' : 'var(--text-muted)' ?>; background: <?= $currentLang === 'en' ? 'rgba(0, 242, 254, 0.15)' : 'transparent' ?>; text-decoration: none; font-family: var(--font-heading); font-weight: bold; cursor: pointer;">EN</a>
                </div>
            </nav>

            <form action="/" method="get" class="search-form">
                <input type="text" name="q" placeholder="<?= esc(__('search_placeholder')) ?>" required 
                       value="<?= isset($searchError) ? esc($searchQuery) : '' ?>">
                <button type="submit"><?= esc(__('search_btn')) ?></button>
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
                    <h1><?= esc(__('visualizer_title')) ?></h1>
                    <p><?= esc(__('visualizer_sub')) ?></p>
                </div>
            </section>

            <div class="container">
                <!-- Stats Row -->
                <section class="stats-grid">
                    <div class="stat-card">
                        <div class="stat-icon">🌐</div>
                        <div class="stat-info">
                            <span class="stat-label"><?= esc(__('node_connections')) ?></span>
                            <span class="stat-value" id="stat-connections"><?= esc($stats['connections']) ?></span>
                        </div>
                    </div>
                    <div class="stat-card">
                        <div class="stat-icon">⚒️</div>
                        <div class="stat-info">
                            <span class="stat-label"><?= esc(__('difficulty_pos_pow')) ?></span>
                            <span class="stat-value" style="font-size: 1.1rem; line-height: 1.3;">
                                PoS: <?= number_format($stats['difficulty_pos'] ?? 0, 5) ?><br>
                                PoW: <?= number_format($stats['difficulty_pow'] ?? 0, 5) ?>
                            </span>
                        </div>
                    </div>
                    <div class="stat-card">
                        <div class="stat-icon">⚖️</div>
                        <div class="stat-info">
                            <span class="stat-label"><?= esc(__('stake_weight')) ?></span>
                            <span class="stat-value"><?= number_format($stats['netstakeweight']) ?></span>
                        </div>
                    </div>
                    <div class="stat-card">
                        <div class="stat-icon">🪙</div>
                        <div class="stat-info">
                            <span class="stat-label"><?= esc(__('coin_supply')) ?></span>
                            <span class="stat-value" style="font-size: 1.1rem; line-height: 1.3;">
                                <?= number_format($stats['supply'], 2) ?> / <?= number_format(TOTAL_SUPPLY) ?><br>
                                <span style="font-size: 0.9rem; color: var(--primary-color);">
                                    <?= number_format(($stats['supply'] / TOTAL_SUPPLY) * 100, 2) ?>% <?= esc(__('minted_percent')) ?>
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
                            <h2><?= esc(__('recent_blocks')) ?></h2>
                            <span class="badge">Live</span>
                        </div>
                        <div class="table-wrapper">
                            <table>
                                <thead>
                                    <tr>
                                        <th><?= esc(__('height')) ?></th>
                                        <th><?= esc(__('hash')) ?></th>
                                        <th><?= esc(__('time')) ?></th>
                                        <th><?= esc(__('txid')) ?></th>
                                        <th><?= esc(__('size_kb')) ?></th>
                                    </tr>
                                </thead>
                                <tbody id="latest-blocks-table">
                                    <?php
                                    $stmt = $db->query("SELECT * FROM blocks ORDER BY height DESC LIMIT 10");
                                    $blocks = $stmt->fetchAll();
                                    if (empty($blocks)): ?>
                                        <tr>
                                            <td colspan="5" class="text-muted text-center"><?= esc(__('no_block_data')) ?></td>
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
                            <h2><?= esc(__('recent_txs')) ?></h2>
                        </div>
                        <div class="table-wrapper">
                            <table>
                                <thead>
                                    <tr>
                                        <th><?= esc(__('txid')) ?></th>
                                        <th><?= esc(__('time')) ?></th>
                                        <th><?= esc(__('amount_mint')) ?></th>
                                        <th><?= esc(__('fee')) ?></th>
                                    </tr>
                                </thead>
                                <tbody id="latest-tx-table">
                                    <?php
                                    $stmt = $db->query("SELECT * FROM transactions ORDER BY time DESC LIMIT 10");
                                    $txs = $stmt->fetchAll();
                                    if (empty($txs)): ?>
                                        <tr>
                                            <td colspan="4" class="text-muted text-center"><?= esc(__('no_tx_data')) ?></td>
                                        </tr>
                                    <?php else:
                                        foreach ($txs as $t): ?>
                                            <tr>
                                                <td><a href="/tx/<?= esc($t['txid']) ?>" class="btn-link" title="<?= esc($t['txid']) ?>"><?= esc(substr($t['txid'], 0, 16)) ?>...</a></td>
                                                <td><?= date('Y-m-d H:i:s', (int)$t['time']) ?></td>
                                                <td><?= number_format($t['total_out'], 4) ?> <?= esc($stats['symbol']) ?></td>
                                                <td><?= number_format($t['fee'], 8) ?> <?= esc($stats['symbol']) ?></td>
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
                    <h2><?= esc(__('error')) ?></h2>
                    <p><?= esc($blockDetails['error']) ?></p>
                    <a href="/" class="btn"><?= esc(__('back_to_dashboard')) ?></a>
                </div>
            <?php else: ?>
                <div class="container">
                    <div class="card detail-card">
                        <div class="card-header">
                            <h2><?= esc(__('block_info')) ?> #<?= esc($blockDetails['height']) ?></h2>
                            <div class="block-navigation">
                                <?php if ($blockDetails['height'] > 0): ?>
                                    <a href="/block/<?= $blockDetails['height'] - 1 ?>" class="btn btn-outline" style="padding: 0.4rem 0.8rem; font-size: 0.9rem; margin-right: 0.3rem;">◀ Prev</a>
                                <?php endif; ?>
                                <?php if ($blockDetails['height'] < $stats['height']): ?>
                                    <a href="/block/<?= $blockDetails['height'] + 1 ?>" class="btn btn-outline" style="padding: 0.4rem 0.8rem; font-size: 0.9rem; margin-right: 0.8rem;">Next ▶</a>
                                <?php endif; ?>
                                <a href="/" class="btn btn-outline" style="padding: 0.4rem 1.2rem; font-size: 0.9rem;"><?= esc(__('back')) ?></a>
                            </div>
                        </div>
                        
                        <div class="detail-grid">
                            <div class="detail-row">
                                <span class="detail-label"><?= esc(__('block_hash')) ?></span>
                                <span class="detail-val text-hash"><?= esc($blockDetails['hash']) ?></span>
                            </div>
                            <div class="detail-row">
                                <span class="detail-label"><?= esc(__('height')) ?></span>
                                <span class="detail-val"><?= esc($blockDetails['height']) ?></span>
                            </div>
                            <div class="detail-row">
                                <span class="detail-label"><?= esc(__('time')) ?></span>
                                <span class="detail-val"><?= date('Y-m-d H:i:s', (int)$blockDetails['time']) ?> (<?= esc($blockDetails['time']) ?>)</span>
                            </div>
                            <div class="detail-row">
                                <span class="detail-label"><?= esc(__('difficulty')) ?></span>
                                <span class="detail-val"><?= number_format($blockDetails['difficulty'], 6) ?></span>
                            </div>
                            <div class="detail-row">
                                <span class="detail-label"><?= esc(__('size')) ?></span>
                                <span class="detail-val"><?= number_format($blockDetails['size']) ?> bait (<?= number_format($blockDetails['size'] / 1024, 2) ?> KB)</span>
                            </div>
                            <div class="detail-row">
                                <span class="detail-label"><?= esc(__('recent_txs')) ?></span>
                                <span class="detail-val"><?= esc($blockDetails['tx_count']) ?></span>
                            </div>
                        </div>
                    </div>

                    <!-- Transactions inside the block -->
                    <div class="card list-card">
                        <div class="card-header">
                            <h3><?= esc(__('block_txs')) ?></h3>
                        </div>
                        <div class="table-wrapper">
                            <table>
                                <thead>
                                    <tr>
                                        <th><?= esc(__('txid')) ?></th>
                                        <th><?= esc(__('total_out')) ?></th>
                                        <th><?= esc(__('fee')) ?></th>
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
                    <h2><?= esc(__('error')) ?></h2>
                    <p><?= esc($txDetails['error']) ?></p>
                    <a href="/" class="btn"><?= esc(__('back_to_dashboard')) ?></a>
                </div>
            <?php else: ?>
                <div class="container">
                    <div class="card detail-card">
                        <div class="card-header">
                            <h2><?= esc(__('tx_details')) ?></h2>
                            <a href="/block/<?= $txDetails['blockheight'] ?>" class="btn btn-outline"><?= esc(__('block_info')) ?> #<?= esc($txDetails['blockheight']) ?></a>
                        </div>
                        
                        <div class="detail-grid">
                            <div class="detail-row">
                                <span class="detail-label">TxID</span>
                                <span class="detail-val text-hash"><?= esc($txDetails['txid']) ?></span>
                            </div>
                            <div class="detail-row">
                                <span class="detail-label"><?= esc(__('height')) ?></span>
                                <span class="detail-val"><a href="/block/<?= $txDetails['blockheight'] ?>" class="btn-link"><?= esc($txDetails['blockheight']) ?></a></span>
                            </div>
                            <div class="detail-row">
                                <span class="detail-label"><?= esc(__('time')) ?></span>
                                <span class="detail-val"><?= date('Y-m-d H:i:s', (int)$txDetails['time']) ?></span>
                            </div>
                            <div class="detail-row">
                                <span class="detail-label"><?= esc(__('total_out')) ?></span>
                                <span class="detail-val highlight-val"><?= number_format($txDetails['total_out'], 4) ?> <?= esc($stats['symbol']) ?></span>
                            </div>
                            <div class="detail-row">
                                <span class="detail-label"><?= esc(__('fee_paid')) ?></span>
                                <span class="detail-val"><?= number_format($txDetails['fee'], 8) ?> <?= esc($stats['symbol']) ?></span>
                            </div>
                        </div>
                    </div>

                    <!-- Inputs & Outputs Details -->
                    <div class="tx-io-columns">
                        <!-- Inputs -->
                        <div class="card io-card">
                            <div class="card-header font-secondary">
                                <h3><?= esc(__('inputs')) ?></h3>
                            </div>
                            <div class="io-list">
                                <?php if (empty($txDetails['inputs'])): ?>
                                    <div class="io-item text-muted"><?= esc(__('coinbase_tx')) ?></div>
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
                                                    <span class="text-muted font-mono" style="font-size:0.8rem;">(from tx <?= esc(substr($in['prev_txid'],0,8)) ?>...)</span>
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
                                <h3><?= esc(__('outputs')) ?></h3>
                            </div>
                            <div class="io-list">
                                <?php foreach ($txDetails['outputs'] as $out): ?>
                                    <div class="io-item">
                                        <div class="io-address">
                                            <?php if ($out['address']): ?>
                                                <a href="/address/<?= esc($out['address']) ?>" class="btn-link text-hash"><?= esc($out['address']) ?></a>
                                            <?php else: ?>
                                                <span class="text-muted"><?= esc(__('address_not_recognized')) ?></span>
                                            <?php endif; ?>
                                        </div>
                                        <div class="io-value">
                                            <?= number_format((float)$out['value'], 4) ?> <?= esc($stats['symbol']) ?>
                                            <?php if ($out['spent_txid']): ?>
                                                <span class="badge badge-spent" title="Spent in transaction <?= esc($out['spent_txid']) ?>"><?= esc(__('spent')) ?></span>
                                            <?php else: ?>
                                                <span class="badge badge-unspent"><?= esc(__('unspent')) ?></span>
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
                    <h2><?= esc(__('error')) ?></h2>
                    <p><?= esc($addrDetails['error']) ?></p>
                    <a href="/" class="btn"><?= esc(__('back_to_dashboard')) ?></a>
                </div>
            <?php else: ?>
                <div class="container">
                    <div class="card detail-card">
                        <div class="card-header">
                            <h2><?= esc(__('address_details')) ?>: <?= esc($addrDetails['address']) ?></h2>
                            <a href="/" class="btn btn-outline"><?= esc(__('back')) ?></a>
                        </div>
                        
                        <div class="detail-grid">
                            <div class="detail-row">
                                <span class="detail-label"><?= esc(__('balance')) ?></span>
                                <span class="detail-val highlight-val"><?= number_format($addrDetails['balance'], 4) ?> <?= esc($stats['symbol']) ?></span>
                            </div>
                            <div class="detail-row">
                                <span class="detail-label"><?= esc(__('total_received')) ?></span>
                                <span class="detail-val text-success"><?= number_format($addrDetails['received'], 4) ?> <?= esc($stats['symbol']) ?></span>
                            </div>
                            <div class="detail-row">
                                <span class="detail-label"><?= esc(__('total_sent')) ?></span>
                                <span class="detail-val text-danger"><?= number_format($addrDetails['sent'], 4) ?> <?= esc($stats['symbol']) ?></span>
                            </div>
                        </div>
                    </div>

                    <!-- Address Transaction History -->
                    <div class="card list-card">
                        <div class="card-header">
                            <h3><?= esc(__('address_history')) ?> (<?= number_format($totalAddressTxs) ?> <?= esc(__('records')) ?>)</h3>
                            <div class="pagination-controls" style="display: flex; align-items: center; gap: 1rem;">
                                <!-- Limit Selector -->
                                <label style="font-size: 0.85rem; color: var(--text-muted); display: flex; align-items: center; gap: 0.3rem;"><?= esc(__('show')) ?>:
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

                                    <span style="font-size: 0.85rem; color: var(--text-muted); align-self: center; padding: 0 0.2rem;"><?= esc(__('page')) ?> <?= $page ?> / <?= $totalPages ?></span>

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
                                        <th><?= esc(__('txid')) ?></th>
                                        <th><?= esc(__('height')) ?></th>
                                        <th><?= esc(__('time')) ?></th>
                                        <th><?= esc(__('type')) ?></th>
                                        <th><?= esc(__('net_amount')) ?></th>
                                    </tr>
                                </thead>
                                <tbody>
                                    <?php if (empty($addrTxs)): ?>
                                        <tr>
                                            <td colspan="5" class="text-muted text-center"><?= esc(__('no_tx_address')) ?></td>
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
                        <h2><?= esc(__('richlist_title')) ?></h2>
                        <span class="badge">Top 50</span>
                    </div>
                    <div class="table-wrapper">
                        <table>
                            <thead>
                                <tr>
                                    <th><?= esc(__('rank')) ?></th>
                                    <th><?= esc(__('address')) ?></th>
                                    <th><?= esc(__('balance')) ?></th>
                                    <th><?= esc(__('total_received')) ?></th>
                                    <th><?= esc(__('total_sent')) ?></th>
                                </tr>
                            </thead>
                            <tbody>
                                <?php if (empty($richlist)): ?>
                                    <tr>
                                        <td colspan="5" class="text-muted text-center"><?= esc(__('no_richlist_data')) ?></td>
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

            <?php elseif ($view === 'harga'): ?>
            <!-- Harga (Value Calculator, Chart, & Simulator) View -->
            <?php
            $currentSupply = $stats['supply'] > 0 ? $stats['supply'] : 564917.83;
            $mintedPercent = ($currentSupply / TOTAL_SUPPLY) * 100;
            ?>
            <div class="calc-container" style="max-width: 1400px; margin: 2rem auto; padding: 0 1.5rem; display: flex; flex-direction: column; gap: 1.5rem;">
                
                <!-- Top Row: Full-width Trend Harga & Carta Pasaran Card -->
                <div class="chart-card" style="width: 100%; min-height: 200px; padding: 1.5rem; display: flex; flex-direction: column;">
                    <div class="chart-header-actions" style="margin-bottom: 1rem;">
                        <div>
                            <h3 style="font-family: var(--font-heading); font-size: 1.25rem; font-weight: 600; display: flex; align-items: center; gap: 0.5rem;">
                                📈 <?= esc(__('price_trend_title')) ?>
                            </h3>
                            <span style="font-size: 0.8rem; color: var(--text-muted);"><?= esc(__('price_history')) ?> AYU/MYR (webuy & wesell)</span>
                        </div>
                        <div class="chart-timeframe-selectors">
                            <button type="button" class="btn-timeframe" id="tf-1d" onclick="updateChartTimeframe('1D')">1D</button>
                            <button type="button" class="btn-timeframe active" id="tf-7d" onclick="updateChartTimeframe('7D')">7D</button>
                            <button type="button" class="btn-timeframe" id="tf-30d" onclick="updateChartTimeframe('30D')">30D</button>
                            <button type="button" class="btn-timeframe" id="tf-1y" onclick="updateChartTimeframe('1Y')">1Y</button>
                            <button type="button" class="btn-timeframe" id="tf-all" onclick="updateChartTimeframe('ALL')">ALL</button>
                        </div>
                    </div>

                    <div class="chart-canvas-wrapper" style="position: relative; flex-grow: 1; min-height: 200px; height: 200px; width: 100%;">
                        <canvas id="ayuPriceChart"></canvas>
                    </div>
                </div>

                <!-- Bottom Row: 2-Column Grid (Calculator & Stats) -->
                <div class="price-grid">
                    
                    <!-- Calculator Card -->
                    <div class="calc-card" style="padding: 2rem; height: 100%;">
                        <!-- Buy/Sell Tab Switches -->
                        <div class="trade-tabs-container">
                            <button type="button" id="tab-buy-btn" class="trade-tab active tab-buy" onclick="setTradeMode('buy')">
                                🟢 <?= esc(__('buy_tab')) ?>
                            </button>
                            <button type="button" id="tab-sell-btn" class="trade-tab tab-sell" onclick="setTradeMode('sell')">
                                🔴 <?= esc(__('sell_tab')) ?>
                            </button>
                        </div>

                        <div class="calc-header" style="text-align: left; margin-bottom: 1.5rem;">
                            <h2 style="font-size: 1.6rem;" id="calc-title"><?= esc(__('price_calc_title')) ?></h2>
                            <p style="font-size: 0.9rem;"><?= esc(__('price_calc_subtitle')) ?></p>
                        </div>

                        <div class="calc-interactive-box" style="gap: 1rem;">
                            <div class="calc-group">
                                <label class="calc-label" for="ayu-amount" id="amount-label"><?= esc(__('enter_ayu_amount')) ?></label>
                                <div class="calc-input-wrapper">
                                    <input type="number" id="ayu-amount" class="calc-input" value="1000" min="0" step="any" placeholder="1000">
                                    <span class="calc-input-suffix">AYU</span>
                                </div>
                            </div>

                            <div class="calc-presets">
                                <button type="button" class="btn-preset" onclick="setAyuAmount(100)">100 AYU</button>
                                <button type="button" class="btn-preset" onclick="setAyuAmount(1000)">1,000 AYU</button>
                                <button type="button" class="btn-preset" onclick="setAyuAmount(10000)">10,000 AYU</button>
                                <button type="button" class="btn-preset" onclick="setAyuAmount(<?= $currentSupply ?>)">All Issued</button>
                            </div>

                            <!-- Calculation Results for both webuy and wesell -->
                            <div class="calc-results" style="margin-top: 1rem; padding: 1rem; display: flex; flex-direction: column; gap: 1rem;">
                                <!-- webuy Results -->
                                <div style="background: rgba(16, 185, 129, 0.05); border: 1px solid rgba(16, 185, 129, 0.15); padding: 0.75rem; border-radius: 8px;">
                                    <div style="display: flex; justify-content: space-between; align-items: center; margin-bottom: 0.5rem;">
                                        <span style="font-weight: 700; color: var(--success-color); font-size: 0.95rem;">🟢 WEBUY</span>
                                        <span class="calc-result-value highlight" id="result-btc-webuy" style="color: var(--success-color); font-size: 1.1rem;">0.00000000 BTC</span>
                                    </div>
                                    <div style="display: flex; justify-content: space-between; font-size: 0.85rem;">
                                        <span style="color: var(--text-muted);">USD: <strong id="result-usd-webuy" style="color: #fff;">$0.00</strong></span>
                                        <span style="color: var(--text-muted);">MYR: <strong id="result-myr-webuy" style="color: #fff;">RM 0.00</strong></span>
                                    </div>
                                </div>
                                
                                <!-- wesell Results -->
                                <div style="background: rgba(239, 68, 68, 0.05); border: 1px solid rgba(239, 68, 68, 0.15); padding: 0.75rem; border-radius: 8px;">
                                    <div style="display: flex; justify-content: space-between; align-items: center; margin-bottom: 0.5rem;">
                                        <span style="font-weight: 700; color: var(--danger-color); font-size: 0.95rem;">🔴 WESELL</span>
                                        <span class="calc-result-value highlight" id="result-btc-wesell" style="color: var(--danger-color); font-size: 1.1rem;">0.00000000 BTC</span>
                                    </div>
                                    <div style="display: flex; justify-content: space-between; font-size: 0.85rem;">
                                        <span style="color: var(--text-muted);">USD: <strong id="result-usd-wesell" style="color: #fff;">$0.00</strong></span>
                                        <span style="color: var(--text-muted);">MYR: <strong id="result-myr-wesell" style="color: #fff;">RM 0.00</strong></span>
                                    </div>
                                </div>
                            </div>

                            <!-- Simulator Action Button -->
                            <button type="button" id="trade-action-btn" class="btn-trade-execute buy" onclick="executeSimulatedTrade()">
                                <?= esc(__('buy_tab')) ?> AYU
                            </button>
                            
                            <div style="display: flex; justify-content: space-between; align-items: center; font-size: 0.8rem; color: var(--text-muted); margin-top: 0.5rem;">
                                <span><?= esc(__('live_btc_price')) ?>:</span>
                                <span id="live-btc-price" style="font-family: var(--font-mono); font-weight: 500;">Loading...</span>
                            </div>
                        </div>
                    </div>

                    <!-- Backing Statistics Box -->
                    <div class="calc-stats-box" style="background: var(--bg-card); border: 1px solid var(--border-color); padding: 2rem; border-radius: 16px; height: 100%;">
                        <h3 class="calc-stats-title" style="margin-bottom: 1.25rem;">📊 <?= esc(__('backing_stats')) ?></h3>
                        
                        <div class="calc-stat-item" style="padding: 0.5rem 0; border-bottom: 1px solid rgba(255,255,255,0.03);">
                            <span class="calc-stat-label"><?= esc(__('backing_pool')) ?></span>
                            <span class="calc-stat-value text-buy">0.4900 BTC</span>
                        </div>
                        <div class="calc-stat-item" style="padding: 0.5rem 0; border-bottom: 1px solid rgba(255,255,255,0.03);">
                            <span class="calc-stat-label"><?= esc(__('max_supply')) ?></span>
                            <span class="calc-stat-value"><?= number_format(TOTAL_SUPPLY) ?> AYU</span>
                        </div>
                        <div class="calc-stat-item" style="padding: 0.5rem 0; border-bottom: 1px solid rgba(255,255,255,0.03);">
                            <span class="calc-stat-label"><?= esc(__('minted_current')) ?></span>
                            <span class="calc-stat-value"><?= number_format($currentSupply, 2) ?> AYU</span>
                        </div>
                        <div class="calc-stat-item" style="padding: 0.5rem 0; border-bottom: 1px solid rgba(255,255,255,0.03);">
                            <span class="calc-stat-label"><?= esc(__('minted_percentage')) ?></span>
                            <span class="calc-stat-value" style="color: var(--primary-color);"><?= number_format($mintedPercent, 2) ?>%</span>
                        </div>
                        <div class="calc-stat-item" style="padding: 0.5rem 0; border-bottom: 1px solid rgba(255,255,255,0.03);">
                            <span class="calc-stat-label">1 AYU (webuy)</span>
                            <span class="calc-stat-value" style="color: var(--accent-color);">0.00000068 BTC</span>
                        </div>
                        <div class="calc-stat-item" style="padding: 0.5rem 0; border-bottom: 1px solid rgba(255,255,255,0.03);">
                            <span class="calc-stat-label">1 AYU (wesell)</span>
                            <span class="calc-stat-value" style="color: var(--secondary-color);"><?= number_format(0.49 / $currentSupply, 8) ?> BTC</span>
                        </div>
                    </div>
                </div>

                <!-- Bottom Row: Recent Market Trades (Simulated Live Suapan) -->
                <div class="card list-card" style="margin-top: 1.5rem;">
                    <div class="card-header" style="display: flex; justify-content: space-between; align-items: center;">
                        <h3>🔄 <?= esc(__('recent_trades')) ?></h3>
                        <span class="badge" style="background: rgba(0, 242, 254, 0.15); color: var(--primary-color); border: 1px solid rgba(0, 242, 254, 0.3);">LIVE FEED</span>
                    </div>
                    <div class="table-wrapper">
                        <table class="trade-table">
                            <thead>
                                <tr>
                                    <th>TX HASH</th>
                                    <th><?= esc(__('trade_type')) ?></th>
                                    <th><?= esc(__('trade_amount')) ?></th>
                                    <th>VALUE (BTC)</th>
                                    <th>VALUE (USD / MYR)</th>
                                    <th><?= esc(__('trade_time')) ?></th>
                                </tr>
                            </thead>
                            <tbody id="live-trades-body">
                                <!-- Populated dynamically by JavaScript -->
                            </tbody>
                        </table>
                    </div>
                </div>
            </div>

            <!-- Client side Calculator, Charting & Trading script -->
            <script>
                const MAX_SUPPLY = 720000;
                const CURRENT_SUPPLY = <?= (float)$currentSupply ?>;
                const BACKING_BTC = 0.49;

                // Live values
                let btcUsdPrice = 64670;
                let btcMyrPrice = 263726;
                let tradeMode = 'buy'; // 'buy' or 'sell'
                let chartInstance = null;
                let activeTimeframe = '7D';

                // DOM Elements
                const ayuInput = document.getElementById('ayu-amount');
                const resultBtcWebuy = document.getElementById('result-btc-webuy');
                const resultUsdWebuy = document.getElementById('result-usd-webuy');
                const resultMyrWebuy = document.getElementById('result-myr-webuy');
                const resultBtcWesell = document.getElementById('result-btc-wesell');
                const resultUsdWesell = document.getElementById('result-usd-wesell');
                const resultMyrWesell = document.getElementById('result-myr-wesell');
                const liveBtcLabel = document.getElementById('live-btc-price');
                const tabBuyBtn = document.getElementById('tab-buy-btn');
                const tabSellBtn = document.getElementById('tab-sell-btn');
                const tradeActionBtn = document.getElementById('trade-action-btn');

                // Toggle Trade Mode (Buy/Sell)
                function setTradeMode(mode) {
                    tradeMode = mode;
                    if (mode === 'buy') {
                        tabBuyBtn.classList.add('active');
                        tabSellBtn.classList.remove('active');
                        tradeActionBtn.className = 'btn-trade-execute buy';
                        tradeActionBtn.textContent = '<?= esc(__('buy_tab')) ?> AYU';
                    } else {
                        tabSellBtn.classList.add('active');
                        tabBuyBtn.classList.remove('active');
                        tradeActionBtn.className = 'btn-trade-execute sell';
                        tradeActionBtn.textContent = '<?= esc(__('sell_tab')) ?> AYU';
                    }
                    calculate();
                }

                // Preset amount helper
                function setAyuAmount(amount) {
                    ayuInput.value = parseFloat(amount.toFixed(4));
                    calculate();
                }

                // Main value calculator for both webuy and wesell
                function calculate() {
                    const amount = parseFloat(ayuInput.value) || 0;

                    // webuy Calculations (Max Supply)
                    const rateWebuy = BACKING_BTC / MAX_SUPPLY;
                    const btcWebuy = amount * rateWebuy;
                    const satoshisWebuy = Math.round(btcWebuy * 100000000);
                    const usdWebuy = btcWebuy * btcUsdPrice;
                    const myrWebuy = btcWebuy * btcMyrPrice;

                    // wesell Calculations (Current Supply)
                    const rateWesell = BACKING_BTC / CURRENT_SUPPLY;
                    const btcWesell = amount * rateWesell;
                    const satoshisWesell = Math.round(btcWesell * 100000000);
                    const usdWesell = btcWesell * btcUsdPrice;
                    const myrWesell = btcWesell * btcMyrPrice;

                    // Update webuy DOM
                    resultBtcWebuy.textContent = `${btcWebuy.toFixed(8)} BTC (${satoshisWebuy.toLocaleString()} Satoshis)`;
                    resultUsdWebuy.textContent = `$${usdWebuy.toLocaleString(undefined, {minimumFractionDigits: 2, maximumFractionDigits: 4})} USD`;
                    resultMyrWebuy.textContent = `RM ${myrWebuy.toLocaleString(undefined, {minimumFractionDigits: 2, maximumFractionDigits: 4})} MYR`;

                    // Update wesell DOM
                    resultBtcWesell.textContent = `${btcWesell.toFixed(8)} BTC (${satoshisWesell.toLocaleString()} Satoshis)`;
                    resultUsdWesell.textContent = `$${usdWesell.toLocaleString(undefined, {minimumFractionDigits: 2, maximumFractionDigits: 4})} USD`;
                    resultMyrWesell.textContent = `RM ${myrWesell.toLocaleString(undefined, {minimumFractionDigits: 2, maximumFractionDigits: 4})} MYR`;
                }

                // Fetch BTC price and update calculator
                async function fetchPrices() {
                    try {
                        const response = await fetch('https://api.coingecko.com/api/v3/simple/price?ids=bitcoin&vs_currencies=usd,myr');
                        if (!response.ok) throw new Error();
                        const data = await response.json();
                        if (data.bitcoin && data.bitcoin.usd && data.bitcoin.myr) {
                            btcUsdPrice = parseFloat(data.bitcoin.usd);
                            btcMyrPrice = parseFloat(data.bitcoin.myr);
                        }
                    } catch (e) {
                        try {
                            const response = await fetch('https://blockchain.info/ticker');
                            const data = await response.json();
                            if (data.USD && data.USD.last) {
                                btcUsdPrice = parseFloat(data.USD.last);
                                btcMyrPrice = btcUsdPrice * 4.72;
                            }
                        } catch (err) {
                            // keeps fallback values
                        }
                    }
                    liveBtcLabel.textContent = `1 BTC = $${btcUsdPrice.toLocaleString(undefined, {minimumFractionDigits: 2})} USD / RM ${btcMyrPrice.toLocaleString(undefined, {minimumFractionDigits: 2})} MYR`;
                    calculate();
                }

                // Execute trade button handler (Simulated alert)
                function executeSimulatedTrade() {
                    const amount = parseFloat(ayuInput.value) || 0;
                    if (amount <= 0) return;
                    
                    const rate = BACKING_BTC / (tradeMode === 'buy' ? MAX_SUPPLY : CURRENT_SUPPLY);
                    const btcValue = amount * rate;
                    const usdValue = btcValue * btcUsdPrice;
                    
                    // Generate a simulated transaction immediately and insert it into the feed
                    addSimulatedTrade(tradeMode.toUpperCase(), amount, btcValue, usdValue);
                    calculate();
                }

                // Timeframe button toggles
                function updateChartTimeframe(tf) {
                    activeTimeframe = tf;
                    document.querySelectorAll('.btn-timeframe').forEach(btn => btn.classList.remove('active'));
                    
                    let btnId = 'tf-7d';
                    if (tf === '1D') btnId = 'tf-1d';
                    else if (tf === '30D') btnId = 'tf-30d';
                    else if (tf === '1Y') btnId = 'tf-1y';
                    else if (tf === 'ALL') btnId = 'tf-all';
                    
                    document.getElementById(btnId).classList.add('active');
                    loadChartData();
                }

                // Calculate AYU historical prices from BTC price history for both lines
                // Load and draw chart with 2 lines from local API
                async function loadChartData() {
                    try {
                        const response = await fetch(`/api.php?action=chart&timeframe=${activeTimeframe}`);
                        if (!response.ok) throw new Error();
                        const data = await response.json();
                        renderChart(data.labels, data.webuy, data.wesell);
                    } catch (e) {
                        console.warn("Failing back to client-side mock trend chart.");
                        // Generate mock trend chart starting from current AYU price
                        const currentAyuPrice = btcMyrPrice * (BACKING_BTC / CURRENT_SUPPLY);
                        let pointsCount = 30;
                        if (activeTimeframe === '1D') pointsCount = 24;
                        else if (activeTimeframe === '7D') pointsCount = 7;
                        else if (activeTimeframe === '1Y') pointsCount = 12;
                        else if (activeTimeframe === 'ALL') pointsCount = 50;

                        let tempPrice = currentAyuPrice * 0.9;
                        let now = Date.now();
                        let timeGap = 24 * 3600 * 1000;
                        if (activeTimeframe === '1D') timeGap = 3600 * 1000;
                        else if (activeTimeframe === '1Y') timeGap = 30 * 24 * 3600 * 1000;
                        else if (activeTimeframe === 'ALL') timeGap = 60 * 24 * 3600 * 1000;

                        const mockLabels = [];
                        const mockWebuy = [];
                        const mockWesell = [];
                        
                        const rateWebuy = BACKING_BTC / MAX_SUPPLY;
                        const rateWesell = BACKING_BTC / CURRENT_SUPPLY;
                        const ratio = rateWebuy / rateWesell;

                        for (let i = pointsCount; i >= 0; i--) {
                            tempPrice += (Math.random() - 0.48) * (currentAyuPrice * 0.03); // slight upward bias
                            const date = new Date(now - (i * timeGap));
                            
                            let label = '';
                            if (activeTimeframe === '1D') {
                                label = date.toLocaleTimeString(undefined, {hour: '2-digit', minute:'2-digit'});
                            } else if (activeTimeframe === '7D' || activeTimeframe === '30D') {
                                label = date.toLocaleDateString(undefined, {month: 'short', day: 'numeric'});
                            } else {
                                label = date.toLocaleDateString(undefined, {year: '2-digit', month: 'short'});
                            }
                            
                            mockLabels.push(label);
                            mockWesell.push(parseFloat(tempPrice.toFixed(4)));
                            mockWebuy.push(parseFloat((tempPrice * ratio).toFixed(4)));
                        }
                        renderChart(mockLabels, mockWebuy, mockWesell);
                    }
                }

                // Render Chart.js line graph with 2 lines (webuy & wesell)
                function renderChart(labels, dataPointsWebuy, dataPointsWesell) {
                    const ctx = document.getElementById('ayuPriceChart').getContext('2d');
                    
                    if (chartInstance) {
                        chartInstance.destroy();
                    }

                    chartInstance = new Chart(ctx, {
                        type: 'line',
                        data: {
                            labels: labels,
                            datasets: [
                                {
                                    label: 'webuy (MYR)',
                                    data: dataPointsWebuy,
                                    borderColor: '#10b981', // green for webuy
                                    borderWidth: 3,
                                    pointBackgroundColor: '#ffffff',
                                    pointBorderColor: '#10b981',
                                    pointRadius: dataPointsWebuy.length > 50 ? 0 : 3,
                                    pointHoverRadius: 6,
                                    fill: false,
                                    tension: 0.3
                                },
                                {
                                    label: 'wesell (MYR)',
                                    data: dataPointsWesell,
                                    borderColor: '#ef4444', // red for wesell
                                    borderWidth: 3,
                                    pointBackgroundColor: '#ffffff',
                                    pointBorderColor: '#ef4444',
                                    pointRadius: dataPointsWesell.length > 50 ? 0 : 3,
                                    pointHoverRadius: 6,
                                    fill: false,
                                    tension: 0.3
                                }
                            ]
                        },
                        options: {
                            responsive: true,
                            maintainAspectRatio: false,
                            plugins: {
                                legend: { 
                                    display: true,
                                    labels: {
                                        color: '#94a3b8',
                                        font: { family: 'Outfit', size: 12 }
                                    }
                                }
                            },
                            scales: {
                                x: {
                                    grid: { color: 'rgba(255, 255, 255, 0.03)' },
                                    ticks: { color: '#94a3b8', font: { family: 'Outfit' } }
                                },
                                y: {
                                    grid: { color: 'rgba(255, 255, 255, 0.03)' },
                                    ticks: { 
                                        color: '#94a3b8', 
                                        font: { family: 'Outfit' },
                                        callback: function(value) { return 'RM ' + value.toFixed(4); }
                                    }
                                }
                            }
                        }
                    });
                }

                // Live trades list management
                const tradesBody = document.getElementById('live-trades-body');

                function createRandomTxHash() {
                    const chars = '0123456789abcdef';
                    let hash = '0x';
                    for (let i = 0; i < 40; i++) {
                        hash += chars[Math.floor(Math.random() * 16)];
                    }
                    return hash;
                }

                function addSimulatedTrade(type, amount, btcValue, usdValue, timeText = 'Just now') {
                    const row = document.createElement('tr');
                    row.className = 'row-new';

                    const myrVal = usdValue * (btcMyrPrice / btcUsdPrice);

                    const typeBadge = type === 'BUY' 
                        ? '<span class="badge-buy">BUY</span>' 
                        : '<span class="badge-sell">SELL</span>';

                    const amountText = `<strong class="${type === 'BUY' ? 'text-buy' : 'text-sell'}">${amount.toLocaleString(undefined, {minimumFractionDigits: 2, maximumFractionDigits: 2})} AYU</strong>`;
                    
                    const hash = createRandomTxHash();
                    
                    row.innerHTML = `
                        <td><span class="text-hash" title="${hash}">${hash.slice(0, 10)}...${hash.slice(-8)}</span></td>
                        <td>${typeBadge}</td>
                        <td>${amountText}</td>
                        <td class="font-mono">${btcValue.toFixed(8)} BTC</td>
                        <td class="font-mono"><strong>$${usdValue.toFixed(4)}</strong> <span class="text-muted" style="font-size: 0.8rem;">/ RM ${myrVal.toFixed(2)}</span></td>
                        <td style="color: var(--text-muted); font-size: 0.85rem;">${timeText}</td>
                    `;

                    tradesBody.insertBefore(row, tradesBody.firstChild);

                    if (tradesBody.children.length > 8) {
                        tradesBody.removeChild(tradesBody.lastChild);
                    }
                    
                    setTimeout(() => {
                        row.classList.remove('row-new');
                    }, 2000);
                }

                // Generate initial trades
                function initMockTrades() {
                    for (let i = 5; i > 0; i--) {
                        const type = Math.random() > 0.4 ? 'BUY' : 'SELL';
                        const amount = Math.floor(Math.random() * 12000) + 150;
                        const rate = BACKING_BTC / (type === 'BUY' ? MAX_SUPPLY : CURRENT_SUPPLY);
                        const btcVal = amount * rate;
                        const usdVal = btcVal * btcUsdPrice;
                        const minsAgo = i * 2 + Math.floor(Math.random() * 3);
                        addSimulatedTrade(type, amount, btcVal, usdVal, `${minsAgo}m ago`);
                    }
                }

                // Attach event listeners & run
                ayuInput.addEventListener('input', calculate);

                // Auto poll prices and charts
                fetchPrices().then(() => {
                    initMockTrades();
                    loadChartData();
                });

                // Periodic trades simulation (every 7-12 seconds)
                function runTradesSimulation() {
                    const delay = (Math.random() * 5000) + 7000;
                    setTimeout(() => {
                        const type = Math.random() > 0.45 ? 'BUY' : 'SELL';
                        const amount = Math.floor(Math.random() * 8000) + 80;
                        const rate = BACKING_BTC / (type === 'BUY' ? MAX_SUPPLY : CURRENT_SUPPLY);
                        const btcVal = amount * rate;
                        const usdVal = btcVal * btcUsdPrice;

                        addSimulatedTrade(type, amount, btcVal, usdVal);
                        runTradesSimulation();
                    }, delay);
                }

                runTradesSimulation();
            </script>
        <?php endif; ?>

    </main>

    <!-- Footer -->
    <footer class="footer">
        <div class="footer-container">
            <p>&copy; <?= date('Y') ?> <?= esc(__('footer_text')) ?> <a href="/harga" class="btn-link" style="text-decoration: underline; margin-left: 0.5rem;"><?= esc(__('view_price')) ?></a></p>
            <p class="footer-sub text-muted"><?= esc(__('daemon_status')) ?>: <span class="status-indicator"></span> <?= esc(__('active')) ?> (DEMO: <?= DEMO_MODE ? esc(__('yes')) : esc(__('no')) ?>)</p>
        </div>
    </footer>

    <!-- Three.js Visualizer initialization & interactive scripts -->
    <?php if ($view === 'dashboard'): ?>
        <script src="/assets/js/blockchain-viz.js?v=<?= time() ?>"></script>
    <?php endif; ?>
    <script src="/assets/js/explorer.js?v=<?= time() ?>"></script>
</body>
</html>
