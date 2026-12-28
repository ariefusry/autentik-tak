"""Sertifikat fiktif beserta suntingannya, supaya hasil uji bisa diulang tanpa data orang lain."""
from pathlib import Path

import cv2
import numpy as np
from PIL import Image, ImageDraw, ImageFont

WIDTH, HEIGHT = 1600, 1130
FONT_DIR = Path("C:/Windows/Fonts")
FONTS = [name for name in (
    "arial", "arialbd", "calibri", "calibrib", "times", "timesbd", "georgia", "georgiab", "verdana",
    "tahoma", "cambriab", "trebuc", "segoeui", "segoeuib", "pala", "candara", "corbel", "constan", "GARA", "comic",
) if (FONT_DIR / f"{name}.ttf").exists()]
NAMES = ["Rina Wulandari", "Budi Santoso", "Dewi Kartika Sari", "Agus Prasetyo Nugroho", "Siti Rahma",
         "Putu Bagus Wirawan", "Lestari Handayani", "Joko Susilo", "Maria Tanaya Putri", "Fajar Hidayat"]
BACKGROUNDS = ["putih", "krem", "gradasi", "kertas", "cat air", "garis halus", "watermark", "titik", "marmer", "kain"]
FORGERIES = ["kotak putih", "kotak warna latar", "salinan latar", "hapus pintar"]
NAME = 3  # urutan nama di dalam teks sertifikat


def font(name, size):
    return ImageFont.truetype(str(FONT_DIR / f"{name}.ttf"), size)


def _clouds(rng, cells, strength):
    noise = rng.normal(0, 1, (cells, int(cells * 1.4))).astype(np.float32)
    return cv2.resize(noise, (WIDTH, HEIGHT), interpolation=cv2.INTER_CUBIC) * strength


def _background(kind, rng):
    page = np.ones((HEIGHT, WIDTH, 3), np.float32) * np.clip(rng.integers(225, 251) + rng.integers(-8, 5, 3), 0, 250)
    y, x = np.mgrid[0:HEIGHT, 0:WIDTH].astype(np.float32)
    if kind == "putih":
        page[:] = 255
    elif kind == "gradasi":
        page += ((x / WIDTH - .5) * rng.uniform(10, 40) + (y / HEIGHT - .5) * rng.uniform(-30, 30))[..., None]
    elif kind == "kertas":
        page += rng.normal(0, rng.uniform(1.5, 5), (HEIGHT, WIDTH, 1))
    elif kind == "cat air":
        page += np.stack([_clouds(rng, 6, 8) for _ in range(3)], 2)
    elif kind == "garis halus":
        page -= (((x * rng.uniform(.2, .6) + y + 12 * np.sin(x / 90)) % rng.integers(9, 22)) < 1.5)[..., None] * rng.uniform(5, 14)
    elif kind == "watermark":
        page -= (np.abs(np.hypot(x - WIDTH / 2, y - HEIGHT / 2) - rng.uniform(200, 330)) < 45)[..., None] * rng.uniform(4, 12)
    elif kind == "titik":
        page -= ((x % 14 < 2) & (y % 14 < 2))[..., None] * rng.uniform(8, 20)
    elif kind == "marmer":
        page -= (np.abs(np.sin(x / 140 + _clouds(rng, 5, 2.5))) ** 12 * rng.uniform(8, 20))[..., None]
    elif kind == "kain":
        page += (np.sin(x * 1.3) * 1.8 + np.sin(y * 1.3) * 1.8)[..., None] + rng.normal(0, 1, (HEIGHT, WIDTH, 1))
    return np.clip(page, 0, 255).astype(np.uint8)


def certificate(kind, seed):
    """Gambar, daftar (teks, kotak), dan generator acaknya."""
    rng = np.random.default_rng(seed)
    image = Image.fromarray(_background(kind, rng))
    draw = ImageDraw.Draw(image)
    ink = tuple(int(v) for v in rng.integers(10, 70, 3))
    title, body = (str(name) for name in rng.choice(FONTS, 2))
    texts = []
    for text, y, size, face in (
        ("SERTIFIKAT", 150, 82, title),
        (f"Nomor: {rng.integers(100, 999)}/EVT/{rng.integers(2021, 2026)}", 235, 28, body),
        ("Diberikan kepada", 330, 30, body),
        (str(rng.choice(NAMES)), 430, int(rng.integers(46, 76)), title),
        ("atas partisipasinya sebagai PESERTA dalam kegiatan", 560, 30, body),
        ("Webinar Keamanan Data dan Kecerdasan Buatan", 630, int(rng.integers(34, 46)), title),
        ("yang diselenggarakan oleh Laboratorium Contoh", 710, 28, body),
        (f"Bandung, {rng.integers(1, 29)} Oktober {rng.integers(2021, 2026)}", 860, 28, body),
    ):
        style = {"font": font(face, size), "anchor": "mm"}
        draw.text((WIDTH // 2, y), text, fill=ink, **style)
        texts.append((text, draw.textbbox((WIDTH // 2, y), text, **style)))
    return np.array(image), texts, rng


def forge(image, texts, how, rng):
    """Menutup nama dengan salah satu cara, lalu menulis nama lain. Mengembalikan gambar dan nama barunya."""
    image = image.copy()
    old, (left, top, right, bottom) = texts[NAME]
    tall = bottom - top
    pad = int(tall * rng.uniform(.1, .4))
    box = np.s_[top - pad:bottom + pad, left - pad:right + pad]
    if how == "kotak putih":
        image[box] = 255
    elif how == "kotak warna latar":
        image[box] = image[(top + bottom) // 2, left - pad - 10]
    elif how == "salinan latar":
        # Baris kosong di antara tanggal dan tepi bawah
        rows = image[box].shape[0]
        image[box] = image[930:930 + rows, left - pad:right + pad].copy()
    else:
        mask = np.zeros(image.shape[:2], np.uint8)
        mask[box] = 255
        image = cv2.inpaint(image, mask, 7, cv2.INPAINT_TELEA)
    new = str(rng.choice([name for name in NAMES if name != old]))
    picture = Image.fromarray(image)
    ImageDraw.Draw(picture).text((left, top), new, font=font(str(rng.choice(FONTS)), int(tall * 1.2)), fill=(25, 25, 25), anchor="lt")
    return np.array(picture), new


def as_chat_photo(image):
    """Seperti gambar yang dikirim lewat aplikasi chat: 1280 piksel, JPEG 70."""
    scale = min(1, 1280 / max(image.shape[:2]))
    small = cv2.resize(image, None, fx=scale, fy=scale, interpolation=cv2.INTER_AREA)
    return cv2.imdecode(cv2.imencode(".jpg", small[:, :, ::-1], [cv2.IMWRITE_JPEG_QUALITY, 70])[1], 1)[:, :, ::-1].copy()
