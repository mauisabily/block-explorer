/**
 * Client-side script for AyuCoin Blockchain Explorer
 * Handles live updates and safe DOM operations
 */

document.addEventListener('DOMContentLoaded', () => {
    // Live update statistics on dashboard view
    const connEl = document.getElementById('stat-connections');
    let lastHeight = null;
    
    if (connEl) {
        // Poll for updates every 15 seconds
        setInterval(async () => {
            try {
                const response = await fetch('/api/stats');
                if (!response.ok) throw new Error('API request failed');
                
                const stats = await response.json();
                
                // Safe DOM update using textContent to prevent XSS
                if (stats.connections !== undefined && connEl.textContent !== String(stats.connections)) {
                    connEl.textContent = String(stats.connections);
                    
                    // Trigger a brief glow animation on the text
                    connEl.style.textShadow = '0 0 15px #00f2fe';
                    connEl.style.color = '#00f2fe';
                    setTimeout(() => {
                        connEl.style.textShadow = 'none';
                        connEl.style.color = '';
                    }, 2000);
                }

                // Fetch and update blocks table if height changed
                if (stats.height !== undefined && stats.height !== lastHeight) {
                    lastHeight = stats.height;
                    updateLatestBlocks();
                }
            } catch (err) {
                console.error('Failed to poll stats:', err);
                const indicator = document.querySelector('.status-indicator');
                if (indicator) {
                    indicator.style.backgroundColor = '#ef4444';
                    indicator.style.boxShadow = '0 0 8px #ef4444';
                }
            }
        }, 15000);
    }
});

/**
 * Fetch and safely refresh the latest blocks list without full reload
 */
async function updateLatestBlocks() {
    const tableBody = document.getElementById('latest-blocks-table');
    if (!tableBody) return;

    try {
        const response = await fetch('/api/blocks?limit=10');
        if (!response.ok) return;

        const blocks = await response.json();
        if (blocks.error || !Array.isArray(blocks) || blocks.length === 0) return;

        // Clear existing rows safely
        tableBody.replaceChildren();

        blocks.forEach((block) => {
            const tr = document.createElement('tr');

            // Height column (link)
            const tdHeight = document.createElement('td');
            const aHeight = document.createElement('a');
            aHeight.href = `index.php?block=${block.height}`;
            aHeight.className = 'btn-link';
            aHeight.textContent = String(block.height);
            tdHeight.appendChild(aHeight);
            tr.appendChild(tdHeight);

            // Hash column (truncated text)
            const tdHash = document.createElement('td');
            const spanHash = document.createElement('span');
            spanHash.className = 'text-hash';
            spanHash.title = block.hash;
            spanHash.textContent = block.hash.slice(0, 16) + '...';
            tdHash.appendChild(spanHash);
            tr.appendChild(tdHash);

            // Time column
            const tdTime = document.createElement('td');
            const dateStr = new Date(block.time * 1000).toISOString().replace('T', ' ').slice(0, 19);
            tdTime.textContent = dateStr;
            tr.appendChild(tdTime);

            // Txs column
            const tdTx = document.createElement('td');
            tdTx.textContent = String(block.tx_count);
            tr.appendChild(tdTx);

            // Size column
            const tdSize = document.createElement('td');
            tdSize.textContent = (block.size / 1024).toFixed(2);
            tr.appendChild(tdSize);

            tableBody.appendChild(tr);
        });
    } catch (err) {
        console.error('Failed to update latest blocks:', err);
    }
}
