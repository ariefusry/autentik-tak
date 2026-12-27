import json

import httpx
import pytest

from model import llm_helper

RESULTS = [{"title": "A", "description": "a"}, {"title": "B", "description": "b"}]
EVENT = {"nama": "Webinar", "penyelenggara": "Lab", "tanggal": "2022-10-23"}


def note(index=0, same_event="yes", reason="cocok"):
    return {"index": index, "same_event": same_event, "reason": reason}


def reply(content, status=200):
    body = {"choices": [{"message": {"content": content}}]}
    return httpx.Response(status, json=body, request=httpx.Request("POST", llm_helper.GROQ_URL))


def test_negative_answer_containing_ya_stays_negative():
    content = json.dumps({"results": [note(same_event="no", reason="Tidak, acaranya berbeda")]})
    assert llm_helper.parse_notes(content, 2)[0]["same_event"] == "no"


@pytest.mark.parametrize("content", ["YA Sesuai", "[]", '{"results": []}',
                                     '{"results": [{"index": 9, "same_event": "yes", "reason": ""}]}',
                                     '{"results": [{"index": 0, "same_event": "ya", "reason": ""}]}'])
def test_invalid_answer_is_rejected(content):
    with pytest.raises(ValueError):
        llm_helper.parse_notes(content, 2)


def test_falls_back_to_second_model(monkeypatch):
    monkeypatch.setenv("GROQ_API_KEY", "test")
    used = []

    def post(url, headers, json, timeout):
        used.append(json["model"])
        return reply("", 429) if len(used) == 1 else reply('{"results": [{"index": 1, "same_event": "unclear", "reason": "x"}]}')

    monkeypatch.setattr(httpx, "post", post)
    assert llm_helper.compare_results(EVENT, RESULTS)[0]["index"] == 1
    assert used == ["openai/gpt-oss-20b", "openai/gpt-oss-120b"]


def test_no_key_or_network_failure_returns_none(monkeypatch):
    monkeypatch.delenv("GROQ_API_KEY", raising=False)
    assert llm_helper.compare_results(EVENT, RESULTS) is None
    monkeypatch.setenv("GROQ_API_KEY", "test")

    def fail(*args, **kwargs):
        raise httpx.ConnectError("mati")

    monkeypatch.setattr(httpx, "post", fail)
    assert llm_helper.compare_results(EVENT, RESULTS) is None


def test_long_snippets_are_cut(monkeypatch):
    monkeypatch.setenv("GROQ_API_KEY", "test")
    sent = {}

    def post(url, headers, json, timeout):
        sent.update(json)
        return reply('{"results": [{"index": 0, "same_event": "no", "reason": "x"}]}')

    monkeypatch.setattr(httpx, "post", post)
    llm_helper.compare_results(EVENT, [{"title": "A", "description": "z" * 5000}])
    assert sent["messages"][1]["content"].count("z") == llm_helper.MAX_SNIPPET
