from datetime import date

import httpx
import pytest

from model import web_search


def answer(status, body):
    return httpx.Response(status, json=body, request=httpx.Request("POST", web_search.TAVILY_URL))


@pytest.fixture
def key(monkeypatch):
    monkeypatch.setenv("TAVILY_API_KEY", "test")


def test_maps_results_and_sends_only_event_data(monkeypatch, key):
    sent = {}

    def post(url, headers, json, timeout):
        sent.update(json)
        return answer(200, {"results": [{"title": "T", "url": "https://a.id", "content": "isi", "raw_content": "isi lengkap"}, {"title": "U", "url": "https://b.id", "content": "x", "raw_content": None}]})

    monkeypatch.setattr(httpx, "post", post)
    assert web_search.search_event("Webinar", "Lab", 2022) == [
        {"title": "T", "link": "https://a.id", "description": "isi", "page": "isi lengkap"},
        {"title": "U", "link": "https://b.id", "description": "x", "page": ""},
    ]
    assert sent["query"] == "Webinar Lab 2022"


@pytest.mark.parametrize("status", [401, 429, 432, 500])
def test_quota_or_server_error_is_unavailable_not_empty(monkeypatch, key, status):
    monkeypatch.setattr(httpx, "post", lambda *a, **k: answer(status, {}))
    assert web_search.search_event("Webinar", "Lab") is None


def test_no_results_is_empty_list(monkeypatch, key):
    monkeypatch.setattr(httpx, "post", lambda *a, **k: answer(200, {"results": []}))
    assert web_search.search_event("Webinar", "Lab") == []


def test_missing_key_is_unavailable(monkeypatch):
    monkeypatch.delenv("TAVILY_API_KEY", raising=False)
    assert web_search.search_event("Webinar", "Lab") is None


@pytest.mark.parametrize("first, searches", [
    ([], 2), ([{"link": "a", "title": "Kursus Azure (AI-900)", "description": "elevAIte", "page": "Juni 2025"}], 1), (None, 1),
])
def test_second_search_only_when_the_first_has_no_proof(monkeypatch, first, searches):
    asked = []
    monkeypatch.setattr(web_search, "search_event", lambda *args: asked.append(args) or (first if len(asked) == 1 else [{"link": "b"}]))
    result = web_search.search_evidence(["Kursus Azure (AI-900)", None], ["elevalte", "elevAIte"], date(2025, 6, 3))
    assert len(asked) == searches and asked[0] == ("Kursus Azure (AI-900)", "elevAIte", 2025)
    if searches == 2:
        assert asked[1] == ("elevAIte", "azure ai 900") and result == [{"link": "b"}]
