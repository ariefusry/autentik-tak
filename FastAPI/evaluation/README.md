# Hasil uji

Jalankan dari folder `FastAPI`. Perintahnya ada di `run.py`, angka terakhirnya di `results.json`.
Sertifikat asli tidak disimpan di repo, dan hasilnya hanya berupa angka.

## Pembaca teks (29 Desember 2026)

Delapan PDF asli, dalam ukuran penuh dan seperti kiriman aplikasi chat. Kunci jawabannya lapisan teks di PDF.

| Mesin | Kata benar | Angka benar | Detik per gambar | RAM puncak |
|---|---|---|---|---|
| EasyOCR | 88,8% dan 86,9% | 84 dan 76 dari 104 | 9,7 | 4,2 GB |
| RapidOCR (PP-OCRv6 small) | 99,0% dan 99,2% | 102 dan 101 dari 104 | 1,1 sampai 1,7 | 1,3 GB |

EasyOCR ditambah TrOCR, yang dipakai sebelumnya, kehabisan RAM setelah 15 dari 22 gambar. Pada 15 gambar itu
kata yang benar 82,5%, dibanding 87,9% untuk EasyOCR saja dan 99,1% untuk RapidOCR.
Setelah huruf O di dalam angka diperbaiki, RapidOCR membaca semua angka dengan benar.

## Batasnya

- Delapan PDF itu milik satu orang, jadi belum mewakili semua desain sertifikat.
- Sertifikat fiktif lebih mudah dibaca daripada foto sungguhan.
- Cek timpaan masih melewatkan nama yang ditutup dengan salinan latar (9 dari 20 gambar).
  Dari 11 sisanya, 3 ditandai Palsu dan 8 ditahan sebagai "Tidak bisa dipastikan".
- Dari 16 berkas asli tidak ada yang ditandai Palsu. Setelah dikecilkan seperti kiriman chat, 1 ditahan karena kata
  selain nama dianggap mencurigakan.
- Cek timpaan perlu dijalankan dengan `--owner`, karena sebagian tanda hanya dicari di nama.
