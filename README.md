# AyuCoin Blockchain Explorer

A lightweight, high-performance, and visually stunning blockchain explorer for **AyuCoin** built with Vanilla PHP 8.4, SQLite3, CSS3, Vanilla JS, and Three.js (for 3D animated visualizer).

This project uses a decoupled design where a CLI-based sync engine indexes the blockchain database in the background while a clean, framework-free web frontend serves visitors with sub-millisecond query responses.

---

## 🚀 Technology Stack

*   **Backend Engine**: PHP 8.4 (Vanilla) - strictly typed, featuring modern language capabilities and structured PDO operations.
*   **Database**: SQLite3 - utilizing **WAL (Write-Ahead Logging)** mode, foreign keys, and indexes for safe concurrent writes and rapid reads.
*   **3D Animated Visualizer**: Three.js (r128) - powers an interactive, glowing blockchain visualization in the dashboard hero header.
*   **Styling**: Vanilla CSS3 - custom cyberpunk space theme built using custom CSS variables, glassmorphic card borders, and smooth transitions.
*   **Frontend Logic**: Vanilla JS (ES6+) - handles stats polling, search handling, and dynamic DOM updates safely.
*   **Daemon RPC Protocol**: HTTP JSON-RPC via cURL.

---

## 🏗️ System Architecture & Data Flow

```mermaid
graph LR
    subgraph AyuCoin network
        Daemon[ayucoind daemon]
    end

    subgraph Indexing Engine
        Sync[sync.php CLI script]
    end

    subgraph Local Database
        DB[(explorer.db SQLite3)]
    end

    subgraph Web App
        Index[index.php Router]
        API[api.php API Endpoint]
        Viz[blockchain-viz.js 3D]
    end

    Daemon -->|JSON-RPC| Sync
    Sync -->|Index Blocks & Balances| DB
    DB -->|Read Stats & History| Index
    DB -->|Read Blocks & Txs| API
    API -->|Fetch Blocks JSON| Viz
```

### 1. The Block Indexing Flow (CLI Engine)
1.  A system cron-job or daemon-runner executes `sync.php` in CLI mode.
2.  The script retrieves the current database synced height and requests the network block count from `ayucoind` via JSON-RPC.
3.  If new blocks exist, a database transaction is initiated (`BEGIN TRANSACTION`).
4.  Each block is downloaded sequentially. Block transactions are fetched, inputs (`vin`) and outputs (`vout`) decoded, and address balances calculated.
5.  Database states are updated, and changes are committed (`COMMIT`).

### 2. User Search & Navigation Flow
When a user searches on the frontend:
*   **Numeric value (e.g., `15`)**: Interpreted as block height; redirects to `index.php?block=15`.
*   **64-character hex string**: Interpreted as block hash or transaction ID (txid); checks database index and redirects to the matching detail page.
*   **Alphanumeric string (26-45 chars)**: Interpreted as wallet address; redirects to `index.php?address=ADDRESS`.

---

## 🛠️ Security Measures

Following strict secure web guidelines, this application enforces:
*   **SQL Injection Prevention**: All queries use PDO prepared statements with strict parameter binding. No string concatenation is used to build SQL queries.
*   **XSS Protection**: HTML outputs are escaped using `htmlspecialchars()` on the server side. Client-side DOM insertions strictly use `textContent` and `replaceChildren` instead of `innerHTML` to prevent script execution vulnerabilities.
*   **Anti-Clickjacking**: HTTP response headers include `X-Frame-Options: SAMEORIGIN` and `X-Content-Type-Options: nosniff`.

---

## 📥 Setup & Installation

### 1. Prerequisites
*   Web server (Nginx or Apache)
*   PHP 8.4+ with `pdo_sqlite` and `curl` extensions enabled
*   A running `ayucoind` daemon (or use the built-in `DEMO_MODE` fallback)

### 2. Configuration
Open `config.php` and configure your settings:
```php
// JSON-RPC Wallet Configuration
define('RPC_USER', 'yourname');
define('RPC_PASS', 'MustLongPasswordWithNumber');
define('RPC_HOST', '192.168.1.211');
define('RPC_PORT', '32720');

// Demo Mode: Set to false once the daemon is online
define('DEMO_MODE', false);
```

### 3. Run Database Sync
Initialize the database and perform a manual sync:
```bash
php sync.php
```

To automate synchronization, configure a system crontab to run `sync.php` every minute:
```cron
* * * * * php /www/wwwroot/block.ayucoin.club/sync.php >/dev/null 2>&1
```

### 4. Deploy Web App
Point your web server document root to `/www/wwwroot/block.ayucoin.club/`.
Ensure the web server user has write permissions to both the `explorer.db` database file and the application root directory (to write the WAL journaling files).

---

## 📊 File Directory Structure

*   [config.php](config.php) - Connection constants and global variables.
*   [db.php](db.php) - SQLite database setup and wrapper.
*   [rpc.php](rpc.php) - JSON-RPC interface to daemon (with mock backup engine).
*   [sync.php](sync.php) - CLI blocks sync script.
*   [index.php](index.php) - UI template renderer and search engine router.
*   [api.php](api.php) - JSON API endpoints for statistics and Three.js visualizer.
*   [assets/css/style.css](assets/css/style.css) - Cyberpunk custom styles.
*   [assets/js/explorer.js](assets/js/explorer.js) - Polling and dynamic UI updater.
*   [assets/js/blockchain-viz.js](assets/js/blockchain-viz.js) - Three.js 3D visualization.
