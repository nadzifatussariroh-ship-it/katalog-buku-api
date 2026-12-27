# Book Catalog API (`katalog-buku-api`)

REST API berbasis Laravel 13 untuk manajemen katalog buku yang terintegrasi dengan **Open Library API** secara asinkron (*queue*), lengkap dengan mekanisme anti-duplikasi, resolusi konflik **Last-Write-Wins**, *retry* otomatis saat terjadi gangguan koneksi, serta pencatatan riwayat sinkronisasi (`SyncLog`).

## Fitur Utama
- **Manajemen Katalog Buku (CRUD):** Endpoint API untuk membaca, menambah, mengubah, dan menghapus data buku lokal.
- **Sinkronisasi Asinkron (`SyncBooksJob`):** Permintaan sinkronisasi masuk ke antrean (*queue*) dan langsung mengembalikan status `202 Accepted` tanpa memblokir *request* pengguna.
- **Integrasi `OpenLibraryService`:** Mengambil data buku dari `https://openlibrary.org/search.json`.
- **Anti-Duplikasi:** Data buku dikenali berdasarkan `external_id` sehingga sinkronisasi ulang data yang sama tidak membuat baris duplikat.
- **Resolusi Konflik (Last-Write-Wins):** Membandingkan waktu pembaruan data lokal dengan `source_timestamp` dari API. Data lokal yang lebih baru dipertahankan, sedangkan data API yang lebih baru akan memperbarui data lokal.
- **Error Handling & Retry:** Kegagalan koneksi atau *timeout* dicoba ulang otomatis dan pesan error-nya dicatat di `error_message` pada tabel riwayat sinkronisasi.
- **Riwayat Sinkronisasi (`SyncLog`):** Menyimpan `started_at`, `finished_at`, `total_fetched`, `total_inserted`, `total_updated`, dan `error_message`.

## Teknologi
- PHP & Laravel 13 (`v13.49.0`)
- MySQL (Laragon)
- Laravel Queue (`SyncBooksJob`)
- Open Library Search API
- Insomnia (pengujian API)

## Cara Instalasi & Menjalankan Secara Lokal

1. **Clone repositori dan masuk ke folder proyek:**
   ```bash
   git clone [https://github.com/nadzifatussariroh-ship-it/katalog-buku-api.git](https://github.com/nadzifatussariroh-ship-it/katalog-buku-api.git)
   cd katalog-buku-api
   ```

2. **Install dependensi Composer:**
   ```bash
   composer install
   ```

3. **Salin file environment & generate app key:**
   ```bash
   cp .env.example .env
   php artisan key:generate
   ```

4. **Konfigurasi `.env`:**
   Sesuaikan pengaturan database MySQL dan driver queue di file `.env` (sesuai konfigurasi Laragon/lokal masing-masing), misalnya:
   ```env
   DB_CONNECTION=mysql
   DB_HOST=127.0.0.1
   DB_PORT=3306
   DB_DATABASE=db_katalog_buku
   DB_USERNAME=root
   DB_PASSWORD=
   ```
   *(Pastikan juga konfigurasi `QUEUE_CONNECTION` sesuai driver queue yang digunakan di proyek ini.)*

5. **Jalankan migrasi database:**
   ```bash
   php artisan migrate
   ```

6. **Jalankan server dan queue worker di 2 terminal terpisah:**
   - Terminal 1 (Server API):
     ```bash
     php artisan serve
     ```
   - Terminal 2 (Queue Worker untuk sinkronisasi):
     ```bash
     php artisan queue:work
     ```

## Daftar Endpoint API

Base URL lokal: `http://127.0.0.1:8000`

| Method | Endpoint | Controller / Action | Keterangan |
| :--- | :--- | :--- | :--- |
| `GET` | `/api/books` | `BookController@index` | Menampilkan daftar buku lokal |
| `POST` | `/api/books` | `BookController@store` | Menambahkan data buku baru secara manual |
| `GET` | `/api/books/{book}` | `BookController@show` | Menampilkan detail buku beserta relasi `sync_log` |
| `PUT` / `PATCH` | `/api/books/{book}` | `BookController@update` | Memperbarui data buku lokal |
| `DELETE` | `/api/books/{book}` | `BookController@destroy` | Menghapus data buku lokal |
| `POST` | `/api/books/sync` | `SyncController@syncBooks` | Memasukkan permintaan sinkronisasi ke queue (`202 Accepted`) |
| `GET` | `/api/sync-logs` | `SyncController@logs` | Menampilkan riwayat sinkronisasi (terpaginasi) |

> **Catatan:** Route bawaan `GET /api/user` (`routes/api.php:8`) tersedia dari instalasi awal Laravel dan tidak digunakan dalam alur utama katalog buku.

### Contoh Request Sinkronisasi
- **Method & URL:** `POST http://127.0.0.1:8000/api/books/sync`
- **Header:** `Content-Type: application/json`
- **Body (JSON):**
  ```json
  {
      "q": "laravel",
      "limit": 5
  }
  ```
- **Contoh Respons (`202 Accepted`):**
  ```json
  {
      "message": "Permintaan sinkronisasi telah masuk ke antrean (queue).",
      "data": {
          "q": "laravel",
          "limit": 5,
          "page": 1,
          "source_timestamp": null
      }
  }
  ```

## Ringkasan Pengujian

| Log ID | Skenario | Hasil |
| :---: | :--- | :--- |
| 1 | Tarikan awal | `total_fetched: 5`, `total_inserted: 5`, `total_updated: 0` |
| 2 | Anti-duplikasi | `total_inserted: 0`, `total_updated: 0` |
| 3 | Konflik A (*Local Win*) | `total_updated: 0`, data lokal dipertahankan |
| 4 | Konflik B (*API Win*) | `total_updated: 1`, data lokal diperbarui dari API |
| 5–7 | Simulasi offline / error koneksi | Percobaan gagal tercatat (`cURL error 6: Could not resolve host: openlibrary.org`) |
| 8 | Pemulihan otomatis saat online | Job selesai (`DONE`), `error_message: null`, tanpa duplikasi |