"""Sertifikat tiruan bertekstur, asli dan yang ditimpa. Tidak ada data orang sungguhan."""
import ctypes
import io

import cv2
import numpy as np
import pypdfium2 as pdfium
import pypdfium2.raw as raw
import pytest

from model import tamper
from model.image_loader import load_image
from model.tamper import check_tamper, draw_preview, find_covered_text

NAME = ("Rina Wulandari", (300, 270, 860, 330))
EVENT = ("Webinar Contoh", (300, 450, 860, 510))
PAPER = (236, 228, 210)


def write(image, item):
    text, (x0, _, _, y1) = item
    cv2.putText(image, text, (x0 + 5, y1 - 12), cv2.FONT_HERSHEY_SIMPLEX, 1.9, (30, 30, 30), 4, cv2.LINE_AA)


def certificate(texture=6.0):
    noise = np.random.default_rng(7).normal(0, texture, (800, 1200, 1))
    image = np.clip(np.array(PAPER) + noise, 0, 255).astype(np.uint8)
    write(image, NAME)
    write(image, EVENT)
    return image


def cover(image, item, color=PAPER):
    image = image.copy()
    x0, y0, x1, y1 = item[1]
    cv2.rectangle(image, (x0 - 12, y0 - 12), (x1 + 12, y1 + 12), color, -1)
    write(image, item)
    return image


def saved(image, quality):
    if quality is None:
        return image
    return cv2.imdecode(cv2.imencode(".jpg", image, [cv2.IMWRITE_JPEG_QUALITY, quality])[1], cv2.IMREAD_COLOR)


def check(image):
    return check_tamper(b"", image, [NAME, EVENT])


@pytest.mark.parametrize("quality", [None, 95, 80])
def test_original_passes(quality):
    result = check(saved(certificate(), quality))
    assert (result["status"], result["regions"]) == ("pass", [])


@pytest.mark.parametrize("quality", [None, 95])
def test_covered_name_is_suspect_and_only_that_area_is_marked(quality):
    result = check(saved(cover(certificate(), NAME), quality))
    assert (result["status"], result["code"]) == ("unclear", "tamper_suspect")
    assert [region["text"] for region in result["regions"]] == ["Rina Wulandari"]


def test_pixels_only_fail_when_a_limit_is_set(monkeypatch):
    monkeypatch.setattr(tamper, "FAIL", 1.0)
    assert check(cover(certificate(), NAME))["code"] == "tamper_patch"
    assert check(certificate())["status"] == "pass"


def test_signature_next_to_text_is_not_tampering():
    image = certificate(texture=0)
    x0, y0, x1, _ = NAME[1]
    strokes = np.random.default_rng(3).normal(0, 20, (60, x1 - x0, 1))
    image[y0 - 70:y0 - 10, x0:x1] = np.clip(image[y0 - 70:y0 - 10, x0:x1] + strokes, 0, 255).astype(np.uint8)
    assert check(image)["regions"] == []


def test_color_plate_of_the_design_is_not_tampering():
    assert check(cover(certificate(), NAME, color=(180, 200, 240)))["status"] == "pass"


WHITE = (255, 255, 255)


def marked(image, texts=(NAME, EVENT)):
    return [region["text"] for region in check_tamper(b"", image, list(texts), NAME[0], name_known=True)["regions"]]


@pytest.mark.parametrize("quality", [None, 80])
def test_clearly_visible_cover_on_the_name_alone_is_suspect(quality):
    assert marked(saved(cover(certificate(), NAME, WHITE), quality)) == ["Rina Wulandari"]


@pytest.mark.parametrize("quality", [None, 80])
def test_visible_cover_shorter_than_the_new_name_is_suspect(quality):
    image = certificate()
    x0, y0, x1, y1 = NAME[1]
    cv2.rectangle(image, (x0 - 12, y0 - 12), (x0 + 330, y1 + 12), WHITE, -1)
    write(image, NAME)
    assert marked(saved(image, quality)) == ["Rina Wulandari"]


def code_with_name(image, name=NAME[0]):
    result = check_tamper(b"", image, [NAME, EVENT], name)
    return result["status"], result["code"]


@pytest.mark.parametrize("quality", [None, 80])
@pytest.mark.parametrize("color", [WHITE, (239, 231, 213)])
def test_covered_name_is_forged(color, quality):
    assert code_with_name(saved(cover(certificate(), NAME, color), quality)) == ("fail", "tamper_name")
    assert code_with_name(saved(certificate(), quality)) == ("pass", "tamper_none")


