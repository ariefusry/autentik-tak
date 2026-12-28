"""Mencari teks yang ditimpa. Aturan murni, tanpa model.

Tiga tanda yang dicari:
1. PDF: teks lama masih ada di bawah objek yang digambar belakangan.
2. Piksel: latar di sekitar teks lebih bersih daripada semua sisi di luarnya padahal
   warnanya sama. Pelat warna dari desain asli tidak dihitung karena warnanya berbeda.
   Satu sisi yang ramai saja belum cukup, karena bisa berasal dari tanda tangan atau logo.
3. Warna: latar teks sedikit lebih terang atau lebih gelap daripada semua sisi di luarnya.
   Mata baru melihatnya kalau gamma dinaikkan; di sini selisihnya dihitung langsung.

Pelat warna juga dicurigai kalau hanya nama yang memilikinya dan tidak ada teks lain yang berpelat.

Dua tanda lagi hanya dicari di nama dan paling jauh berarti "tidak bisa dipastikan", karena logo
di berkas asli kadang punya tanda yang sama:
4. Sambungan: warna latar patah lurus di atas dan di bawah nama, tetapi tidak berlanjut ke samping.
5. Kembaran: tekstur acak di sekitar nama muncul lagi persis di tempat lain.

Latar yang memang polos tidak bisa dinilai dengan cara kedua, hanya dengan cara ketiga.
Timpaan dengan warna yang persis sama di latar polos tidak bisa ditemukan. Tanda dari cara
kedua dan ketiga berarti "palsu" kalau ada di nama. Di teks lain hanya "tidak bisa dipastikan",
karena tanggal dan nomor di berkas asli kadang ikut tertandai (TAMPER_FAIL mengubahnya untuk cara kedua).
"""
import base64
import ctypes
import os

import cv2
import numpy as np
import pypdfium2 as pdfium
import pypdfium2.raw as raw
from rapidfuzz import fuzz

from model.verdict import TEXT_PASS, _normalize, text_score

SUSPECT = float(os.getenv("TAMPER_SUSPECT", "0.6"))
FAIL = float(os.getenv("TAMPER_FAIL") or "inf")
MAX_COLOR_GAP = float(os.getenv("TAMPER_MAX_COLOR_GAP", "12"))
# Noise di sisi luar yang paling tenang; di bawah ini latar dianggap polos.
MIN_NOISE = float(os.getenv("TAMPER_MIN_NOISE", "0.05"))
# Selisih warna latar teks dengan semua sisi luarnya, skala 0-255.
SHADE_GAP = float(os.getenv("TAMPER_SHADE_GAP", "1.5"))
# Di bawah selisih ini dua latar dianggap satu warna.
CONTINUES = 0.75
# Di antara huruf yang rapat hanya ada tepi huruf yang buram, bukan latar.
MIN_CORE_SHARE = 0.08
# Selisih warna dibanding simpangan baku latar teks itu sendiri.
MIN_GAP_TO_SPREAD = 0.9
# Bagian latar di sekitar nama yang warnanya sama persis (beda paling banyak 1).
PLAIN_SHARE = float(os.getenv("TAMPER_PLAIN_SHARE", "0.98"))

# Sambungan: patahan warna (0-255) dan perbandingannya dengan patahan terbesar di sekitarnya.
SEAM_STEP = 3.5
SEAM_RATIO = 3.0
# Kembaran: selisih kemiripan nama dengan kemiripan latar kosong di dekatnya.
TWIN_MARGIN = 0.2
TWIN_MIN_NOISE = 1.5

MIN_TEXT_HEIGHT = 12
MIN_PIXELS = 80
PREVIEW_SIDE = 1400


