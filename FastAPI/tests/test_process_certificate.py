import io

import pytest
from PIL import Image

HEADERS = {"X-Service-Token": "rahasia"}
FORM = {"nama": "Budi Santoso", "penyelenggara": "Laboratorium Contoh", "nama_kegiatan": "Webinar Keamanan Data Pribadi"}


def png():
    buffer = io.BytesIO()
    Image.new("RGB", (80, 40), "white").save(buffer, "PNG")
    return buffer.getvalue()


@pytest.fixture
def client(fake_models, monkeypatch, tmp_path):
    monkeypatch.setenv("SERVICE_TOKEN", "rahasia")
    monkeypatch.chdir(tmp_path)
    from fastapi.testclient import TestClient

    import main

    return TestClient(main.app)


def send(client, data=None, name="../../a.png", headers=HEADERS, **form):
    return client.post("/certificate/verify", data={**FORM, **form}, files={"berkas": (name, data or png())}, headers=headers)


def test_no_search_gives_reasons_and_no_score(client):
    result = send(client, tanggal_mulai="2022-10-23", tanggal_selesai="2022-10-23").json()
    assert result["verdict"] == "tidak_pasti"
    assert "final_score" not in result
    assert result["match_scores"] == {"name": 100.0, "organizer": 100.0, "end_date": 100.0, "event_name": 100.0}
    assert {c["key"]: c["code"] for c in result["checks"]}["event_evidence"] == "search_unavailable"


@pytest.mark.parametrize("size, read_at, box", [((1000, 700), (1400, 2000), (25, 10)), ((1600, 1100), (1100, 1600), (50, 20))])
def test_small_picture_is_enlarged_for_reading_only(client, monkeypatch, size, read_at, box):
    from model import ocr_verifier

    seen = {}

    def readtext(image, canvas_size):
        seen["read"] = image.shape
        return [([[0, 0], [50, 0], [50, 20], [0, 20]], "Budi Santoso", 0.99)]

    def check_tamper(data, image, texts, *args):
        seen["tamper"] = image.shape[:2]
        return {"key": "tamper", "status": "pass", "code": "tamper_none", "score": None, "regions": []}

    monkeypatch.setattr(ocr_verifier.reader, "readtext", readtext)
    monkeypatch.setattr(ocr_verifier, "check_tamper", check_tamper)
    buffer = io.BytesIO()
    Image.new("RGB", size, "white").save(buffer, "PNG")
    result = send(client, buffer.getvalue()).json()
    assert seen == {"read": read_at, "tamper": (size[1], size[0])}
    assert (result["font_results"][0]["bbox"]["x_max"], result["font_results"][0]["bbox"]["y_max"]) == box


def test_missing_dates_are_unclear_instead_of_an_error(client):
    response = send(client)
    assert response.status_code == 200
    assert {c["key"]: c["code"] for c in response.json()["checks"]}["date"] == "date_not_given"


@pytest.mark.parametrize("headers", [{}, {"X-Service-Token": "salah"}])
def test_calls_without_the_token_are_refused(client, headers):
    assert send(client, headers=headers).status_code == 401


def test_service_stays_closed_when_token_is_not_configured(client, monkeypatch):
    monkeypatch.delenv("SERVICE_TOKEN")
    assert send(client).status_code == 503


def test_bad_files_are_refused_and_nothing_is_left_on_disk(client, tmp_path):
    assert send(client, data=b"bukan gambar").status_code == 415
    assert send(client, data=b"x" * (5 * 1024 * 1024 + 1)).status_code == 413
    assert send(client).status_code == 200
    assert list(tmp_path.iterdir()) == []


def test_internal_endpoint(client):
    response = client.post(
        "/certificate/verify-internal",
        data={**FORM, "tanggal_mulai": "2022-10-23"}, files={"berkas": ("a.png", png())}, headers=HEADERS,
    )
    assert response.json()["verdict"] == "asli"
    assert client.post("/certificate/verify-internal", data=FORM, files={"berkas": ("a.png", png())}).status_code == 401


def test_internal_endpoint_checks_the_nim(client):
    response = client.post(
        "/certificate/verify-internal",
        data={**FORM, "tanggal_mulai": "2022-10-23", "nim": "1301000001"}, files={"berkas": ("a.png", png())}, headers=HEADERS,
    )
    assert {c["key"]: c["code"] for c in response.json()["checks"]}["nim"] == "nim_not_found"


def test_page_that_proves_the_event_is_summarised_but_not_returned(client, monkeypatch):
    from model import ocr_verifier

    asked = []
    pages = [
        {"title": "Lain", "link": "https://a.id", "description": "-", "page": "tahun 2022"},
        {"title": "Webinar Keamanan Data Pribadi", "link": "https://b.id", "description": "-", "page": "Laboratorium Contoh, 23 Oktober 2022"},
    ]
    monkeypatch.setattr(ocr_verifier, "search_evidence", lambda *args: pages)
    monkeypatch.setattr(ocr_verifier, "summarize_page", lambda *args: asked.append(args) or "Ringkasan")
    monkeypatch.setattr("model.conclusion.ask", lambda *args: asked.append(args[1]) or "Semua cocok.")
    send = lambda: client.post(
        "/certificate/verify", data={**FORM, "tanggal_mulai": "2022-10-23"}, files={"berkas": ("a.png", png())}, headers=HEADERS
    ).json()

    body = send()
    assert body["verifikasi_ai"].startswith("Simpulan: Semua cocok.") and body["verifikasi_ai"].endswith("\n\nRingkasan") and body["supporting_results"] == [1]
    assert all(set(item) == {"title", "link", "description"} for item in body["google_results"])
    assert asked[0][2] == "https://b.id" and "Budi" not in str(asked)

    del pages[1]
    assert "cukup kuat" in send()["verifikasi_ai"] and sum(isinstance(item, tuple) for item in asked) == 1
