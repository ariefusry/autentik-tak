"""QR di sertifikat yang menuju halaman validasi resmi penerbitnya.

Isi QR ditulis oleh siapa pun yang membuat berkas, jadi hanya alamat resmi di bawah ini
yang dibuka. QR ke situs lain diabaikan: halaman palsu mudah dibuat.
"""
import re
from collections import Counter
from html.parser import HTMLParser
from urllib.parse import urlsplit

import httpx
import zxingcpp

from model.verdict import _check, _normalize, check_text, find_dates

HOST = "igracias.telkomuniversity.ac.id"
PATH = "/LACValidation/"
MAX_BYTES = 200_000


def _is_official(link):
    try:
        parts = urlsplit(link)
    except ValueError:
        return False
    return parts.scheme == "https" and parts.netloc == HOST and parts.path.startswith(PATH) and ".." not in parts.path


def find_official_link(image):
    """Tautan resmi dari QR di gambar, atau None."""
    codes = zxingcpp.read_barcodes(image, formats=zxingcpp.BarcodeFormat.QRCode)
    return next((code.text for code in codes if _is_official(code.text)), None)


def fetch_page(link):
    """HTML halaman resmi, atau None kalau tidak bisa dibuka."""
    try:
        # Pengalihan tidak diikuti, supaya alamat akhirnya tetap alamat resmi
        with httpx.stream("GET", link, timeout=10, follow_redirects=False) as response:
            if response.status_code != 200:
                return None
            body = b""
            for chunk in response.iter_bytes():
                body += chunk
                if len(body) > MAX_BYTES:
                    return None
            return body.decode("utf-8", "replace")
    except httpx.HTTPError as error:
        print(f"Halaman validasi gagal dibuka: {type(error).__name__}")
        return None


class _Cells(HTMLParser):
    def __init__(self):
        super().__init__()
        self.cells, self.open = [], False

    def handle_starttag(self, tag, attrs):
        if tag == "td":
            self.cells.append("")
            self.open = True

    def handle_endtag(self, tag):
        if tag == "td":
            self.open = False

    def handle_data(self, data):
        if self.open:
            self.cells[-1] += data


def read_record(html):
    """Isi catatan resmi. {} kalau dinyatakan tidak valid, None kalau bentuk halamannya tidak dikenal."""
    parser = _Cells()
    parser.feed(html)
    cells = [" ".join(cell.split()) for cell in parser.cells]
    after = {label: cells[i + 2] for i, label in enumerate(cells[:-2]) if cells[i + 1] == ":"}
    scores = [value for label, value in zip(cells, cells[1:]) if re.search(r"[A-Za-z]", label) and re.fullmatch(r"\d+(?:[.,]\d+)?", value)]
    if after.get("Nama Peserta") and after.get("Tipe Tes") and find_dates(after.get("Tanggal Tes")) and scores:
        return {"name": after["Nama Peserta"], "type": after["Tipe Tes"], "dates": find_dates(after["Tanggal Tes"]), "scores": scores}
    return {} if re.search(r"tidak\s+valid", html, re.IGNORECASE) else None


def compare(record, ocr_text, nama):
    """Nama dibandingkan dengan data yang diisi; jenis tes, tanggal, dan nilai dengan tulisan di sertifikat."""
    if record is None:
        return _check("official", "skipped", "official_unavailable")
    if not record:
        return _check("official", "fail", "official_not_registered")
    owner = check_text("name", record["name"], nama)["status"]
    # Bukan salah ketik: namanya memang tertulis di sertifikat, tetapi catatan resminya milik orang lain
    if owner == "fail" and check_text("name", ocr_text, nama)["status"] == "pass":
        return _check("official", "fail", "official_other_owner")
    if owner != "pass":
        return _check("official", "fail", "official_name_mismatch")
    text = _normalize(ocr_text).replace(" ", "")
    kinds = [word for word in _normalize(record["type"]).split() if len(word) >= 4 and word != "online"]
    # Dihitung jumlahnya, karena beberapa bagian tes bisa bernilai sama
    numbers = Counter(number.replace(",", ".") for number in re.findall(r"\d+(?:[.,]\d+)?", ocr_text))
    scores = Counter(score.replace(",", ".") for score in record["scores"])
    if (
        any(kind in text for kind in kinds)
        and record["dates"] & find_dates(ocr_text)
        and scores <= numbers
    ):
        return _check("official", "pass", "official_match")
    # Bisa nilai yang diubah, bisa juga OCR yang salah baca
    return _check("official", "unclear", "official_detail_mismatch")


def check_official(image, ocr_text, nama):
    """None kalau sertifikat tidak punya QR ke halaman resmi yang dikenal."""
    link = find_official_link(image)
    if link is None:
        return None
    html = fetch_page(link)
    return compare(read_record(html) if html is not None else None, ocr_text, nama)