def _patch_score(gray, image, box):
    """log2(noise sisi luar paling tenang / noise dalam) di latar teks, atau None kalau tidak bisa dinilai."""
    x0, y0, x1, y1 = box
    height = y1 - y0
    pad, reach = max(2, int(0.1 * height)), max(12, int(1.2 * height))
    rows, cols = gray.shape
    left, top = max(0, x0 - reach), max(0, y0 - reach)
    right, bottom = min(cols, x1 + reach), min(rows, y1 + reach)
    area = gray[top:bottom, left:right]

    kernel = min(99, max(3, int(height * 0.9) | 1))
    background = cv2.medianBlur(area, kernel).astype(np.float32)
    area = area.astype(np.float32)
    ink = cv2.dilate((np.abs(area - background) > 14).astype(np.uint8), np.ones((7, 7))) > 0
    inside = np.zeros_like(ink)
    inside[max(0, y0 - pad - top):y1 + pad - top, max(0, x0 - pad - left):x1 + pad - left] = True

    inner, outer = inside & ~ink, ~inside & ~ink
    if inner.sum() < MIN_PIXELS or outer.sum() < MIN_PIXELS:
        return None
    noise = np.abs(area - cv2.GaussianBlur(area, (0, 0), 1.2))
    ys, xs = np.mgrid[0:area.shape[0], 0:area.shape[1]]
    sides = (ys < y0 - pad - top, ys >= y1 + pad - top, xs < x0 - pad - left, xs >= x1 + pad - left)
    noise_in = float(noise[inner].mean())
    noise_out = min(
        (float(noise[outer & side].mean()) for side in sides if (outer & side).sum() >= MIN_PIXELS),
        default=0.0,
    )
    if noise_out < MIN_NOISE:
        return None
    colors = image[top:bottom, left:right]
    gap = np.abs(np.median(colors[inner], axis=0) - np.median(colors[outer], axis=0)).max()
    if gap > MAX_COLOR_GAP:
        return 0.0
    score = np.log2((noise_out + 0.05) / (noise_in + 0.05))
    # Pola jarang seperti titik bisa kebetulan tertutup huruf semua. Noise yang merata tidak.
    spread_in = np.percentile(noise[inner], 75)
    spread_out = min(np.percentile(noise[outer & side], 75) for side in sides if (outer & side).sum() >= MIN_PIXELS)
    return float(min(score, np.log2((spread_out + 0.05) / (spread_in + 0.05))))


def _shade_gap(gray, image, box, limit):
    """Selisih warna latar teks dengan sisi luar yang paling mirip. 0 kalau arahnya tidak sama di semua sisi.

    Selisih di atas limit dianggap pelat dari desain dan hasilnya juga 0."""
    x0, y0, x1, y1 = box
    height = y1 - y0
    pad, reach, skip = max(2, int(0.1 * height)), max(12, int(1.2 * height)), max(4, int(0.35 * height))
    rows, cols = gray.shape
    left, top = max(0, x0 - reach), max(0, y0 - reach)
    window = np.s_[top:min(rows, y1 + reach), left:min(cols, x1 + reach)]

    area = gray[window]
    background = cv2.medianBlur(area, min(99, max(3, int(height * 0.9) | 1)))
    ink = cv2.dilate((cv2.absdiff(area, background) > 14).astype(np.uint8), np.ones((7, 7))) > 0
    colors = image[window].astype(np.float32)
    x0, x1, y0, y1 = x0 - pad - left, x1 + pad - left, y0 - pad - top, y1 + pad - top
    ys, xs = np.mgrid[0:area.shape[0], 0:area.shape[1]]
    across = (xs >= x0) & (xs < x1)

    def shade(mask):
        # Median dan rata-rata harus sepakat, supaya bercak JPEG di sekitar huruf tidak ikut terhitung
        pixels = colors[mask & ~ink]
        return np.concatenate([np.median(pixels, axis=0), pixels.mean(axis=0)]) if len(pixels) >= MIN_PIXELS else None

    third = (x1 - x0) / 3
    # Kotak penutup bisa lebih sempit dari kotak teks, jadi bagian yang lebih dalam diukur juga
    found = 0.0
    for inset in (0, pad + max(2, int(0.15 * height))):
        level = (ys >= y0 + inset) & (ys < y1 - inset)
        inside = level & (xs >= x0 + inset) & (xs < x1 - inset)
        if inset and (inside & ~ink).sum() < MIN_CORE_SHARE * inside.sum():
            continue
        # Tepi timpaan dilewati karena batasnya bisa lebih lebar dari kotak teks
        sides = (across & (ys < y0 - skip), across & (ys >= y1 + skip), level & (xs < x0 - skip), level & (xs >= x1 + skip))
        outer = [color for color in map(shade, sides) if color is not None]
        thirds = [shade(inside & (xs >= x0 + i * third) & (xs < x0 + (i + 1) * third)) for i in range(3)]
        if inset and any(part is None for part in thirds):
            continue
        gap = _even_gap([shade(inside), *thirds], outer, limit)
        # Selisih yang kalah dari sebaran warnanya sendiri berasal dari bercak JPEG di sekitar huruf
        if gap and gap >= MIN_GAP_TO_SPREAD * colors[inside & ~ink].std(axis=0).max():
            found = max(found, gap)
    return found


