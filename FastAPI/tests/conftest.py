"""Model berat diganti tiruan supaya test cepat dan tidak mengunduh apa pun."""
import contextlib
import sys
import types

import pytest

TEXT = "Budi Santoso Webinar Keamanan Data Pribadi Laboratorium Contoh 23 Oktober 2022"
STUBBED = ("model.ocr_verifier", "routers.certificate_router", "main")


@pytest.fixture
def fake_models(monkeypatch):
    loader = types.ModuleType("model.ocr_loader")
    pixels = types.SimpleNamespace(pixel_values=types.SimpleNamespace(to=lambda device: None))
    loader.processor = lambda images, return_tensors: pixels
    loader.processor.batch_decode = lambda ids, skip_special_tokens: [TEXT]
    loader.model = types.SimpleNamespace(generate=lambda values: None)
    loader.device = "cpu"
    loader.reader = types.SimpleNamespace(readtext=lambda image, canvas_size: [([[-3, -2], [50, 0], [50, 20], [0, 20]], TEXT, 0.99)])
    font = types.ModuleType("model.font_loader")
    font.predict_font = lambda image: None
    torch = types.ModuleType("torch")
    torch.no_grad = contextlib.nullcontext
    for name, module in {"model.ocr_loader": loader, "model.font_loader": font, "torch": torch}.items():
        monkeypatch.setitem(sys.modules, name, module)
    for name in STUBBED:
        monkeypatch.delitem(sys.modules, name, raising=False)
    monkeypatch.delenv("TAVILY_API_KEY", raising=False)
    yield
    for name in STUBBED:
        sys.modules.pop(name, None)
