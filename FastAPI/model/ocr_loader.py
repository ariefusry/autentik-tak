"""Pembaca teks: RapidOCR dengan model PP-OCRv6 yang sudah ada di dalam paketnya."""
import re

from rapidocr import RapidOCR

# Arah teks tidak dicek: fitur itu pernah membalik baris yang sudah tegak, sehingga nama kegiatannya hilang
_engine = RapidOCR(params={"Global.log_level": "warning", "Global.use_cls": False})
_NUMBER_WITH_O = re.compile(r"\b[\dOo]*\d[\dOo]*\b")


def fix_zeros(text):
    """Huruf O di dalam angka adalah nol yang salah baca, misalnya "June O3" atau "AI-9oo"."""
    return _NUMBER_WITH_O.sub(lambda match: re.sub("[Oo]", "0", match[0]), text)


def read_texts(image):
    """Semua teks di gambar RGB: (kotak x0, y0, x1, y1, teks, keyakinan)."""
    result = _engine(image[:, :, ::-1].copy())
    rows, cols = image.shape[:2]
    texts = []
    for corners, text, score in zip(result.boxes if result.boxes is not None else [], result.txts or [], result.scores or []):
        (x0, y0), (x1, y1) = corners.min(axis=0), corners.max(axis=0)
        box = max(0, int(x0)), max(0, int(y0)), min(cols, int(x1)), min(rows, int(y1))
        if box[2] > box[0] and box[3] > box[1]:
            texts.append((box, fix_zeros(text), float(score)))
    return texts
