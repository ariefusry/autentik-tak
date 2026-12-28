import io
from datetime import date

import pytest
from PIL import Image

from model.file_info import check_file_info

DAY = date(2025, 6, 3)


def pdf(info="", head=b"", tail=b""):
    out = io.BytesIO()
    Image.new("RGB", (40, 40), "white").save(out, "PDF")
    data = out.getvalue().replace(b"%PDF-1.4\n", b"%PDF-1.4\n" + head, 1)
    start = data.rindex(b"/Info")
    number = data[start:].split()[1]
    at = data.index(b"<<", data.index(b"\n" + number + b" 0 obj"))
    end = data.index(b">>", at)
    return data[:at] + b"<<" + info.encode() + data[end:] + tail


def picture(kind="JPEG", software=None, when=None, **options):
    image, out = Image.new("RGB", (40, 40), "white"), io.BytesIO()
    exif = image.getexif()
    if software:
        exif[305] = software
    if when:
        exif[306] = when
    image.save(out, kind, exif=exif, **options)
    return out.getvalue()


def test_pdf_app_and_dates():
    info = check_file_info(pdf("/Producer (iLovePDF) /CreationDate (D:20250601) /ModDate (D:20250915101112Z)"), DAY)
    assert info["status"] == "info"
    assert [info[key] for key in ("app", "created", "modified", "before_event", "resaved")] == [
        "iLovePDF", "2025-06-01", "2025-09-15", True, False]


def test_same_day_change_is_not_reported():
    info = check_file_info(pdf("/CreationDate (D:20250603) /ModDate (D:20250603)"), DAY)
    assert (info["modified"], info["before_event"], info["app"]) == (None, False, None)


def test_changes_saved_inside_the_pdf():
    assert check_file_info(pdf(tail=b"\n%%EOF\n"), None)["resaved"]
    assert check_file_info(pdf(head=b"% /Linearized\n", tail=b"\n%%EOF\n"), None) is None


def test_picture():
    info = check_file_info(picture(software="Adobe Photoshop 25.0 (Windows)", when="2025:09:15 10:11:12"), DAY)
    assert (info["app"], info["modified"]) == ("Photoshop", "2025-09-15")
    assert check_file_info(picture("PNG"), DAY) is None


@pytest.mark.parametrize("data", [picture(), picture(software="<script>alert(1)</script>", when="0000:00:00"), b"rusak", b"%PDF-rusak",
                                  pdf("/Producer (Password) /CreationDate (D:20259999)")])
def test_empty_strange_or_broken_metadata_shows_nothing(data):
    assert check_file_info(data, DAY) is None
