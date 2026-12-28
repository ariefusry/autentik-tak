from pathlib import Path

import numpy as np
import pytest
from PIL import Image, ImageDraw, ImageFont

from model.ocr_loader import fix_zeros, read_texts

FONT = Path(__file__).parent.parent / "model" / "font-classify-main" / "sample_data" / "fonts" / "PermanentMarker-Regular.ttf"


@pytest.mark.parametrize("read, fixed", [
    ("Issued on June O3,2025", "Issued on June 03,2025"),
    ("(AI-9oo)", "(AI-900)"),
    ("13O1999O99", "1301999099"),
    ("No. 12 Oktober 2025", "No. 12 Oktober 2025"),
    ("Oom Rio", "Oom Rio"),
])
def test_letter_o_inside_a_number_is_a_zero(read, fixed):
    assert fix_zeros(read) == fixed


def test_text_is_read_with_its_place():
    image = Image.new("RGB", (900, 300), "white")
    ImageDraw.Draw(image).text((200, 100), "RINA WULANDARI", font=ImageFont.truetype(str(FONT), 60), fill="black")
    [(box, text, confidence)] = read_texts(np.array(image))
    assert text.replace(" ", "") == "RINAWULANDARI"
    assert 150 < box[0] < 230 and 80 < box[1] < 140 and box[3] < 200
    assert confidence > 0.5


def test_empty_page_has_no_text():
    assert read_texts(np.full((200, 300, 3), 255, np.uint8)) == []
