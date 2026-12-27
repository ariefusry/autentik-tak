import io

import numpy as np
import pypdfium2 as pdfium
import pytest
from PIL import Image

from model import image_loader
from model.image_loader import UnsupportedFile, load_image

RED = (182, 42, 45)


def picture(kind, size=(60, 40), mode="RGB", color=RED):
    buffer = io.BytesIO()
    Image.new(mode, size, color).save(buffer, kind)
    return buffer.getvalue()


def pdf(width, height):
    document = pdfium.PdfDocument.new()
    document.new_page(width, height)
    buffer = io.BytesIO()
    document.save(buffer)
    return buffer.getvalue()


@pytest.mark.parametrize("kind", ["PNG", "JPEG", "PDF"])
def test_colors_stay_rgb_for_every_file_type(kind):
    pixel = load_image(picture(kind))[20, 30]
    assert np.abs(pixel.astype(int) - RED).max() <= 4


def test_transparent_png_gets_white_background():
    assert tuple(load_image(picture("PNG", mode="RGBA", color=(0, 0, 0, 0)))[0, 0]) == (255, 255, 255)


def test_huge_pdf_page_is_rendered_within_limit():
    assert max(load_image(pdf(14000, 9000)).shape) <= image_loader.MAX_SIDE + 1


@pytest.mark.parametrize("data", [b"", b"hello", b"%PDF-1.7 rusak", picture("GIF"), picture("PNG")[:60]])
def test_other_or_broken_files_are_rejected(data):
    with pytest.raises(UnsupportedFile):
        load_image(data)


def test_too_many_pixels_are_rejected(monkeypatch):
    monkeypatch.setattr(image_loader, "MAX_PIXELS", 1000)
    with pytest.raises(UnsupportedFile):
        load_image(picture("PNG"))


def test_scan_in_pdf_keeps_its_own_pixels():
    buffer = io.BytesIO()
    Image.new("RGB", (1300, 900), RED).save(buffer, "PDF", resolution=100)
    assert load_image(buffer.getvalue()).shape == (900, 1300, 3)
