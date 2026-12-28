from datetime import date

import pytest

from model.verdict import check_date, check_event_evidence, check_nim, check_text, decide, evaluate, evaluate_internal, find_dates, printed_name

OCR = (
    "SERTIFIKAT Diberikan kepada: Budi Santoso Atas partisipasinya sebagai Peserta dalam Webinar "
    "Keamanan Data Pribadi yang diselenggarakan oleh: Laboratorium Contoh Minggu, 23 Oktober 2022"
)
EVENT, ORGANIZER, DAY = "Webinar Keamanan Data Pribadi", "Laboratorium Contoh", date(2022, 10, 23)
GOOD = {"title": "Webinar Keamanan Data Pribadi", "description": "Laboratorium Contoh, 23 Oktober 2022"}
OTHER = {"title": "Resep masakan", "description": "Cara membuat rendang 2022"}


def run(results, **changes):
    data = dict(ocr_text=OCR, nama="Budi Santoso", nama_kegiatan=EVENT, nama_kegiatan_inggris=None,
                penyelenggara=ORGANIZER, event_date=DAY, results=results)
    return evaluate(**{**data, **changes})


def statuses(result):
    return {c["key"]: c["status"] for c in result["checks"]}


@pytest.mark.parametrize("results", [None, [], [OTHER]])
def test_full_text_match_without_event_evidence_is_not_asli(results):
    result = run(results)
    assert statuses(result)["event_evidence"] == "unclear"
    assert result["verdict"] == "tidak_pasti"


def test_text_match_with_event_evidence_is_asli():
    assert run([GOOD])["verdict"] == "asli"


def test_every_search_result_is_judged_not_only_the_first():
    result = run([OTHER, OTHER, GOOD])
    assert result["verdict"] == "asli"
    assert result["supporting_results"] == [2]


def test_evidence_must_come_from_one_page():
    split = [{"title": EVENT, "description": "2022"}, {"title": ORGANIZER, "description": "2022"}]
    assert run(split)["verdict"] == "tidak_pasti"


@pytest.mark.parametrize("when, code", [
    ("23 Oktober 2022", "evidence_found"),
    ("22 Oktober 2022", "evidence_found"),
    ("Oktober 2022", "evidence_found"),
    ("Best courses in 2022", "evidence_no_date"),
    ("23 November 2022", "evidence_no_date"),
    ("Oktober 2021, diperbarui 2022", "evidence_no_date"),
])
def test_page_must_mention_the_month_of_the_event(when, code):
    page = {"title": EVENT, "description": "-", "page": f"{ORGANIZER}, {when}"}
    assert check_event_evidence([page], [EVENT], [ORGANIZER], DAY)[0]["code"] == code


def test_other_year_of_the_same_event_is_not_evidence():
    old = {"title": EVENT, "description": "Laboratorium Contoh, 2019"}
    assert run([old])["verdict"] == "tidak_pasti"


@pytest.mark.parametrize("change", [
    {"nama": "Rina Wulandari"},
    {"nama": "a"},
    {"penyelenggara": "e"},
    {"event_date": date(2023, 10, 23)},
    {"event_date": None},
    {"ocr_text": ""},
])
def test_wrong_or_empty_data_is_never_asli(change):
    assert run([GOOD], **change)["verdict"] == "tidak_pasti"


def test_short_value_does_not_match_inside_a_word():
    assert check_text("name", "Keterangan partisipasi", "ani")["status"] != "pass"


def test_only_file_evidence_gives_palsu():
    checks = [{"key": "tamper", "status": "fail"}]
    assert decide(checks) == "palsu"
    assert run([OTHER], nama="Rina Wulandari")["verdict"] != "palsu"


@pytest.mark.parametrize("text", [
    "23 Oktober 2022", "Minggu, 23 0ktober 2022", "23 October 2022", "October 23, 2022", "23rd October 2022",
    "23/10/2022", "2022-10-23", "21 - 23 Oktober 2022", "23 Okt 2022",
])
def test_date_formats(text):
    assert DAY in find_dates(text)


def test_impossible_date_is_ignored():
    assert find_dates("31/02/2022 dan 99 Oktober 2022") == set()
    assert check_date("tanpa tanggal", DAY)["code"] == "date_not_read"


def test_failed_search_differs_from_no_results():
    assert check_event_evidence(None, [EVENT], [ORGANIZER], DAY)[0]["code"] == "search_unavailable"
    assert check_event_evidence([], [EVENT], [ORGANIZER], DAY)[0]["code"] == "search_empty"


def test_year_only_certificate_matches_on_year():
    assert check_date("Peserta LOMBA2022 No. 117/XII/2022", DAY)["code"] == "date_year_only"
    assert check_date("Peserta LOMBA 2021", DAY)["status"] == "unclear"
    assert check_date("22 Oktober 2022", DAY)["status"] == "fail"


def internal(**changes):
    data = dict(ocr_text=OCR, nama="Budi Santoso", event_names=[EVENT, None], penyelenggara="Lab", event_dates=[DAY])
    return evaluate_internal(**{**data, **changes})


