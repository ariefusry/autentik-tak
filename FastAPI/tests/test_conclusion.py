import json
import re
from pathlib import Path

import pytest

from model import conclusion
from model.verdict import nearest_page


def check(key, status, code):
    return {"key": key, "status": status, "code": code, "score": None}


CHECKS = [
    check("name", "pass", "text_match"), check("date", "pass", "date_year_only"),
    check("event_evidence", "unclear", "evidence_not_found"), check("tamper", "unclear", "tamper_suspect"),
]
NEAREST = {"title": "Budi Santoso", "event": False, "organizer": True, "month": True}


def test_without_llm_every_check_is_still_explained(monkeypatch):
    monkeypatch.setattr(conclusion, "ask", lambda *args: None)
    assert conclusion.conclude("tidak_pasti", CHECKS, NEAREST, "Lab") == (
        "Yang cocok: nama peserta, tahun kegiatan. Yang belum lolos: bukti acara: halaman web terdekat memuat penyelenggara "
        "serta bulan dan tahun kegiatan, tetapi tidak memuat nama kegiatan; pemeriksaan gambar: latar di balik sebagian teks "
        "berbeda dari sekitarnya. Saran: Lihat area yang ditandai pada gambar."
    )


def test_llm_gets_no_page_title_and_no_advice_is_added_to_asli(monkeypatch):
    sent = []
    monkeypatch.setattr(conclusion, "ask", lambda *args: sent.append(args[1]) or "Teks.")
    assert conclusion.conclude("asli", CHECKS, NEAREST, "Lab") == "Teks."
    assert "Budi" not in str(sent)


def test_clean_image_is_mentioned(monkeypatch):
    monkeypatch.setattr(conclusion, "ask", lambda *args: "Semua cocok.")
    clean = [CHECKS[0], check("tamper", "pass", "tamper_none")]
    assert conclusion.conclude("asli", clean, None, "Lab") == "Semua cocok. Pada gambar tidak ditemukan tanda timpaan."


def test_unknown_organizer_points_to_its_spelling():
    note, tip = conclusion.describe_nearest({**NEAREST, "organizer": False}, "elevalte")
    assert "elevalte" in note and "ejaan" in tip


@pytest.mark.parametrize("text", ["Sertifikat ini asli.", "Datanya valid.", "Cocok 90%.", " ", None])
def test_answer_that_judges_the_certificate_is_rejected(text):
    with pytest.raises(ValueError):
        conclusion.to_conclusion(json.dumps({"conclusion": text}))


def test_every_failing_code_has_an_explanation():
    source = "".join((Path(conclusion.__file__).parent / name).read_text("utf-8") for name in ("verdict.py", "official_page.py", "tamper.py"))
    codes = set(re.findall(r'"(?:unclear|fail|skipped)", "([a-z_]+)"', source)) | set(re.findall(r'"(tamper_[a-z_]+)"', source))
    codes = {code for code in codes if not code.startswith("nim_")} - {"evidence_not_found", "tamper_none", "unclear"}
    assert len(codes) > 12 and codes <= set(conclusion.NOTES)


def test_nearest_page_prefers_the_organizer():
    pages = [
        {"title": "a", "link": "", "description": "Webinar Keamanan Data, Oktober 2022"},
        {"title": "b", "link": "", "description": "Laboratorium Contoh"},
    ]
    assert nearest_page(pages, ["Webinar Keamanan Data"], ["Laboratorium Contoh"], None)["title"] == "b"
    assert nearest_page([], ["Webinar"], ["Lab"], None) is None
