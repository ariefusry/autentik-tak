import pytest

from model.autofill import suggest


def lines(*rows):
    """Tiap baris: teks atau (teks, tinggi huruf)."""
    texts, top = [], 0
    for row in rows:
        text, height = row if isinstance(row, tuple) else (row, 20)
        texts.append(((0, top, 500, top + height), text, 0.99))
        top += height + 10
    return texts


def test_indonesian_certificate():
    found = suggest(lines(
        "SERTIFIKAT", "Diberikan kepada", "Budi Santoso", "atas partisipasinya sebagai PESERTA dalam kegiatan",
        ("Webinar Keamanan Data", 30), ("dan Kecerdasan Buatan", 30),
        "yang diselenggarakan oleh Laboratorium Contoh pada tanggal 3 Mei 2025", "Bandung, 20 Mei 2025"))
    assert found == {
        "nama_kegiatan": "Webinar Keamanan Data dan Kecerdasan Buatan", "penyelenggara": "Laboratorium Contoh",
        "tanggal_mulai": "2025-05-03", "tanggal_selesai": "2025-05-03"}


def test_english_certificate():
    found = suggest(lines(
        "This is to certify that", "Budi Santoso", "For successfully completing the online course:",
        "Preparation Course for Contoh (CT-900)", "organized by Contoh Academy", "Issued on June 03,2025"))
    assert found["nama_kegiatan"] == "Preparation Course for Contoh (CT-900)"
    assert found["penyelenggara"] == "Contoh Academy"
    assert found["tanggal_mulai"] == "2025-06-03"


@pytest.mark.parametrize("text, start, end", [
    ("pada tanggal 17 - 19 Juni 2025", "2025-06-17", "2025-06-19"),
    ("dilaksanakan 30 Mei s.d. 2 Juni 2025", "2025-05-30", "2025-06-02"),
    ("Bandung, 5 Juni 2025", "2025-06-05", "2025-06-05"),
])
def test_dates(text, start, end):
    found = suggest(lines(text))
    assert (found["tanggal_mulai"], found["tanggal_selesai"]) == (start, end)


def test_unclear_fields_stay_empty_and_the_name_is_never_suggested():
    found = suggest(lines("SERTIFIKAT", "Budi Santoso", "Bandung, 5 Juni 2025", "Berlaku sampai 5 Juni 2027"))
    assert set(found.values()) == {None}
    assert "nama" not in found
