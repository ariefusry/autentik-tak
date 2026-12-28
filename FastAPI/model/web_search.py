"""Pencarian bukti acara lewat Tavily."""
import os

import httpx

from model.verdict import core_name, match_page

TAVILY_URL = "https://api.tavily.com/search"
MAX_PAGE = 50_000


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
            json={"query": query[:400], "max_results": max_results, "search_depth": "basic", "country": "indonesia",
                  "include_raw_content": "text"},
            timeout=30,
        )
        response.raise_for_status()
        items = response.json()["results"]
        return [
            {
                "title": item.get("title"),
                "link": item.get("url"),
                "description": item.get("content") or "-",
                # Cuplikan sering tidak memuat tanggal acara, isi halamannya memuat
                "page": (item.get("raw_content") or "")[:MAX_PAGE],
            }
            for item in items
        ]
    except (httpx.HTTPError, ValueError, KeyError, TypeError, AttributeError) as error:
        status = getattr(getattr(error, "response", None), "status_code", "")
        print(f"Pencarian Tavily gagal: {type(error).__name__} {status}")
        return None


def search_evidence(event_names, organizers, event_date):
    """Hasil search_event, ditambah pencarian kedua kalau yang pertama belum memuat bukti lengkap.

    Nama acara yang panjang bisa menenggelamkan penyelenggaranya, jadi yang kedua mendahulukan penyelenggara.
    organizers berisi isian, lalu ejaan di sertifikat.
    """
    name, organizer = event_names[0], organizers[-1]
    results = search_event(name, organizer, event_date.year if event_date else None)
    if results is None or any(all(match_page(item, event_names, organizers, event_date).values()) for item in results):
        return results
    links = {item["link"] for item in results}
    more = search_event(organizer, core_name(name) or name) or []
    return results + [item for item in more if item["link"] not in links]