def _even_gap(inner, outer, limit):
    """inner: warna seluruh bagian dalam, lalu sepertiga kiri, tengah, dan kanannya."""
    if inner[0] is None or len(outer) < 3:
        return 0.0
    gaps = inner[0] - np.array(outer)
    # Teks pengganti sering lebih pendek dari kotak penutupnya. Satu ujung yang warnanya
    # sama dengan latar teks berarti kotaknya masih berlanjut ke sana.
    if len(outer) == 4:
        ends = np.abs(gaps[2:]).max(axis=1)
        if ends.min() < CONTINUES < ends.max():
            gaps = np.delete(gaps, 2 + ends.argmin(), axis=0)
    if np.abs(gaps).max() > limit:
        return 0.0
    same_direction = (gaps > 0).all(axis=0) | (gaps < 0).all(axis=0)
    gap = (np.abs(gaps).min(axis=0) * same_direction).reshape(2, 3).min(axis=0).max()

    # Latar timpaan seragam dari kiri ke kanan, gradasi dari desain asli tidak
    parts = [part for part in inner[1:] if part is not None]
    if parts and np.ptp(parts, axis=0).max() > gap / 2 + 0.5:
        return 0.0
    return float(gap)


def _is_name(text, name):
    # OCR bisa memecah nama menjadi beberapa potong
    return len(_normalize(text)) >= 4 and fuzz.partial_ratio(_normalize(text), _normalize(name)) >= TEXT_PASS


def _visible_gap(gray, image, box):
    """Seperti _shade_gap tanpa batas atas. Kotak penutup bisa lebih pendek dari teks barunya, jadi tiap paruh diukur juga."""
    x0, y0, x1, y1 = box
    middle = (x0 + x1) // 2
    return max(_shade_gap(gray, image, part, float("inf")) for part in (box, (x0, y0, middle, y1), (middle, y0, x1, y1)))


def _only_name_has_plate(gray, image, texts, name):
    """Kotak yang jelas beda warna di belakang nama saja. Desain asli biasanya memberi pelat ke teks lain juga."""
    def has_plate(box):
        return _visible_gap(gray, image, box) >= SHADE_GAP

    names = [box for text, box in texts if _is_name(text, name)]
    others = [box for text, box in texts if not _is_name(text, name)]
    return bool(others) and any(map(has_plate, names)) and not any(map(has_plate, others))


def _ink(gray, height, grow):
    background = cv2.medianBlur(gray, min(99, max(3, int(height * 0.9) | 1)))
    return cv2.dilate((cv2.absdiff(gray, background) > 14).astype(np.uint8), np.ones((grow, grow)))