def test_sign_on_another_text_is_not_enough_to_call_it_forged():
    assert code_with_name(cover(certificate(), EVENT)) == ("unclear", "tamper_suspect")


def test_plates_behind_other_texts_too_are_the_design():
    assert marked(cover(cover(certificate(), NAME, WHITE), EVENT, WHITE)) == []


def test_plate_behind_another_text_only_is_the_design():
    assert marked(cover(certificate(), EVENT, WHITE)) == []


@pytest.mark.parametrize("thickness, scale, left, top, width", [(1, 0.8, 303, 608, 300), (2, 0.9, 302, 608, 343), (2, 1, 304, 608, 381)])
def test_dots_hidden_behind_the_letters_are_not_tampering(thickness, scale, left, top, width):
    image = certificate(texture=0)
    ys, xs = np.mgrid[0:800, 0:1200]
    image[(xs % 14 < 2) & (ys % 14 < 2)] -= 13
    text = "Bandung, 27 Oktober 2022"
    cv2.putText(image, text, (left, top + 25), cv2.FONT_HERSHEY_SIMPLEX, scale, (30, 30, 30), thickness, cv2.LINE_AA)
    assert marked(image, [(text, (left, top, left + width, top + 30))]) == []


def test_plain_background_is_reported_as_not_testable():
    assert check(cover(certificate(texture=0), NAME))["code"] == "tamper_not_testable"


@pytest.mark.parametrize("quality", [None, 95, 80])
@pytest.mark.parametrize("texture", [0, 6.0])
def test_cover_in_a_slightly_different_shade_is_suspect(quality, texture):
    result = check(saved(cover(certificate(texture), NAME, color=(239, 231, 213)), quality))
    assert (result["status"], result["code"]) == ("unclear", "tamper_suspect")
    assert [region["text"] for region in result["regions"]] == ["Rina Wulandari"]


@pytest.mark.parametrize("quality", [None, 80])
def test_cover_wider_than_the_new_name_is_suspect(quality):
    image = certificate(texture=0)
    x0, y0, x1, y1 = NAME[1]
    cv2.rectangle(image, (x0 - 12, y0 - 12), (x1 + 250, y1 + 12), (239, 231, 213), -1)
    write(image, NAME)
    assert [region["text"] for region in check(saved(image, quality))["regions"]] == ["Rina Wulandari"]


@pytest.mark.parametrize("quality", [None, 80])
def test_cover_narrower_than_the_text_box_is_suspect(quality):
    image = certificate(texture=0)
    x0, y0, x1, y1 = NAME[1]
    cv2.rectangle(image, (x0 - 5, y0 - 5), (x1 + 250, y1 - 10), (244, 236, 218), -1)
    write(image, NAME)
    assert [region["text"] for region in check(saved(image, quality))["regions"]] == ["Rina Wulandari"]


@pytest.mark.parametrize("quality", [None, 80])
def test_gradient_of_the_design_is_not_tampering(quality):
    image = certificate(texture=0).astype(np.float32)
    image += np.linspace(-30, 15, 1200)[None, :, None] + np.linspace(-15, 4, 800)[:, None, None]
    assert check(saved(np.clip(image, 0, 255).astype(np.uint8), quality))["regions"] == []


def test_preview_marks_the_area_only_when_there_is_one():
    image = cover(certificate(), NAME)
    assert draw_preview(image, []) is None
    assert draw_preview(image, check(image)["regions"])


def add_text(document, page, text, x, y):
    obj = raw.FPDFPageObj_NewTextObj(document.raw, b"Helvetica", 20.0)
    encoded = ctypes.create_string_buffer((text + "\0").encode("utf-16-le"))
    raw.FPDFText_SetText(obj, ctypes.cast(encoded, ctypes.POINTER(raw.FPDF_WCHAR)))
    raw.FPDFPageObj_Transform(obj, 1, 0, 0, 1, x, y)
    raw.FPDFPage_InsertObject(page.raw, obj)


def text_pdf(plate_first=False, covered=False):
    document = pdfium.PdfDocument.new()
    page = document.new_page(600, 400)

    def plate():
        rect = raw.FPDFPageObj_CreateNewRect(90, 190, 300, 40)
        raw.FPDFPageObj_SetFillColor(rect, 255, 255, 255, 255)
        raw.FPDFPath_SetDrawMode(rect, raw.FPDF_FILLMODE_ALTERNATE, 0)
        raw.FPDFPage_InsertObject(page.raw, rect)

    if plate_first:
        plate()
    add_text(document, page, "Budi Santoso", 100, 200)
    if covered:
        plate()
        add_text(document, page, "Rina Wulandari", 100, 200)
    raw.FPDFPage_GenerateContent(page.raw)
    buffer = io.BytesIO()
    document.save(buffer)
    return buffer.getvalue()


