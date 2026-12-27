"""Alur process_certificate dengan model berat diganti tiruan."""
import contextlib
import sys
import types

import cv2
import numpy as np
import pytest

TEXT = "Budi Santoso Webinar Keamanan Data Pribadi Laboratorium Contoh 23 Oktober 2022"


@pytest.fixture
def verifier(monkeypatch, tmp_path):
    loader = types.ModuleType("model.ocr_loader")
    pixels = types.SimpleNamespace(pixel_values=types.SimpleNamespace(to=lambda device: None))
    loader.processor = lambda images, return_tensors: pixels
    loader.processor.batch_decode = lambda ids, skip_special_tokens: [TEXT]
    loader.model = types.SimpleNamespace(generate=lambda values: None)
    loader.device = "cpu"
    loader.reader = types.SimpleNamespace(readtext=lambda path: [([[0, 0], [50, 0], [50, 20], [0, 20]], TEXT, 0.99)])
    font = types.ModuleType("model.font_loader")
    font.predict_font = lambda image: None
    monkeypatch.setitem(sys.modules, "model.ocr_loader", loader)
    monkeypatch.setitem(sys.modules, "model.font_loader", font)
    torch = types.ModuleType("torch")
    torch.no_grad = contextlib.nullcontext
    monkeypatch.setitem(sys.modules, "torch", torch)
    monkeypatch.delitem(sys.modules, "model.ocr_verifier", raising=False)
    monkeypatch.delenv("TAVILY_API_KEY", raising=False)
    monkeypatch.chdir(tmp_path)
    import model.ocr_verifier as module
    yield module
    sys.modules.pop("model.ocr_verifier", None)


def test_no_search_gives_reasons_and_no_score(verifier, tmp_path):
    path = tmp_path / "a.png"
    cv2.imwrite(str(path), np.full((40, 80, 3), 255, np.uint8))
    result = verifier.process_certificate(
        "Budi Santoso", None, "Laboratorium Contoh", "2022-10-23", "2022-10-23",
        "Webinar Keamanan Data Pribadi", None, "a.png", str(path),
    )
    assert result["verdict"] == "tidak_pasti"
    assert "final_score" not in result
    assert result["match_scores"] == {"name": 100.0, "organizer": 100.0, "end_date": 100.0, "event_name": 100.0}
    assert {c["key"]: c["code"] for c in result["checks"]}["event_evidence"] == "search_unavailable"