def _has_seams(gray, image, box):
    """Latar yang ditempel patah lurus di atas dan bawah nama. Garis atau pita dari desain berlanjut ke samping."""
    x0, y0, x1, y1 = box
    height, span = y1 - y0, 3
    rows, cols = gray.shape
    left, right = max(0, x0 - 3 * height), min(cols, x1 + 3 * height)
    top, bottom = max(0, int(y0 - 2.6 * height)), min(rows, int(y1 + 2.6 * height))
    ink = _ink(gray[top:bottom, left:right], height, 7)
    colors = np.cumsum(np.pad(image[top:bottom, left:right].astype(np.float32), ((1, 0), (0, 0), (0, 0))), axis=0)
    inked = np.cumsum(np.pad(ink.astype(np.int32), ((1, 0), (0, 0))), axis=0)
    # Beda rata-rata tiga baris di bawah dan di atas tiap baris, yang bebas dari tulisan
    at = np.arange(span, bottom - top - span)
    step = np.abs((colors[at + 1 + span] - colors[at + 1]) - (colors[at] - colors[at - span])).max(axis=2) / span
    clear = inked[at + 1 + span] == inked[at - span]
    xs, ys = np.arange(left, right), at + top
    margin = 0.05 * (x1 - x0)
    inside = (xs >= x0 + margin) & (xs < x1 - margin)
    beside = (xs < x0 - 0.6 * height) | (xs >= x1 + 0.6 * height)
    if beside.sum() < MIN_PIXELS or inside.sum() < 20:
        return False

    def per_row(columns, share):
        count = clear[:, columns].sum(axis=1)
        mean = (step[:, columns] * clear[:, columns]).sum(axis=1) / np.maximum(count, 1)
        return np.where(count >= share * columns.sum(), mean, np.nan)

    here, aside = per_row(inside, 0.5), per_row(beside, 0.3)
    away = ((ys < y0 - height) | (ys >= y1 + height)) & np.isfinite(here)
    if away.sum() < 0.4 * height:
        return False
    usual = np.percentile(here[away], 90)
    for near in ((ys >= y0 - 0.8 * height) & (ys < y0 + 0.2 * height), (ys >= y1 - 0.2 * height) & (ys < y1 + 0.8 * height)):
        near &= np.isfinite(here)
        if near.sum() < span:
            return False
        row = int(np.argmax(np.where(near, here, -1)))
        around = aside[max(0, row - 1):row + 2]
        level = max([usual, *around[np.isfinite(around)]]) + 0.35
        if here[row] < SEAM_STEP or here[row] / level < SEAM_RATIO:
            return False
    return True


