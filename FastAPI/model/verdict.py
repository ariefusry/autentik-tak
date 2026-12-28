"""Aturan putusan sertifikat eksternal. Tanpa model ML supaya mudah diuji."""
import os
import re
from datetime import date

from rapidfuzz import fuzz, process
from rapidfuzz.distance import Levenshtein

ASLI = "asli"
PALSU = "palsu"
TIDAK_PASTI = "tidak_pasti"

TEXT_PASS = float(os.getenv("TEXT_MATCH_PASS", "85"))
TEXT_FAIL = float(os.getenv("TEXT_MATCH_FAIL", "60"))
MIN_TEXT_CHARS = 3

MONTHS = {
    "januari": 1, "january": 1, "jan": 1,
    "februari": 2, "february": 2, "feb": 2,
    "maret": 3, "march": 3, "mar": 3,
    "april": 4, "apr": 4,
    "mei": 5, "may": 5,
    "juni": 6, "june": 6, "jun": 6,
    "juli": 7, "july": 7, "jul": 7,
    "agustus": 8, "august": 8, "agu": 8, "aug": 8,
    "september": 9, "sep": 9, "sept": 9,
    "oktober": 10, "october": 10, "okt": 10, "oct": 10,
    "november": 11, "nov": 11,
    "desember": 12, "december": 12, "des": 12, "dec": 12,
}


def _check(key, status, code, score=None):
    return {"key": key, "status": status, "code": code, "score": score}


def _normalize(text):
    return " ".join(re.findall(r"\w+", (text or "").casefold()))


def text_score(haystack, value):
    """Kemiripan 0-100 antara value dan bagian haystack yang paling mirip."""
    haystack, value = _normalize(haystack), _normalize(value)
    if not haystack or not value:
        return 0.0
    # Spasi di kedua sisi mencegah "ani" cocok di tengah kata lain.
    haystack, value = f" {haystack} ", f" {value} "
    if len(haystack) < len(value):
        return float(fuzz.ratio(haystack, value))
    return float(fuzz.partial_ratio(value, haystack))


def check_text(key, ocr_text, value):
    if len(_normalize(value).replace(" ", "")) < MIN_TEXT_CHARS:
        return _check(key, "unclear", "value_too_short", 0.0)
    if not _normalize(ocr_text):
        return _check(key, "unclear", "ocr_empty", 0.0)
    score = round(text_score(ocr_text, value), 1)
    if score >= TEXT_PASS:
        return _check(key, "pass", "text_match", score)
    if score < TEXT_FAIL:
        return _check(key, "fail", "text_mismatch", score)
    return _check(key, "unclear", "text_partial", score)


def _month(word):
    word = word.casefold()
    if word in MONTHS:
        return MONTHS[word]
    if len(word) < 4:
        return None
    # Toleransi salah baca OCR, misalnya "0ktober".
    hit = process.extractOne(word, [m for m in MONTHS if len(m) >= 4], scorer=fuzz.ratio, score_cutoff=80)
    return MONTHS[hit[0]] if hit else None


def find_dates(text):
    """Semua tanggal lengkap di teks, format Indonesia maupun Inggris."""
    text = text or ""
    raw = []
    for y, m, d in re.findall(r"\b(\d{4})[-/.](\d{1,2})[-/.](\d{1,2})\b", text):
        raw.append((y, int(m), d))
    for d, m, y in re.findall(r"\b(\d{1,2})[-/.](\d{1,2})[-/.](\d{4})\b", text):
        raw.append((y, int(m), d))
    for d, m, y in re.findall(r"\b(\d{1,2})(?:st|nd|rd|th)?\s+(\w{3,9})\.?(?:,\s*|\s+)(\d{4})\b", text):
        raw.append((y, _month(m), d))
    for m, d, y in re.findall(r"\b(\w{3,9})\.?\s+(\d{1,2})(?:st|nd|rd|th)?(?:,\s*|\s+)(\d{4})\b", text):
        raw.append((y, _month(m), d))

    found = set()
    for y, m, d in raw:
        try:
            found.add(date(int(y), m, int(d)))
        except (TypeError, ValueError):
            continue
    return found


def check_date(ocr_text, event_date):
    if event_date is None:
        return _check("date", "unclear", "date_not_given")
    found = find_dates(ocr_text)
    if not found:
        # Sebagian sertifikat hanya memuat tahun, misalnya "INTERFEST 2024".
        if re.search(rf"(?<!\d){event_date.year}(?!\d)", ocr_text or ""):
            return _check("date", "pass", "date_year_only")
        return _check("date", "unclear", "date_not_read")
    if event_date in found:
        return _check("date", "pass", "date_match")
    return _check("date", "fail", "date_mismatch")


def mentions_month(text, day):
    """Tanggal di sertifikat bisa tanggal terbit, jadi cukup bulan dan tahun yang sama."""
    if day is None:
        return False
    if any((found.year, found.month) == (day.year, day.month) for found in find_dates(text)):
        return True
    return any(_month(word) == day.month for word in re.findall(rf"\b([^\W\d_]{{3,9}})\.?,?\s+{day.year}\b", text))


def page_text(item):
    return " ".join(item.get(key) or "" for key in ("title", "description", "page"))


