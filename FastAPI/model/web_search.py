"""Pencarian bukti acara lewat Tavily."""
import os

import httpx

TAVILY_URL = "https://api.tavily.com/search"


def search_event(nama_kegiatan, penyelenggara, year=None, max_results=10):
    """Daftar hasil, [] kalau tidak ada, atau None kalau pencarian gagal.

    Hanya data acara yang dikirim. Nama dan NIM mahasiswa tidak boleh masuk ke query.
    """
    key = os.getenv("TAVILY_API_KEY")
    if not key:
        return None

    query = " ".join(str(part) for part in (nama_kegiatan, penyelenggara, year) if part)
    try:
        response = httpx.post(
            TAVILY_URL,
            headers={"Authorization": f"Bearer {key}"},
            json={"query": query[:400], "max_results": max_results, "search_depth": "basic", "country": "indonesia"},
            timeout=30,
        )
        response.raise_for_status()
        items = response.json()["results"]
        return [
            {"title": item.get("title"), "link": item.get("url"), "description": item.get("content") or "-"}
            for item in items
        ]
    except (httpx.HTTPError, ValueError, KeyError, TypeError, AttributeError) as error:
        status = getattr(getattr(error, "response", None), "status_code", "")
        print(f"Pencarian Tavily gagal: {type(error).__name__} {status}")
        return None