def _has_twin(gray, box):
    """Tekstur acak tidak pernah berulang persis, kecuali kalau disalin. Pola teratur berulang di latar kosong juga."""
    x0, y0, x1, y1 = box
    height, pad = y1 - y0, max(2, int(0.1 * (y1 - y0)))
    rows, cols = gray.shape
    top, bottom, wide = max(0, y0 - pad), min(rows, y1 + pad), x1 - x0
    tall = bottom - top
    mask = 1 - _ink(gray, height, 11)
    around = mask[top:bottom, x0:x1].astype(np.float32)
    page = gray.astype(np.float32)
    area = page[top:bottom, x0:x1]
    smooth = cv2.GaussianBlur(page, (0, 0), 1.2)[top:bottom, x0:x1]
    if around.sum() < 4 * MIN_PIXELS or np.abs(area - smooth)[around > 0].mean() < TWIN_MIN_NOISE / 2:
        return False

    def best_match(x, y):
        found = cv2.matchTemplate(page, page[y:y + tall, x:x + wide], cv2.TM_CCOEFF_NORMED, mask=around)
        found[~np.isfinite(found) | (found > 1.001)] = -1
        found[max(0, y - tall // 2):y + tall // 2 + 1, max(0, x - tall // 2):x + tall // 2 + 1] = -1
        return float(found.max())

    empty = [
        (x, y)
        for x, y in ((x0, top + 2 * tall), (x0, top - 2 * tall), (x0 - wide - tall, top), (x1 + tall, top))
        if x >= 0 and y >= 0 and x + wide <= cols and y + tall <= rows and mask[y:y + tall, x:x + wide].mean() > 0.99
    ]
    return bool(empty) and best_match(x0, top) - max(best_match(x, y) for x, y in empty) >= TWIN_MARGIN


def find_pasted_name(image, texts, name):
    """Potongan nama yang latarnya tampak ditempel."""
    gray = cv2.cvtColor(image, cv2.COLOR_RGB2GRAY)
    rows, cols = gray.shape
    return [
        {"text": text, "score": None, "box": [box[0] / cols, box[1] / rows, box[2] / cols, box[3] / rows]}
        for text, box in texts
        if box[3] - box[1] >= MIN_TEXT_HEIGHT and _is_name(text, name) and (_has_seams(gray, image, box) or _has_twin(gray, box))
    ]


def find_patches(image, texts, name=None):
    """texts: daftar (teks, (x0, y0, x1, y1)). Hasil: (area mencurigakan, jumlah teks yang bisa dinilai)."""
    gray = cv2.cvtColor(image, cv2.COLOR_RGB2GRAY)
    rows, cols = gray.shape
    texts = [(text, box) for text, box in texts if box[3] - box[1] >= MIN_TEXT_HEIGHT]
    name_plate = bool(name) and _only_name_has_plate(gray, image, texts, name)
    regions, tested = [], 0
    for text, box in texts:
        score = _patch_score(gray, image, box)
        tested += score is not None
        suspect = score is not None and score >= SUSPECT
        gap = _visible_gap(gray, image, box) if name_plate and _is_name(text, name) else _shade_gap(gray, image, box, MAX_COLOR_GAP)
        if suspect or gap >= SHADE_GAP:
            regions.append({
                "text": text,
                "score": round(score, 2) if suspect else None,
                "box": [box[0] / cols, box[1] / rows, box[2] / cols, box[3] / rows],
            })
    return regions, tested


def _is_plain(image, box):
    x0, y0, x1, y1 = box
    reach = int(1.2 * (y1 - y0))
    area = image[max(0, y0 - reach):y1 + reach, max(0, x0 - reach):x1 + reach].astype(np.int16)
    away = np.abs(area - np.median(area.reshape(-1, 3), axis=0)).max(axis=2)
    ink = cv2.dilate((away > 14).astype(np.uint8), np.ones((17, 17))) > 0
    rest = away[~ink]
    return len(rest) >= MIN_PIXELS and float((rest <= 1).mean()) >= PLAIN_SHARE


def name_can_be_replaced_unseen(data, image, texts, name):
    """Nama hanya berupa gambar di latar polos: kotak sewarna di atasnya tidak meninggalkan beda piksel."""
    if data[:1024].lstrip().startswith(b"%PDF"):
        document = pdfium.PdfDocument(data)
        try:
            if text_score(document[0].get_textpage().get_text_range(), name) >= TEXT_PASS:
                return False
        finally:
            document.close()
    return any(_is_name(text, name) and _is_plain(image, box) for text, box in texts)


def _is_opaque_cover(obj):
    if obj.type == raw.FPDF_PAGEOBJ_IMAGE:
        # Gambar tembus pandang (logo, tanda tangan) tidak menutupi teks.
        return not raw.FPDFPageObj_HasTransparency(obj.raw)
    if obj.type != raw.FPDF_PAGEOBJ_PATH or raw.FPDFPageObj_HasTransparency(obj.raw):
        return False
    mode, stroke = ctypes.c_int(), ctypes.c_int()
    if not raw.FPDFPath_GetDrawMode(obj.raw, mode, stroke) or mode.value == raw.FPDF_FILLMODE_NONE:
        return False
    # Hanya persegi; bentuk hiasan punya kotak pembatas yang jauh lebih besar dari isinya.
    return raw.FPDFPath_CountSegments(obj.raw) in (4, 5)


def find_covered_text(data):
    """Teks PDF yang tertutup objek lebih baru lalu ditulisi teks lain di tempat yang sama."""
    document = pdfium.PdfDocument(data)
    try:
        page = document[0]
        width, height = page.get_size()
        textpage = page.get_textpage()
        texts, covered, regions = [], [], []
        for obj in page.get_objects(max_depth=1):
            box = obj.get_bounds()
            if obj.type == raw.FPDF_PAGEOBJ_TEXT:
                length = raw.FPDFTextObj_GetText(obj.raw, textpage.raw, None, 0)
                buffer = (raw.FPDF_WCHAR * max(1, length // 2))()
                raw.FPDFTextObj_GetText(obj.raw, textpage.raw, buffer, length)
                text = bytes(buffer).decode("utf-16-le", "ignore").strip("\0 ")
                if not text:
                    continue
                if any(_overlap(box, old) > 0.3 for old in covered):
                    regions.append({
                        "text": text,
                        "score": None,
                        "box": [box[0] / width, 1 - box[3] / height, box[2] / width, 1 - box[1] / height],
                    })
                texts.append(box)
            elif _is_opaque_cover(obj):
                hidden = [old for old in texts if _overlap(old, box) > 0.9]
                covered += hidden
                texts = [old for old in texts if old not in hidden]
        return regions
    finally:
        document.close()


def _overlap(box, other):
    """Bagian box yang tertutup other, 0 sampai 1."""
    wide = min(box[2], other[2]) - max(box[0], other[0])
    tall = min(box[3], other[3]) - max(box[1], other[1])
    area = (box[2] - box[0]) * (box[3] - box[1])
    return wide * tall / area if wide > 0 and tall > 0 and area > 0 else 0.0


def check_tamper(data, image, texts, name=None, name_known=False):
    """name_known: nama sudah cocok dengan daftar hadir atau catatan resmi, jadi gambar di latar polos tidak masalah."""
    covered = find_covered_text(data) if data[:1024].lstrip().startswith(b"%PDF") else []
    patches, tested = find_patches(image, texts, name)
    top = max((region["score"] for region in patches if region["score"] is not None), default=None)
    if covered:
        status, code = "fail", "tamper_covered_text"
    elif name and any(_is_name(region["text"], name) for region in patches):
        status, code = "fail", "tamper_name"
    elif top is not None and top >= FAIL:
        status, code = "fail", "tamper_patch"
    elif patches or (patches := find_pasted_name(image, texts, name) if name else []):
        status, code = "unclear", "tamper_suspect"
    elif name and not name_known and name_can_be_replaced_unseen(data, image, texts, name):
        status, code = "unclear", "tamper_plain_image"
    elif tested:
        status, code = "pass", "tamper_none"
    else:
        status, code = "skipped", "tamper_not_testable"
    return {"key": "tamper", "status": status, "code": code, "score": top, "regions": covered + patches}


def draw_preview(image, regions):
    """Gambar sertifikat dengan kotak merah di area mencurigakan, sebagai JPEG base64."""
    if not regions:
        return None
    rows, cols = image.shape[:2]
    scale = min(1.0, PREVIEW_SIDE / max(rows, cols))
    preview = cv2.cvtColor(cv2.resize(image, None, fx=scale, fy=scale, interpolation=cv2.INTER_AREA), cv2.COLOR_RGB2BGR)
    rows, cols = preview.shape[:2]
    for region in regions:
        x0, y0, x1, y1 = region["box"]
        cv2.rectangle(preview, (int(x0 * cols) - 4, int(y0 * rows) - 4), (int(x1 * cols) + 4, int(y1 * rows) + 4), (0, 0, 220), 3)
    return base64.b64encode(cv2.imencode(".jpg", preview, [cv2.IMWRITE_JPEG_QUALITY, 85])[1].tobytes()).decode()
