# Dokumen Keperluan Produk (PRD) - AyuCoin Blockchain Explorer

Sistem layaran blok rantai (blockchain explorer) yang ringan, berprestasi tinggi dan interaktif untuk rangkaian mata wang kripto AyuCoin.

---

## 1. Pengenalan & Objektif
AyuCoin Blockchain Explorer dibina untuk membolehkan komuniti dan pembangun melihat, mencari, dan mengesahkan transaksi, blok, alamat dompet, dan statistik rangkaian AyuCoin secara masa-nyata. 

Objektif utama projek ini adalah untuk membina explorer yang:
*   **Ringan**: Menggunakan PHP Vanilla 8.4 dan SQLite3 tanpa memerlukan framework berat (seperti Laravel/Symfony) atau pangkalan data kompleks (seperti MySQL/MongoDB).
*   **Visual Premium**: Menarik minat pengguna menggunakan visualisasi 3D masa-nyata bagi blok rantai menggunakan Three.js.
*   **Selamat**: Mematuhi piawaian keselamatan web yang ketat (pencegahan XSS, SQL Injection, Clickjacking).

---

## 2. Stack Teknologi (Technology Stack)
Pilihan teknologi yang digunakan adalah bagi memastikan kelajuan pemuatan halaman yang optimum, penyelenggaraan yang ringkas, dan kestabilan sistem:

*   **Bahasa Pengaturcaraan Backend**: PHP 8.4 (Vanilla) - Menggunakan ciri-ciri terbaru PHP 8.4 seperti strict typing untuk kod yang lebih bersih dan selamat.
*   **Pangkalan Data**: SQLite 3 (melalui PDO) - Mengaktifkan mod WAL (Write-Ahead Logging) dan Foreign Keys untuk pengurusan pangkalan data file-based yang pantas.
*   **Gaya (Styling)**: Vanilla CSS3 - Membina sistem reka bentuk (design system) tersendiri berasaskan CSS Variables dengan tema *Cyberpunk / Space Dark Mode* yang responsif.
*   **Logik Frontend & Interaktiviti**: Vanilla JavaScript (ES6+) - Menguruskan carian, polling statistik, dan kemas kini DOM secara selamat tanpa bergantung kepada library luaran seperti jQuery.
*   **Visualisasi 3D**: Three.js (r128) - Untuk melukis blok-blok blockchain dalam bentuk kiub 3D bercahaya (neon) secara interaktif pada bahagian dashboard hero.
*   **Integrasi Daemon**: JSON-RPC (cURL) - Protokol standard untuk berkomunikasi dengan node daemon `ayucoind`.

---

## 3. Senibina Sistem (System Architecture)

Sistem ini dibahagikan kepada dua bahagian utama yang berasingan (Decoupled Sync and Render):

```mermaid
graph TD
    subgraph Rangkaian AyuCoin
        Daemon[AyuCoin Daemon rpc:32720]
    end

    subgraph Backend Penyelarasan CLI
        Sync[sync.php CLI Script]
    end

    subgraph Storan
        DB[(explorer.db SQLite3)]
    end

    subgraph Web Server & Pelanggan
        API[api.php JSON API]
        Index[index.php Router & UI]
        JS[explorer.js / blockchain-viz.js]
        Visitor([Pelawat / Browser])
    end

    Daemon -->|JSON-RPC| Sync
    Sync -->|Prepared SQL| DB
    DB -->|Read Data| API
    DB -->|Read Data| Index
    API -->|Fetch JSON| JS
    Index -->|Render HTML| Visitor
    JS -->|Update DOM / Canvas| Visitor
```