def match_page(item, event_names, organizer, event_date):
    """Bagian bukti acara yang dimuat satu halaman."""
    text = page_text(item)
    names = [n for n in event_names if len(_normalize(n).replace(" ", "")) >= MIN_TEXT_CHARS]
    return {
        "event": any(text_score(text, n) >= TEXT_PASS for n in names),
        "organizer": check_text("organizer", text, organizer)["status"] == "pass",
        "month": mentions_month(text, event_date),
    }


def nearest_page(results, event_names, organizer, event_date):
    """Halaman yang memuat paling banyak bagian bukti, atau None kalau tidak ada hasil."""
    pages = [{"title": item.get("title"), **match_page(item, event_names, organizer, event_date)} for item in results or []]
    return max(pages, key=lambda page: (page["organizer"], page["event"] + page["month"]), default=None)


def check_event_evidence(results, event_names, organizer, event_date):
    """Bukti acara: satu halaman harus memuat nama acara, penyelenggara, serta bulan dan tahunnya.

    results None berarti pencarian gagal, bukan berarti acara tidak ada.
    """
    if results is None:
        return _check("event_evidence", "unclear", "search_unavailable"), []
    if not results:
        return _check("event_evidence", "unclear", "search_empty"), []

    supporting = [
        index for index, item in enumerate(results)
        if all(match_page(item, event_names, organizer, event_date).values())
    ]
    if supporting:
        return _check("event_evidence", "pass", "evidence_found"), supporting
    return _check("event_evidence", "unclear", "evidence_not_found"), []


REQUIRED_EXTERNAL = ("name", "event_name", "organizer", "date", "event_evidence")
REQUIRED_INTERNAL = ("name", "event_name", "date")


def check_nim(texts, nim):
    """NIM yang tertulis di sertifikat. Banyak sertifikat tidak memuatnya, jadi boleh tidak ada."""
    nim = (nim or "").strip()
    if not nim.isdigit():
        return _check("nim", "skipped", "nim_not_found")
    # Nomor dosen bisa sama panjang dengan NIM.
    text = re.sub(r"\b(?:NIP|NIDN|NIK)\b[\W_]*[\d ]+", " ", " ".join(texts), flags=re.IGNORECASE)
    found = {number for number in re.findall(r"(?<!\d)\d+(?!\d)", text) if len(number) == len(nim)}
    if nim in found:
        return _check("nim", "pass", "nim_match")
    if not found:
        return _check("nim", "skipped", "nim_not_found")
    # Beda satu angka bisa salah baca OCR, bisa juga NIM orang lain.
    if min(Levenshtein.distance(nim, number) for number in found) == 1:
        return _check("nim", "unclear", "nim_almost")
    return _check("nim", "fail", "nim_mismatch")


def decide(checks, required=REQUIRED_EXTERNAL):
    """Data yang tidak cocok bisa sekadar salah ketik, jadi bukan bukti pemalsuan.

    "palsu" hanya keluar dari bukti pada berkasnya sendiri (cek timpaan).
    """
    status = {c["key"]: c["status"] for c in checks}
    if status.get("tamper") == "fail":
        return PALSU
    if status.get("tamper") == "unclear" or any(status.get(key) in ("fail", "unclear") for key in ("nim", "official")):
        return TIDAK_PASTI
    if all(status.get(key) == "pass" for key in required):
        return ASLI
    return TIDAK_PASTI


def evaluate(ocr_text, nama, nama_kegiatan, nama_kegiatan_inggris, penyelenggara, event_date, results, tamper=None, official=None):
    evidence, supporting = check_event_evidence(
        results, [nama_kegiatan, nama_kegiatan_inggris], penyelenggara, event_date
    )
    if official and official["status"] == "pass":
        evidence = _check("event_evidence", "pass", "evidence_official")
    checks = [
        check_text("name", ocr_text, nama),
        check_text("event_name", ocr_text, nama_kegiatan),
        check_text("organizer", ocr_text, penyelenggara),
        check_date(ocr_text, event_date),
        evidence,
        tamper or _check("tamper", "skipped", "tamper_not_checked"),
    ]
    if official:
        checks.append(official)
    return {"verdict": decide(checks), "checks": checks, "supporting_results": supporting}


def evaluate_internal(ocr_text, nama, event_names, penyelenggara, event_dates, tamper=None, nim=None, official=None):
    """Kehadiran sudah dicek Laravel, jadi daftar hadir menggantikan bukti dari web.

    Penyelenggara hanya ditampilkan: di sertifikat sering ditulis sebagai singkatan.
    """
    rank = {"pass": 2, "unclear": 1, "fail": 0}
    names = [name for name in event_names if name]
    # Nama Inggris boleh menggantikan nama Indonesia, dan tanggal mulai atau selesai sama-sama sah.
    event = max((check_text("event_name", ocr_text, n) for n in names), key=lambda c: (rank[c["status"]], c["score"]))
    day = max((check_date(ocr_text, d) for d in event_dates or [None]), key=lambda c: rank[c["status"]])
    checks = [
        check_text("name", ocr_text, nama),
        event,
        check_text("organizer", ocr_text, penyelenggara),
        day,
        tamper or _check("tamper", "skipped", "tamper_not_checked"),
    ]
    if nim:
        checks.insert(1, nim)
    if official:
        checks.append(official)
    return {"verdict": decide(checks, REQUIRED_INTERNAL), "checks": checks}
