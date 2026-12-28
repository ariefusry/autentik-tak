"""Menebak isian formulir dari teks sertifikat. Aturan murni; yang tidak yakin dibiarkan kosong.

Nama peserta sengaja tidak ditebak, supaya pemilik sertifikat tetap mengetiknya sendiri.
"""
import re

from model.verdict import _month, find_dates

I = re.IGNORECASE
# Nama kegiatan ada sesudah kata-kata ini, di baris yang sama atau baris berikutnya
EVENT_CUES = [re.compile(pattern, I) for pattern in (
    r"\b(?:dengan )?(?:judul|tema|bertajuk)\s*:?\s*(.*)$",
    r"\bcompleti(?:ng|on of) (?:the )?(?:online |training |short )*(?:course|training|program|workshop|bootcamp)?\s*:?\s*(.*)$",
    r"\bhas taken (?:a/an|an|a)\s*(.+?) at .+$",
    r"\bevent\s*:\s*(.*)$",
    r"\b(?:participant|participation|speaker|committee|winner) (?:of|in|at) (?:the )?(.*)$",
    r"\b(?:dalam|pada) (?:rangka )?(?:kegiatan|acara)\s*:?\s*(.*)$",
)]
ORGANIZER_CUES = [re.compile(pattern, I) for pattern in (
    r"\b(?:diselenggarakan|diadakan|dilaksanakan|diorganisir) oleh\s*:?\s*(.*)$",
    r"\b(?:organi[sz]ed|held|hosted|conducted) by\s*:?\s*(.*)$",
    r"\bhas taken .+? at (.+)$",
)]
# Kelanjutan kalimat, bukan bagian dari nama kegiatan atau penyelenggara
TAIL = re.compile(
    r"\s*(?:,?\s(?:yang|pada tanggal|pada hari|tanggal|bertempat|held|organi[sz]ed|conducted|for your|for his|for her|on)\s.*|[.]\s.*)$", I)
STOP = re.compile(
    r"^(?:yang|pada|di|tanggal|bertempat|diselenggarakan|diadakan|dilaksanakan|oleh|organi[sz]ed|held|hosted|conducted|"
    r"issued|on|by|at|as|sebagai|dan telah|the results|certificate|sertifikat|no\b|nomor)", I)
HELD = re.compile(r"\b(?:pada tanggal|pada hari|diselenggarakan|dilaksanakan|diadakan|held|conducted)\b", I)
RANGE = re.compile(r"\b(\d{1,2})(?:\s+(\w{3,9}))?\s*(?:-|–|—|s\.?/?d\.?|sampai(?: dengan)?|hingga|to)\s*(?=\d{1,2}\s+\w{3,9}\.?,?\s+\d{4})", I)
MAX_LENGTH = 255


def _clean(text):
    text = TAIL.sub("", f"{text} ").strip(" \t\"'“”‘’:;,.-")
    return text if len(re.findall(r"[^\W\d_]", text)) >= 4 else ""


def _height(box):
    return box[3] - box[1]


def _continues(line, following):
    """Judul yang patah ke baris berikutnya: ukuran sama, rapat, dan bukan awal kalimat lain."""
    (box, text), (next_box, next_text) = line, following
    same_size = abs(_height(next_box) - _height(box)) <= 0.15 * _height(box)
    close = next_box[1] - box[3] <= 0.8 * _height(box)
    return same_size and close and not STOP.match(next_text) and not find_dates(next_text)


def _after_cue(lines, cues):
    for cue in cues:
        for index, (_, text) in enumerate(lines):
            match = cue.search(text)
            if not match:
                continue
            value, last = match[1], index
            if not _clean(value):
                last = index + 1
                if last >= len(lines) or STOP.match(lines[last][1]):
                    continue
                value = lines[last][1]
            if _clean(value) == value.strip(" \t\"'“”‘’:;,.-") and last + 1 < len(lines) and _continues(lines[last], lines[last + 1]):
                value = f"{value} {lines[last + 1][1]}"
            if _clean(value):
                return _clean(value)[:MAX_LENGTH]
    return None


def _dates(lines):
    """(mulai, selesai). Tanggal pelaksanaan didahulukan; beberapa tanggal tanpa petunjuk tidak ditebak."""
    dated = [(text, find_dates(text)) for _, text in lines]
    dated = [(text, days) for text, days in dated if days]
    chosen = [item for item in dated if HELD.search(item[0])] or dated
    if len({day for _, days in chosen for day in days}) != 1:
        ranged = [item for item in chosen if len(item[1]) == 2]
        return (min(ranged[0][1]), max(ranged[0][1])) if len(chosen) == 1 and ranged else (None, None)
    text, days = chosen[0]
    end = start = next(iter(days))
    span = RANGE.search(text)
    if span:
        try:
            start = end.replace(day=int(span[1]), month=_month(span[2]) if span[2] else end.month)
        except (TypeError, ValueError):
            pass
    return (start, end) if start <= end else (end, end)


def suggest(texts):
    """texts: daftar (kotak, teks, keyakinan) dari read_texts."""
    lines = [(box, text) for box, text, confidence in texts if confidence >= 0.5]
    start, end = _dates(lines)
    return {
        "nama_kegiatan": _after_cue(lines, EVENT_CUES),
        "penyelenggara": _after_cue(lines, ORGANIZER_CUES),
        "tanggal_mulai": start and start.isoformat(),
        "tanggal_selesai": end and end.isoformat(),
    }