### Komponen Utama:
1.  **AyuCoin Daemon**: Node blockchain yang menyimpan lejar asal dan menyediakan API RPC untuk mendapatkan blok dan transaksi mentah.
2.  **CLI Sync Engine (`sync.php`)**: Skrip PHP CLI yang berjalan di latar belakang (melalui cron job). Skrip ini membandingkan ketinggian blok rangkaian dan pangkalan data tempatan, memuat turun blok baharu, mendedahkan transaksi (vin/vout), mengira baki alamat, dan menyimpannya ke dalam SQLite.
3.  **SQLite Database (`explorer.db`)**: Pangkalan data setempat yang menyimpan data berindeks untuk pembacaan pantas oleh pelawat web.
4.  **Web Router (`index.php`)**: Menerima permintaan pelawat, mengendalikan navigasi halaman (dashboard, block, tx, address, richlist), dan melakukan sanitasi parameter input.
5.  **JSON API (`api.php`)**: Menyediakan data format JSON yang bersih untuk kegunaan visualisasi 3D Three.js dan kemas kini dashboard secara dinamik.

---

## 4. Aliran Kerja Sistem (System Workflows)

### A. Aliran Penyelarasan Blok (CLI Sync Flow)
1.  Cron job memulakan `sync.php`.
2.  Mendapatkan ketinggian blok semasa dari SQLite (`sync_height`) dan rangkaian (`getblockcount`).
3.  Jika terdapat blok baharu:
    *   Mulakan transaksi pangkalan data (`BEGIN TRANSACTION`).
    *   Dapatkan data blok dan senarai transaksi.
    *   Masukkan maklumat blok ke dalam jadual `blocks`.
    *   Untuk setiap transaksi:
        *   Kira nilai `total_out` dan `fee`.
        *   Kemaskini baki alamat dompet (kurangkan baki penghantar, tambah baki penerima).
        *   Tandakan output yang telah dibelanjakan (`spent_txid`).
        *   Simpan rekod ke dalam jadual `transactions`, `vin`, dan `vout`.
    *   Kemaskini `sync_height` kepada ketinggian terbaharu.
    *   Hantar perubahan ke pangkalan data (`COMMIT`).

### B. Aliran Pencarian Web (Web Search & Navigation Flow)
1.  Pelawat memasukkan kata kunci pada bar carian:
    *   Jika **Nombor** (cth: `150`) -> Sistem mengarahkan pelawat ke paparan blok mengikut ketinggian tersebut (`index.php?block=150`).
    *   Jika **Alphanumeric 64 aksara** -> Sistem menyemak jika ia sepadan dengan hash blok atau txid, kemudian mengarahkan ke halaman butiran blok atau transaksi masing-masing.
    *   Jika **Alamat Dompet** (26-45 aksara alphanumeric) -> Mengarahkan ke halaman profil alamat (`index.php?address=ADDR`).
2.  Jika format tidak dikenali, paparkan mesej ralat pencarian yang mesra pengguna.

---

## 5. Keperluan Keselamatan & Prestasi (Security & Performance)

### Keselamatan Web:
*   **Pencegahan SQL Injection**: Semua pertanyaan pangkalan data menggunakan pemandu PDO dengan `prepare()` dan `execute()` untuk parameterisasi input secara ketat. Mencegah manipulasi query SQL oleh input luaran.
*   **Pencegahan XSS (Cross-Site Scripting)**:
    *   Semua pemaparan data pada HTML menggunakan fungsi pelepasan `htmlspecialchars()` untuk menukarkan aksara khas kepada entiti HTML selamat.
    *   Kemas kini DOM melalui JavaScript menggunakan `.textContent` dan `.replaceChildren()` dan bukannya `.innerHTML` bagi menghalang suntikan skrip berniat jahat.
*   **Tajuk Keselamatan HTTP (Security Headers)**:
    *   `X-Frame-Options: SAMEORIGIN` - Melindungi laman daripada serangan clickjacking.
    *   `X-Content-Type-Options: nosniff` - Menghalang pelayar daripada meneka (sniffing) jenis MIME fail.

### Prestasi SQLite:
*   **Mod WAL**: Membenarkan penulisan berterusan (oleh sync CLI) berjalan serentak dengan pembacaan pantas (oleh pelawat web) tanpa sekatan (lock) pangkalan data.
*   **Pengindeksan (Indexing)**: Indeks dibina khas pada lajur `hash` blok, `txid` transaksi, dan `address` output untuk carian sepantas milisaat.
