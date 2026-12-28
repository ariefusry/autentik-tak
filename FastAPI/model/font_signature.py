"""Sidik font sebuah teks, untuk dibandingkan dengan sertifikat lain dari kegiatan yang sama.

Nama font dari model tidak konsisten: untuk nama orang berbeda dengan font yang sama, tebakannya
jarang sama. Pola seluruh keluaran model, dirata-rata per potongan teks, jauh lebih stabil.
"""
import base64

import cv2
import numpy as np

from model.font_loader import font_session, preprocess_font_image

PIECE_RATIO = 2  # lebar satu potongan terhadap tingginya
MAX_PIECES = 12
# Gambar buram mengubah sidik font yang sama, jadi tidak dibandingkan. Bintik dan kompresi JPEG tidak.
MIN_SHARPNESS = 0.27


def _trim(image):
    gray = cv2.cvtColor(image, cv2.COLOR_RGB2GRAY)
    _, ink = cv2.threshold(gray, 0, 255, cv2.THRESH_BINARY_INV + cv2.THRESH_OTSU)
    points = cv2.findNonZero(ink)
    if points is None:
        return image
    x, y, w, h = cv2.boundingRect(points)
    return image[y:y + h, x:x + w]


def sharpness(image):
    """Ketajaman tepi huruf terhadap tinggi teksnya."""
    gray = cv2.cvtColor(image, cv2.COLOR_RGB2GRAY).astype(np.float32)
    scale = 64 / gray.shape[0]
    gray = cv2.resize(gray, None, fx=scale, fy=scale, interpolation=cv2.INTER_AREA if scale < 1 else cv2.INTER_LINEAR)
    dark, light = np.percentile(gray, [2, 98])
    edges = cv2.magnitude(cv2.Sobel(gray, cv2.CV_32F, 1, 0), cv2.Sobel(gray, cv2.CV_32F, 0, 1)) / 8
    return float(np.percentile(edges, 97) / max(light - dark, 1))


def _pieces(image):
    rows, cols = image.shape[:2]
    count = min(MAX_PIECES, max(1, round(cols / rows / PIECE_RATIO)))
    edges = [int(i * cols / count) for i in range(count + 1)]
    margin = max(1, rows // 6)
    return [
        cv2.copyMakeBorder(image[:, left:right], margin, margin, margin, margin, cv2.BORDER_REPLICATE)
        for left, right in zip(edges, edges[1:])
    ]


def signature(images):
    """Satu sidik untuk semua gambar teks yang sama, sebagai int8 base64. None kalau tidak cukup tajam."""
    images = [_trim(image) for image in images if min(image.shape[:2]) >= 4]
    vectors = []
    for piece in (piece for image in images if sharpness(image) >= MIN_SHARPNESS for piece in _pieces(image)):
        logits = font_session.run(None, {"input": preprocess_font_image(piece)})[0][0]
        logits = logits - logits.mean()
        vectors.append(logits / np.linalg.norm(logits))
    if not vectors:
        return None
    mean = np.mean(vectors, axis=0)
    # Dibandingkan di Certificate::fontComparison (Laravel)
    return base64.b64encode(np.round(mean / np.abs(mean).max() * 127).astype(np.int8).tobytes()).decode()


def add_font_signatures(checks, image):
    """Sidik font untuk tiap teks yang letaknya sudah ditemukan."""
    width = image.shape[1]
    for check in checks:
        if check.get("found"):
            boxes = [[round(side * width) for side in item["box"]] for item in check["found"]]
            check["font_signature"] = signature([image[top:bottom, left:right] for left, top, right, bottom in boxes])
