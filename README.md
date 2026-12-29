<h1><img src="docs/logo/banner.png" width="340" alt="AUTENTIK, Platform Verifikasi Kredensial"></h1>

[![Tests](https://github.com/ariefusry/autentik-tak/actions/workflows/tests.yml/badge.svg)](https://github.com/ariefusry/autentik-tak/actions/workflows/tests.yml)

Situs untuk memeriksa keaslian sertifikat kegiatan mahasiswa. AUTENTIK membaca isi sertifikat, mencari bukti
bahwa acaranya memang ada, dan memeriksa apakah gambarnya pernah disunting. Proyek ini nonkomersial dan dibuat
sebagai portofolio penerapan machine learning di sebuah situs web.

**Coba langsung:** https://autentik.riez.workers.dev

![Beranda AUTENTIK](docs/images/beranda.jpg)

## Yang bisa dilakukan

- **Cek eksternal** untuk sertifikat dari luar kampus. Pengguna perlu login.
- **Isi formulir otomatis.** Nama kegiatan, penyelenggara, dan tanggal diambil dari sertifikat yang diunggah. Nama
  peserta tetap diketik sendiri.
- **Cek internal** untuk kegiatan Telkom University, dicocokkan dengan daftar hadir. Tidak perlu login.
- **Halaman admin** untuk mengelola data kegiatan dan daftar hadir.
- **Riwayat**, unduh laporan, bahasa Indonesia dan Inggris, serta tema terang dan gelap.

Setiap pemeriksaan berakhir dengan salah satu dari tiga putusan, lengkap dengan alasannya:

| Putusan | Kapan diberikan |
|---|---|
| Asli | Semua isian cocok, tidak ada tanda suntingan, dan acaranya terbukti ada |
| Palsu | Ada teks yang ditutup di dalam PDF, tanda suntingan pada nama peserta, atau catatan resmi memuat nama lain |
| Tidak bisa dipastikan | Selain dua keadaan di atas |

![Hasil pemeriksaan sertifikat fiktif yang namanya diganti](docs/images/hasil.jpg)

*Sertifikat fiktif yang namanya sengaja diganti. Pada contoh ini pencarian web dimatikan.*

## Cara kerja AI

| Langkah | Alat |
|---|---|
| Membaca teks beserta letaknya | RapidOCR (PP-OCRv6) dengan ONNX Runtime |
| Mencocokkan isian, tahan salah baca satu atau dua huruf | RapidFuzz |
| Mencari bukti acara di web | Tavily |
| Membandingkan catatan resmi lewat kode QR | zxing-cpp |
| Mencari tanda suntingan dari latar di sekitar teks | OpenCV, pypdfium2 |
| Membandingkan font dengan sertifikat asli dari kegiatan yang sama | Model pengenal font (ONNX) |
| Merangkum hasil dalam beberapa kalimat | gpt-oss-20b lewat Groq |

Putusan ditentukan oleh aturan tetap. Model bahasa hanya menulis ringkasan, dan nama peserta serta NIM tidak
dikirim ke sana.

![Teks yang dibaca dan dicocokkan](docs/images/ocr.jpg)

## Hasil uji

Diukur pada 29 Desember 2026. Cara mengulangnya ada di [FastAPI/evaluation](FastAPI/evaluation/README.md).

| Yang diuji | Hasil |
|---|---|
| Kata yang terbaca benar di 8 PDF asli | 99,4% |
| PDF yang sama setelah dikecilkan seperti kiriman chat | 99,8% |
| Berkas asli yang salah ditandai sebagai suntingan | 0 dari 16 |
| Nama palsu yang ditandai, ditutup kotak putih | 18 dari 20 |
| Nama palsu yang lolos cek gambar, ditutup salinan latar | 9 dari 20 |

Berkas aslinya milik satu orang dan sertifikat palsunya dibuat khusus untuk uji ini, jadi angka di lapangan bisa
berbeda. Suntingan yang rapi masih bisa lolos.

## Menjalankan di komputer sendiri

Butuh PHP 8.2, Composer, Node.js, Python 3.11, dan MySQL atau MariaDB. Docker tidak wajib.

**1. Layanan AI**

```bash
cd FastAPI
python -m venv .venv
.venv/Scripts/python -m pip install -r requirements-dev.txt
cp .env.example .env
.venv/Scripts/python -m uvicorn main:app --port 8001 --env-file .env
```

Di Linux dan macOS, `.venv/Scripts/python` menjadi `.venv/bin/python`. Isi `SERVICE_TOKEN` di `.env` dengan teks
acak. `TAVILY_API_KEY` dan `GROQ_API_KEY` boleh kosong. Tanpa Tavily bukti acara tidak dicari, dan tanpa Groq
ringkasannya memakai kalimat baku.

**2. Situs**

Buat database bernama `autentik`, lalu:

```bash
cd frontend
composer install
npm install
npm run build
cp .env.example .env
php artisan key:generate
php artisan migrate
```

Di `.env`, isi `FASTAPI_URL=http://127.0.0.1:8001` dan samakan `FASTAPI_TOKEN` dengan `SERVICE_TOKEN`. Kalau
`R2_BUCKET` kosong, berkas disimpan di komputer sendiri.

Jalankan ketiganya di terminal terpisah, lalu buka http://127.0.0.1:8000.

```bash
php artisan serve
php artisan queue:work --timeout=330
php artisan schedule:work
```

## Menjalankan di server dengan Docker

```bash
cp .env.example .env    # lalu isi, petunjuknya ada di dalamnya
docker compose up -d --build
docker compose exec laravel php artisan db:seed --class=DemoSeeder --force
```

Situs ada di port 8080 dan harus dibuka lewat HTTPS, jadi taruh di belakang proxy yang menyediakannya. Layanan AI
dan database tidak dibuka ke luar. Data contohnya fiktif: acara "Webinar Keamanan Data dan Kecerdasan Buatan"
dengan NIM `0000000001` (Budi Santoso), dan admin `admin@contoh.id` dengan `ADMIN_PASSWORD` dari `.env`.

## Tes

```bash
cd frontend && php artisan test
cd FastAPI && .venv/Scripts/python -m pytest
```

Keduanya juga dijalankan GitHub Actions setiap kali ada push.

## Struktur

```
frontend/             situs Laravel
FastAPI/              layanan AI
FastAPI/evaluation/   pengukuran OCR, font, dan deteksi suntingan
docs/                 gambar untuk README dan logo
```
