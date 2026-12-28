"""QR ke halaman validasi resmi. Semua catatan di sini fiktif dan tidak ada akses internet."""
import cv2
import httpx
import numpy as np
import pytest

from model import official_page
from model.official_page import check_official, compare, fetch_page, find_official_link, read_record
from model.verdict import decide, evaluate, evaluate_internal, find_dates

LINK = "https://igracias.telkomuniversity.ac.id/LACValidation/index.php?id=1&id2=2&id3=3&id4=4"
NAME = "Rina Wulandari"
TEXT = ("Telkom University This is to certify that RINA WULANDARI has taken an EPrTe (English Proficiency Test) Listening Competence 55 "
        "Grammar Competence 48 Reading Competence 55 TOTAL SCORE 527 Bandung, March 25,2026 Valid until 25-03-2028")
PAGE = """<table><tr><td>Nama Peserta</td><td>:</td><td> RINA
 WULANDARI</td></tr><tr><td>Tipe Tes</td><td>:</td><td>Online EPrT</td></tr>
<tr><td>Tanggal Tes</td><td>:</td><td>25-03-2026 08:00</td></tr></table>
<table><tr><td>Listening Competence</td><td>55</td></tr><tr><td>Grammar Competence</td><td>48</td></tr>
<tr><td>Reading Competence</td><td>55</td></tr><tr><td><b>TOTAL SCORE</b></td><td><b>527</b></td></tr></table>"""
INVALID = '<p>Dokumen "Tidak Valid" atau tidak tercatat</p>'


def qr(text, size=400):
    code = cv2.QRCodeEncoder.create().encode(text)
    code = cv2.copyMakeBorder(code, 4, 4, 4, 4, cv2.BORDER_CONSTANT, value=255)
    image = np.full((900, 700, 3), 255, np.uint8)
    image[50:50 + size, 50:50 + size] = cv2.resize(code, (size, size), interpolation=cv2.INTER_NEAREST)[..., None]
    return image


def code_for(text=TEXT, name=NAME, page=PAGE):
    return compare(read_record(page), text, name)["code"]


def test_official_link_is_read_from_the_qr():
    assert find_official_link(qr(LINK)) == LINK


def test_small_blurred_qr_is_still_read():
    small = cv2.resize(qr(LINK), None, fx=0.2, fy=0.2, interpolation=cv2.INTER_AREA)
    assert find_official_link(cv2.imdecode(cv2.imencode(".jpg", small, [cv2.IMWRITE_JPEG_QUALITY, 70])[1], 1)) == LINK


def test_official_qr_is_found_next_to_another_qr():
    image = np.hstack([qr("https://contoh.test/"), qr(LINK)])
    assert find_official_link(image) == LINK


@pytest.mark.parametrize("link", [
    "http://igracias.telkomuniversity.ac.id/LACValidation/index.php",
    "https://igracias.telkomuniversity.ac.id.contoh.test/LACValidation/index.php",
    "https://igracias.telkomuniversity.ac.id@contoh.test/LACValidation/index.php",
    "https://igracias.telkomuniversity.ac.id:8443/LACValidation/index.php",
    "https://igracias.telkomuniversity.ac.id/LACValidation/../lain.php",
    "https://igracias.telkomuniversity.ac.id/lain.php",
    "https://contoh.test/LACValidation/index.php",
    "http://127.0.0.1:8001/LACValidation/",
    "bukan tautan",
])
def test_other_addresses_are_never_opened(link, monkeypatch):
    monkeypatch.setattr(official_page, "fetch_page", lambda link: pytest.fail("alamat dibuka"))
    assert check_official(qr(link), TEXT, NAME) is None


def test_certificate_without_a_qr_has_no_official_check():
    assert check_official(np.full((900, 700, 3), 255, np.uint8), TEXT, NAME) is None


def test_matching_record_passes():
    assert code_for() == "official_match"


def test_wrongly_typed_name_is_not_forgery():
    assert code_for(name="Budi Santoso") == "official_name_mismatch"


def test_printed_name_that_is_not_the_official_owner_is_forged():
    text = TEXT.replace(NAME, "Budi Santoso").replace(NAME.upper(), "BUDI SANTOSO")
    official = compare(read_record(PAGE), text, "Budi Santoso")
    assert official["code"] == "official_other_owner"
    assert decide([official]) == "palsu"
    assert decide([compare(read_record(PAGE), TEXT, "Budi Santoso")]) == "tidak_pasti"


@pytest.mark.parametrize("text", [
    TEXT.replace("527", "627"),
    TEXT.replace("Reading Competence 55", "Reading Competence 48"),
    TEXT.replace("March 25,2026", "March 26,2026"),
    TEXT.replace("EPrTe", "ECCT"),
])
def test_changed_score_date_or_test_is_unclear(text):
    assert code_for(text) == "official_detail_mismatch"


def test_unregistered_and_unknown_pages():
    assert code_for(page=INVALID) == "official_not_registered"
    assert code_for(page="<p>Sedang pemeliharaan</p>") == "official_unavailable"


def respond(monkeypatch, handler):
    client = httpx.Client(transport=httpx.MockTransport(handler))
    monkeypatch.setattr(official_page.httpx, "stream", client.stream)


def test_redirect_error_and_huge_page_are_not_used(monkeypatch):
    respond(monkeypatch, lambda request: httpx.Response(302, headers={"location": "https://contoh.test/"}))
    assert fetch_page(LINK) is None
    respond(monkeypatch, lambda request: httpx.Response(200, content=b"a" * (official_page.MAX_BYTES + 1)))
    assert fetch_page(LINK) is None

    def down(request):
        raise httpx.ConnectTimeout("mati")
    respond(monkeypatch, down)
    assert check_official(qr(LINK), TEXT, NAME)["code"] == "official_unavailable"
    respond(monkeypatch, lambda request: httpx.Response(200, text=PAGE))
    assert check_official(qr(LINK), TEXT, NAME)["code"] == "official_match"


def verdict(page, results=(), tamper=None):
    day = min(find_dates("25-03-2026"))
    official = compare(read_record(page), TEXT, NAME)
    return evaluate(TEXT, NAME, "English Proficiency Test", None, "Telkom University", day, list(results), tamper, official)["verdict"]


def test_official_record_is_event_evidence():
    assert verdict(PAGE) == "asli"
    assert verdict("<p>Sedang pemeliharaan</p>") == "tidak_pasti"


def test_official_record_does_not_hide_signs_of_tampering():
    assert verdict(PAGE, tamper={"key": "tamper", "status": "unclear", "code": "tamper_suspect"}) == "tidak_pasti"


def test_unregistered_certificate_is_never_asli():
    day = min(find_dates("25-03-2026"))
    for page, expected in ((PAGE, "asli"), (INVALID, "tidak_pasti")):
        official = compare(read_record(page), TEXT, NAME)
        assert evaluate_internal(TEXT, NAME, ["English Proficiency Test"], "Telkom University", [day], official=official)["verdict"] == expected


def test_date_without_a_space_after_the_comma():
    assert {str(day) for day in find_dates("March 25,2026 dan 3 Mei,2025")} == {"2026-03-25", "2025-05-03"}
