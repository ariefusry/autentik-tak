import base64
from datetime import date

import cv2
import numpy as np
import pytest

from model.text_evidence import add_boxes, add_evidence, locate_date, locate_text, page_image


def items(*texts):
    return [{"easyocr": text, "trocr": text, "box": [0, i / 10, 1, (i + 1) / 10]} for i, text in enumerate(texts)]


def texts(found):
    return [item["easyocr"] for item in found]


CERTIFICATE = items("Diberikan kepada", "Rina Wulandari", "Webinar Keamanan", "Data Pribadi", "Rina Contoh, Ketua", "Minggu,", "23 Oktober", "2022")


def test_whole_text_wins_over_parts():
    assert texts(locate_text(CERTIFICATE, ["Rina Wulandari"])) == ["Rina Wulandari"]


def test_event_name_split_over_two_lines():
    assert texts(locate_text(CERTIFICATE, ["Webinar Keamanan Data Pribadi"])) == ["Webinar Keamanan", "Data Pribadi"]


@pytest.mark.parametrize("value", ["Budi Santoso", "", None])
def test_nothing_is_shown_for_text_that_is_not_there(value):
    assert locate_text(CERTIFICATE, [value]) == []
    assert locate_text([], ["Budi"]) == []


def test_date_in_one_piece_split_or_year_only():
    assert texts(locate_date(items("a", "23 Oktober 2022"), date(2022, 10, 23))) == ["23 Oktober 2022"]
    assert texts(locate_date(CERTIFICATE, date(2022, 10, 23))) == ["23 Oktober", "2022"]
    assert texts(locate_date(items("LOMBA 2022"), date(2022, 10, 23))) == ["LOMBA 2022"]
    assert locate_date(CERTIFICATE, None) == [] == locate_date(CERTIFICATE, date(2019, 1, 1))


def test_boxes_and_evidence_follow_the_image():
    image = np.full((400, 3000, 3), 255, np.uint8)
    final = [{"easyocr": "Rina Wulandari", "trocr": "Rina"}]
    add_boxes(final, [{"bbox": {"x_min": 300, "y_min": 100, "x_max": 1500, "y_max": 200}}], image)
    checks = [{"key": "name"}, {"key": "tamper"}]
    add_evidence(checks, final, "Rina Wulandari", ["Webinar", None], ["Lab"], None)
    assert checks == [{"key": "name", "found": [{"text": "Rina Wulandari", "box": [0.1, 0.03333, 0.5, 0.06667]}]}, {"key": "tamper"}]
    page = cv2.imdecode(np.frombuffer(base64.b64decode(page_image(image)), np.uint8), 1)
    assert page.shape[1] == 2000
