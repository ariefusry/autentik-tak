"""Mengukur OCR, perbandingan font, dan cek timpaan.

    python -m evaluation.run ocr
    python -m evaluation.run ocr --certificates FOLDER    PDF asli yang punya lapisan teks sebagai kunci jawaban
    python -m evaluation.run font
    python -m evaluation.run tamper [--certificates FOLDER --owner NAMA]

Yang dicetak dan disimpan ke evaluation/results.json hanya angka, tanpa isi sertifikat.
"""
import argparse
import itertools
import json
import re
import time
import unicodedata
from collections import Counter
from datetime import date
from pathlib import Path

import numpy as np

from evaluation.samples import BACKGROUNDS, FONTS, FORGERIES, NAME, NAMES, as_chat_photo, certificate, forge, font
from model.image_loader import load_image

RESULTS = Path(__file__).with_name("results.json")


def words(text):
    plain = unicodedata.normalize("NFKD", text).encode("ascii", "ignore").decode().lower()
    return [word for word in re.findall(r"[a-z0-9]+", plain) if len(word) > 1]


def genuine(folder):
    files = sorted(Path(folder).rglob("*")) if folder else []
    return [path.read_bytes() for path in files if path.suffix.lower() in (".pdf", ".jpg", ".jpeg", ".png")]


def text_layer(data):
    if not data.startswith(b"%PDF"):
        return ""
    import pypdfium2 as pdfium
    return pdfium.PdfDocument(data)[0].get_textpage().get_text_range()


def evaluate_ocr(folder, _):
    from model.ocr_loader import read_texts

    groups = {"fiktif, kiriman chat": []}
    for seed, kind in enumerate(BACKGROUNDS):
        image, texts, _ = certificate(kind, 5000 + seed)
        groups["fiktif, kiriman chat"].append((as_chat_photo(image), " ".join(text for text, _ in texts)))
    for data in genuine(folder):
        truth = text_layer(data)
        if len(truth) > 50:
            image = load_image(data)
            groups.setdefault("asli", []).append((image, truth))
            groups.setdefault("asli, kiriman chat", []).append((as_chat_photo(image), truth))

    result = {}
    for group, items in groups.items():
        count = Counter()
        for image, truth in items:
            start = time.perf_counter()
            read = Counter(words(" ".join(text for _, text, _ in read_texts(image))))
            count["seconds"] += time.perf_counter() - start
            wanted = Counter(words(truth))
            count["words"] += wanted.total()
            count["right"] += (wanted & read).total()
            numbers = Counter({word: n for word, n in wanted.items() if any(c.isdigit() for c in word)})
            count["numbers"] += numbers.total()
            count["numbers_right"] += (numbers & read).total()
        result[group] = {
            "sertifikat": len(items),
            "kata_benar": round(count["right"] / count["words"], 3),
            "angka_benar": round(count["numbers_right"] / count["numbers"], 3),
            "detik_per_gambar": round(count["seconds"] / len(items), 1),
        }
    return result


def evaluate_font(*_):
    """Setiap font menulis empat nama. Font sama harus dianggap sama, font lain harus dianggap beda."""
    import base64

    from PIL import Image, ImageDraw

    from model.font_signature import signature

    rng = np.random.default_rng(7)
    signatures = []
    for face in FONTS:
        for text in rng.choice(NAMES, 4, replace=False):
            style = font(face, int(rng.choice([48, 64, 80])))
            left, top, right, bottom = style.getbbox(text)
            image = Image.new("RGB", (right - left + 16, bottom - top + 16), (250, 240, 220))
            ImageDraw.Draw(image).text((8 - left, 8 - top), text, font=style, fill=(30, 30, 30))
            vector = np.frombuffer(base64.b64decode(signature([np.array(image)])), np.int8).astype(float)
            signatures.append((face, vector / np.linalg.norm(vector)))
    pairs = [(a[0] == b[0], a[1] @ b[1] >= 0.7) for a, b in itertools.combinations(signatures, 2)]
    same = [match for equal, match in pairs if equal]
    other = [match for equal, match in pairs if not equal]
    return {
        "font": len(FONTS),
        "font_sama_dikenali": round(float(np.mean(same)), 3),
        "font_beda_dianggap_sama": round(float(np.mean(other)), 3),
    }


def evaluate_tamper(folder, owner):
    """"ditandai" berarti nama ditandai (putusan Palsu). "tertahan" berarti putusannya tidak bisa Asli."""
    from model.ocr_loader import read_texts
    from model.tamper import check_tamper

    def check(image, name, data=b""):
        texts = [(text, box) for box, text, confidence in read_texts(image) if confidence >= 0.3]
        return check_tamper(data, image, texts, name)["code"]

    codes = {}
    for seed, kind in enumerate(BACKGROUNDS):
        image, texts, rng = certificate(kind, 9000 + seed)
        versions = {"fiktif tanpa suntingan": (image, texts[NAME][0])}
        versions.update({f"nama diganti, {how}": forge(image, texts, how, rng) for how in FORGERIES})
        for group, (version, name) in versions.items():
            for picture in (version, as_chat_photo(version)):
                codes.setdefault(group, Counter())[check(picture, name)] += 1
    for data in genuine(folder):
        # Sebagian tanda hanya dicari di nama, jadi tanpa --owner salah tuduhnya tidak semua terlihat
        image = load_image(data)
        codes.setdefault("asli milik sendiri", Counter())[check(image, owner, data)] += 1
        codes.setdefault("asli milik sendiri, kiriman chat", Counter())[check(as_chat_photo(image), owner)] += 1
    return {group: {"gambar": count.total(), **dict(count)} for group, count in codes.items()}


def main():
    parser = argparse.ArgumentParser(description=__doc__, formatter_class=argparse.RawDescriptionHelpFormatter)
    parser.add_argument("part", choices=["ocr", "font", "tamper"])
    parser.add_argument("--certificates", help="folder sertifikat asli, tidak ikut disimpan")
    parser.add_argument("--owner", help="nama di sertifikat asli, tidak ikut disimpan")
    arguments = parser.parse_args()
    result = {"ocr": evaluate_ocr, "font": evaluate_font, "tamper": evaluate_tamper}[arguments.part](arguments.certificates, arguments.owner)
    saved = json.loads(RESULTS.read_text(encoding="utf-8")) if RESULTS.exists() else {}
    saved[arguments.part] = {"tanggal": date.today().isoformat(), "hasil": result}
    RESULTS.write_text(json.dumps(saved, indent=2, ensure_ascii=False) + "\n", encoding="utf-8")
    print(json.dumps(result, indent=2, ensure_ascii=False))


if __name__ == "__main__":
    main()