def test_internal_needs_no_web_evidence_or_full_organizer_name():
    assert internal(penyelenggara="Himpunan Fisika")["verdict"] == "asli"


@pytest.mark.parametrize("change", [
    {"nama": "Rina Wulandari"},
    {"event_names": ["Lomba Debat Nasional", None]},
    {"event_dates": [date(2021, 1, 1)]},
    {"event_dates": []},
    {"ocr_text": ""},
])
def test_internal_mismatch_is_never_asli(change):
    assert internal(**change)["verdict"] == "tidak_pasti"


def test_internal_accepts_english_name_and_either_date():
    assert internal(event_names=["Nama Lain Sekali", EVENT], event_dates=[date(2022, 10, 20), DAY])["verdict"] == "asli"


def test_suspected_tampering_blocks_asli_but_untestable_files_do_not():
    assert internal(tamper={"key": "tamper", "status": "unclear"})["verdict"] == "tidak_pasti"
    assert internal(tamper={"key": "tamper", "status": "fail"})["verdict"] == "palsu"
    assert internal(tamper={"key": "tamper", "status": "skipped"})["verdict"] == "asli"


@pytest.mark.parametrize("texts, code", [
    (["Budi Santoso 1301000001"], "nim_match"),
    (["Budi 13O1000001", "(NIM: 1301000001)"], "nim_match"),
    (["Budi Santoso tanpa nomor, 23 Oktober 2022"], "nim_not_found"),
    (["Ketua NIDN 0412345678, NIP. 1987654321"], "nim_not_found"),
    (["Budi Santoso 1301000007"], "nim_almost"),
    (["Rina 1301999999"], "nim_mismatch"),
    (["No. 13010000012345"], "nim_not_found"),
    ([""], "nim_not_found"),
])
def test_nim_on_certificate(texts, code):
    assert check_nim(texts, "1301000001")["code"] == code


def test_only_a_different_nim_blocks_asli():
    verdicts = {text: internal(nim=check_nim([text], "1301000001"))["verdict"]
                for text in ("1301000001", "", "1301000007", "1301999999")}
    assert list(verdicts.values()) == ["asli", "asli", "tidak_pasti", "tidak_pasti"]


COURSE = "Preparation Course for Azure AI Fundamentals (AI-900)"
COURSE_OCR = f"elevAIte This is to certify that Budi Santoso completed the online course: {COURSE} Issued on June03.2025"
COURSE_PAGE = {"title": "UB x ElevAIte", "description": "Pelatihan Microsoft Azure AI Fundamentals (AI-900)", "page": "Program 2025"}
TAMPER_NONE = {"key": "tamper", "status": "pass", "code": "tamper_none", "score": None}


def course(page=COURSE_PAGE, **changes):
    data = dict(ocr_text=COURSE_OCR, nama_kegiatan=COURSE, penyelenggara="elevalte", event_date=date(2025, 6, 3), tamper=TAMPER_NONE)
    result = run([page], **{**data, **changes})
    return result["verdict"], next(c["code"] for c in result["checks"] if c["key"] == "event_evidence")


def test_course_with_an_issue_date_needs_only_the_year_on_the_page():
    assert course() == ("asli", "evidence_course")


@pytest.mark.parametrize("changes, code", [
    ({"tamper": None}, "evidence_no_date"),
    ({"tamper": {**TAMPER_NONE, "status": "skipped"}}, "evidence_no_date"),
    ({"ocr_text": COURSE_OCR.replace("Issued on", "Held on")}, "evidence_no_date"),
    ({"ocr_text": COURSE_OCR.replace("online course", "webinar").replace("Course", "Class")}, "evidence_no_date"),
    ({"page": {**COURSE_PAGE, "page": "Program 2023"}}, "evidence_no_date"),
    ({"page": {**COURSE_PAGE, "description": "Pelatihan Microsoft Azure Fundamentals (AZ-900)"}}, "evidence_not_found"),
    ({"page": {**COURSE_PAGE, "title": "AI Elevate"}}, "evidence_not_found"),
])
def test_course_rule_stays_closed_when_anything_is_missing(changes, code):
    assert course(**changes) == ("tidak_pasti", code)


def test_common_words_do_not_prove_the_event():
    page = {"title": "BSSN", "description": "Strategi keamanan siber nasional, Februari 2024"}
    claim = ["Workshop Keamanan Siber Nasional"], ["BSSN"], date(2024, 2, 29), True
    assert check_event_evidence([page], *claim)[0]["code"] == "evidence_not_found"
    similar = {"title": "BSSN", "description": "Workshop keamanan siber nasabah, Februari 2023, ditulis 2024"}
    assert check_event_evidence([similar], *claim)[0]["code"] == "evidence_no_date"


def test_organizer_is_read_from_the_certificate():
    assert printed_name(COURSE_OCR, "elevalte") == "elevAIte"
    assert printed_name("Sertifikat lain", "elevalte") == "elevalte"
