import base64
from pathlib import Path

import cv2
import numpy as np
from PIL import Image, ImageDraw, ImageFont

from model.font_signature import add_font_signatures, signature

FONTS = Path(__file__).parent.parent / "model" / "font-classify-main" / "sample_data" / "fonts"


def text_image(text, font):
    font = ImageFont.truetype(str(FONTS / f"{font}.ttf"), 64)
    left, top, right, bottom = font.getbbox(text)
    image = Image.new("RGB", (right - left + 20, bottom - top + 20), (250, 240, 220))
    ImageDraw.Draw(image).text((10 - left, 10 - top), text, font=font, fill=(30, 30, 30))
    return np.array(image)


def similarity(first, second):
    a, b = (np.frombuffer(base64.b64decode(value), np.int8).astype(float) for value in (first, second))
    return a @ b / np.linalg.norm(a) / np.linalg.norm(b)


def test_same_font_is_similar_for_other_names_and_other_fonts_are_not():
    marker = signature([text_image("Rina Wulandari", "PermanentMarker-Regular")])
    assert similarity(marker, signature([text_image("Budi Santoso", "PermanentMarker-Regular")])) >= 0.7
    assert similarity(marker, signature([text_image("Rina Wulandari", "Pacifico-Regular")])) < 0.7


def test_blurry_or_empty_text_has_no_signature():
    image = text_image("Rina Wulandari", "PermanentMarker-Regular")
    assert signature([cv2.GaussianBlur(image, (0, 0), 4)]) is None
    assert signature([np.full((40, 200, 3), 255, np.uint8)]) is None
    assert signature([]) is None


def test_only_texts_with_a_position_get_a_signature():
    image = text_image("Rina Wulandari", "PermanentMarker-Regular")
    rows, cols = image.shape[:2]
    checks = [{"key": "name", "found": [{"text": "x", "box": [0, 0, 1, rows / cols]}]}, {"key": "tamper"}]
    add_font_signatures(checks, image)
    assert checks[0]["font_signature"] == signature([image])
    assert "font_signature" not in checks[1]
