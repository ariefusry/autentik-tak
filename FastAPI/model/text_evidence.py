"""Letak teks yang cocok dengan isian, supaya hasil cocoknya bisa dilihat di gambar sertifikat."""
import base64

import cv2
from rapidfuzz import fuzz

from model.verdict import TEXT_FAIL, TEXT_PASS, _normalize, find_dates, text_score

PAGE_SIDE = 2000
MIN_PART = 4  # potongan lebih pendek dari ini cocok dengan banyak kata
MAX_PARTS = 4


def add_boxes(final_texts, font_results, image):
    """Letak tiap teks sebagai bagian dari lebar gambar, juga untuk arah tegak, supaya bentuk potongannya tetap benar."""
    width = image.shape[1]
    for item, font in zip(final_texts, font_results, strict=True):
        box = font["bbox"]
        item["box"] = [round(box[side] / width, 5) for side in ("x_min", "y_min", "x_max", "y_max")]


def page_image(image):
    """Gambar sertifikat yang dilihat pemeriksa, sebagai JPEG base64."""
    scale = min(1.0, PAGE_SIDE / max(image.shape[:2]))
    small = cv2.resize(image, None, fx=scale, fy=scale, interpolation=cv2.INTER_AREA)
    return base64.b64encode(cv2.imencode(".jpg", cv2.cvtColor(small, cv2.COLOR_RGB2BGR), [cv2.IMWRITE_JPEG_QUALITY, 82])[1].tobytes()).decode()


def _readings(item):
    return {item["easyocr"], item["trocr"]}


def _part_score(text, value):
    """Kemiripan satu potongan teks dengan isian. Isian bisa terpecah ke beberapa potongan."""
    part, whole = _normalize(text), _normalize(value)
    if len(part) < MIN_PART:
        return 0.0
    return text_score(text, value) if len(part) >= len(whole) else float(fuzz.partial_ratio(f" {part} ", f" {whole} "))


def locate_text(final_texts, values):
    """Teks yang memuat isian: satu teks utuh, potongan-potongannya, atau satu yang paling mirip."""
    values = [value for value in values if _normalize(value)]
    if not values:
        return []
    whole = max(final_texts, key=lambda item: max(text_score(t, v) for t in _readings(item) for v in values), default=None)
    if whole and max(text_score(t, v) for t in _readings(whole) for v in values) >= TEXT_PASS:
        return [whole]
    scores = [(max(_part_score(t, v) for t in _readings(item) for v in values), item) for item in final_texts]
    parts = [item for score, item in scores if score >= TEXT_PASS]
    if parts:
        return parts[:MAX_PARTS]
    best = max(scores, key=lambda pair: pair[0], default=(0, None))
    return [best[1]] if best[0] >= TEXT_FAIL else []


def locate_date(final_texts, day):
    if day is None:
        return []
    exact = [item for item in final_texts if any(day in find_dates(text) for text in _readings(item))]
    if exact:
        return exact[:1]
    for first, second in zip(final_texts, final_texts[1:]):
        if day in find_dates(f'{first["easyocr"]} {second["easyocr"]}'):
            return [first, second]
    return [item for item in final_texts if any(str(day.year) in text for text in _readings(item))][:1]


def add_evidence(checks, final_texts, nama, event_names, organizers, day):
    found = {
        "name": locate_text(final_texts, [nama]),
        "event_name": locate_text(final_texts, event_names[:1]),
        "organizer": locate_text(final_texts, organizers),
        "date": locate_date(final_texts, day),
    }
    for check in checks:
        if found.get(check["key"]):
            check["found"] = [{"text": item["easyocr"], "box": item["box"]} for item in found[check["key"]]]
