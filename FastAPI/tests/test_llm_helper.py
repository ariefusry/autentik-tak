import json

import httpx
import pytest

from model import llm_helper

PAGE = "Webinar Keamanan Data oleh Laboratorium Contoh, 23 Oktober 2022 di Zoom"
LINK = "https://a.id"


def answer(**changes):
    return json.dumps({"summary": "Webinar tentang data.", "event_name": "Webinar Keamanan Data",
                       "organizer": "Laboratorium Contoh", "event_date": "23 Oktober 2022", **changes})


def reply(content, status=200):
    body = {"choices": [{"message": {"content": content}}]}
    return httpx.Response(status, json=body, request=httpx.Request("POST", llm_helper.GROQ_URL))


def test_summary_lists_quotes_and_source():
    assert llm_helper.to_text(answer(), PAGE, LINK).splitlines() == [
        "Webinar tentang data.", "Nama acara: Webinar Keamanan Data", "Penyelenggara: Laboratorium Contoh",
        "Waktu: 23 Oktober 2022", "Sumber: https://a.id",
    ]


@pytest.mark.parametrize("value", [None, "", "24 Oktober 2023", "Universitas Karangan", 5])
def test_quote_that_is_not_on_the_page_is_dropped(value):
    assert "Waktu" not in llm_helper.to_text(answer(event_date=value), PAGE, LINK)


@pytest.mark.parametrize("content", ["Asli", "[]", "{}", '{"summary": " "}', '{"summary": 1}'])
def test_invalid_answer_is_rejected(content):
    with pytest.raises(ValueError):
        llm_helper.to_text(content, PAGE, LINK)


def test_falls_back_to_second_model(monkeypatch):
    monkeypatch.setenv("GROQ_API_KEY", "test")
    monkeypatch.delenv("GROQ_MODEL", raising=False)
    monkeypatch.delenv("GROQ_FALLBACK_MODEL", raising=False)
    used = []

    def post(url, headers, json, timeout):
        used.append(json["model"])
        return reply("", 429) if len(used) == 1 else reply(answer())

    monkeypatch.setattr(httpx, "post", post)
    assert llm_helper.summarize_page("Webinar", PAGE, LINK).startswith("Webinar tentang data.")
    assert used == ["openai/gpt-oss-20b", "openai/gpt-oss-120b"]


def test_no_key_or_network_failure_returns_none(monkeypatch):
    monkeypatch.delenv("GROQ_API_KEY", raising=False)
    assert llm_helper.summarize_page("Webinar", PAGE, LINK) is None
    monkeypatch.setenv("GROQ_API_KEY", "test")

    def fail(*args, **kwargs):
        raise httpx.ConnectError("mati")

    monkeypatch.setattr(httpx, "post", fail)
    assert llm_helper.summarize_page("Webinar", PAGE, LINK) is None


def test_long_page_is_cut_around_the_event():
    cut = llm_helper.cut_page("z " * 20000 + PAGE + " y" * 20000, "Webinar Keamanan Data")
    assert PAGE in cut and len(cut) == llm_helper.MAX_PAGE
