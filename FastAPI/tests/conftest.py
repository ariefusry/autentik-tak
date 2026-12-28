"""Model berat diganti tiruan supaya test cepat dan tidak mengunduh apa pun."""
import sys
import types

import pytest

TEXT = "Budi Santoso Webinar Keamanan Data Pribadi Laboratorium Contoh 23 Oktober 2022"
STUBBED = ("model.ocr_verifier", "routers.certificate_router", "main")


@pytest.fixture
def fake_models(monkeypatch):
    loader = types.ModuleType("model.ocr_loader")
    loader.read_texts = lambda image: [((0, 0, 50, 20), TEXT, 0.99)]
    font = types.ModuleType("model.font_loader")
    font.predict_font = lambda image: None
    for name, module in {"model.ocr_loader": loader, "model.font_loader": font}.items():
        monkeypatch.setitem(sys.modules, name, module)
    for name in STUBBED:
        monkeypatch.delitem(sys.modules, name, raising=False)
    monkeypatch.delenv("TAVILY_API_KEY", raising=False)
    yield
    for name in STUBBED:
        sys.modules.pop(name, None)