def test_pdf_with_covered_text_fails():
    data = text_pdf(covered=True)
    result = check_tamper(data, load_image(data), [])
    assert (result["status"], result["code"]) == ("fail", "tamper_covered_text")
    assert [region["text"] for region in result["regions"]] == ["Rina Wulandari"]
    assert all(0 <= value <= 1 for value in result["regions"][0]["box"])


def code_for(image, data=b"", name="Rina Wulandari"):
    return check_tamper(data, image, [NAME, EVENT], name)["code"]


@pytest.mark.parametrize("quality", [None, 95, 80])
def test_name_in_a_plain_picture_cannot_be_trusted(quality):
    assert code_for(saved(certificate(texture=0), quality)) == "tamper_plain_image"
    assert code_for(saved(certificate(), quality)) == "tamper_none"


def test_plain_picture_is_fine_when_the_name_comes_from_the_attendance_list():
    result = check_tamper(b"", certificate(texture=0), [NAME, EVENT], NAME[0], name_known=True)
    assert result["code"] == "tamper_not_testable"


def test_plain_pdf_is_fine_when_the_name_is_real_text():
    image = certificate(texture=0)
    assert code_for(image, text_pdf(), "Budi Santoso") == "tamper_not_testable"
    assert code_for(image, text_pdf(), "Rina Wulandari") == "tamper_plain_image"


def test_plain_picture_rule_can_be_turned_off(monkeypatch):
    monkeypatch.setattr(tamper, "PLAIN_SHARE", 2.0)
    assert code_for(certificate(texture=0)) == "tamper_not_testable"


def test_text_on_top_of_a_plate_is_a_normal_pdf():
    assert find_covered_text(text_pdf(plate_first=True)) == []


def copy_background(image, item, shift):
    """Menutup teks dengan latar kosong dari tempat lain, lalu menulisnya lagi."""
    image = image.copy()
    x0, y0, x1, y1 = item[1]
    rows = slice(y0 - 12, y1 + 12), slice(y0 - 12 + shift, y1 + 12 + shift)
    image[rows[0], x0 - 12:x1 + 12] = image[rows[1], x0 - 12:x1 + 12]
    write(image, item)
    return image


def shaded(line=False):
    """Latar yang makin gelap ke bawah."""
    fade = np.linspace(0, 60, 800)[:, None, None]
    image = np.clip(np.array(PAPER) - np.broadcast_to(fade, (800, 1200, 1)), 0, 255).astype(np.uint8)
    if line:
        image[255:345] = np.clip(image[255:345].astype(int) - 9, 0, 255).astype(np.uint8)
    write(image, NAME)
    write(image, EVENT)
    return image


@pytest.mark.parametrize("image", [certificate(3.0), shaded()])
def test_copied_background_behind_the_name_is_found(image):
    forged = copy_background(image, NAME, 330)
    assert not tamper.find_pasted_name(image, [NAME, EVENT], NAME[0])
    assert [region["text"] for region in tamper.find_pasted_name(forged, [NAME, EVENT], NAME[0])] == [NAME[0]]


def test_copied_background_alone_is_not_called_forged():
    result = check_tamper(b"", copy_background(certificate(3.0), NAME, 330), [NAME, EVENT], NAME[0])
    assert (result["status"], result["code"]) == ("unclear", "tamper_suspect")


def test_copied_background_is_only_looked_for_at_the_name():
    forged = copy_background(certificate(3.0), EVENT, 200)
    assert check_tamper(b"", forged, [NAME, EVENT], NAME[0])["code"] == "tamper_none"


def test_ribbon_across_the_page_is_not_a_seam():
    image = shaded(line=True)
    assert not tamper.find_pasted_name(image, [NAME, EVENT], NAME[0])


def test_repeating_pattern_is_not_a_copy():
    tile = np.random.default_rng(3).normal(0, 8, (40, 40, 1))
    image = np.clip(np.array(PAPER) + np.tile(tile, (20, 30, 1)), 0, 255).astype(np.uint8)
    write(image, NAME)
    write(image, EVENT)
    assert not tamper.find_pasted_name(image, [NAME, EVENT], NAME[0])
