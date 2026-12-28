from datetime import datetime

from rapidfuzz import fuzz

# Import global model loader
from model.ocr_loader import read_texts
from model.conclusion import PREFIX, conclude
from model.file_info import check_file_info
from model.font_loader import predict_font
from model.image_loader import load_image
from model.llm_helper import summarize_page
from model.official_page import check_official
from model.font_signature import add_font_signatures
from model.text_evidence import add_boxes, add_evidence, page_image
from model.tamper import check_tamper, draw_preview
from model.verdict import check_nim, evaluate, evaluate_internal, nearest_page, page_text, printed_name
from model.web_search import search_evidence

# Kemiripan dengan isian supaya font sebuah teks ditebak
FUZZ_THRESHOLD = 70


def parse_date(value):
    if not value:
        return None
    try:
        return datetime.strptime(value, "%Y-%m-%d")
    except ValueError:
        return None


def date_variations(dt):
    if not dt:
        return []
    return [
        dt.strftime("%d/%m/%Y"),
        dt.strftime("%d-%m-%Y"),
        dt.strftime("%d %b %Y"),
        dt.strftime("%B %d, %Y"),
        dt.strftime("%Y/%m/%d"),
        dt.strftime("%Y-%m-%d"),
        dt.strftime("%d %B %Y"),
    ]


def read_certificate(file_data, penyelenggara, targets, listed=False):
    """OCR, font, halaman resmi dari QR, dan cek timpaan. targets menentukan teks mana yang font-nya diperiksa."""
    # RGB untuk semua jenis file
    img = load_image(file_data)
    final_texts = []
    font_results = []

    for (x_min, y_min, x_max, y_max), text, confidence in read_texts(img):
        wanted = [value for target in targets.values() for value in (target if isinstance(target, list) else [target]) if value]
        similar = any(fuzz.partial_ratio(text.lower(), str(value).lower()) >= FUZZ_THRESHOLD for value in wanted)
        font = predict_font(img[y_min:y_max, x_min:x_max]) if similar else None

        final_texts.append({"text": text, "confidence": confidence, "font": font})
        font_results.append({
            "text": text,
            "font_class": font["class"] if font else None,
            "google_font": font["google_font"][0] if font and font["google_font"] else None,
            "style": font["google_font"][1] if font and font["google_font"] else None,
            "font_confidence": float(font["confidence"]) if font else None,
            "ocr_confidence": confidence,
            "bbox": {"x_min": x_min, "y_min": y_min, "x_max": x_max, "y_max": y_max},
        })

    add_boxes(final_texts, font_results, img)

    final_output = " ".join(item["text"] for item in final_texts)
    official = check_official(img, final_output, targets["nama"])

    # Teks yang nyaris tidak terbaca biasanya hiasan, bukan tulisan
    tamper = check_tamper(file_data, img, [
        (item["text"], tuple(item["bbox"][key] for key in ("x_min", "y_min", "x_max", "y_max")))
        for item in font_results
        if item["ocr_confidence"] >= 0.3
    ], targets["nama"], listed or bool(official and official["status"] == "pass"))

    return final_output, final_texts, font_results, official, tamper, draw_preview(img, tamper["regions"]), img


def process_certificate(
    nama,
    tahun_akademik,
    penyelenggara,
    tanggal_mulai,
    tanggal_selesai,
    nama_kegiatan,
    nama_kegiatan_inggris,
    file_data
):
    event_dt = parse_date(tanggal_selesai) or parse_date(tanggal_mulai)
    final_output, final_texts, font_results, official, tamper, tamper_preview, image = read_certificate(file_data, penyelenggara, {
        "nama": nama,
        "nama_kegiatan": nama_kegiatan,
        "penyelenggara": penyelenggara,
        "tanggal_selesai": date_variations(event_dt),
    })

    # === 5. Pencarian bukti acara ===
    event_names = [nama_kegiatan, nama_kegiatan_inggris]
    organizers = [penyelenggara, printed_name(final_output, penyelenggara)]
    event_date = event_dt.date() if event_dt else None
    google_results = search_evidence(event_names, organizers, event_date)

    # === 6. Putusan dari aturan ===
    result = evaluate(
        final_output,
        nama,
        nama_kegiatan,
        nama_kegiatan_inggris,
        penyelenggara,
        event_date,
        google_results,
        tamper,
        official,
    )

    # === 7. Simpulan dan ringkasan halaman bukti dari LLM, tidak mengubah putusan ===
    if google_results is None:
        verifikasi_text = "Verifikasi AI tidak tersedia."
    elif not google_results:
        verifikasi_text = "Tidak ada hasil pencarian relevan."
    elif not result["supporting_results"]:
        verifikasi_text = "Tidak ada halaman web yang cukup kuat sebagai bukti acara ini."
    else:
        proof = google_results[result["supporting_results"][0]]
        verifikasi_text = summarize_page(nama_kegiatan, page_text(proof), proof["link"]) or "Verifikasi AI tidak tersedia."

    nearest = nearest_page(google_results, event_names, organizers, event_date)
    conclusion = conclude(result["verdict"], result["checks"], nearest, penyelenggara)
    verifikasi_text = f"{PREFIX}{conclusion}\n\n{verifikasi_text}"

    add_evidence(result["checks"], final_texts, nama, event_names, organizers, event_date)
    add_font_signatures(result["checks"], image)
    info = check_file_info(file_data, event_date)
    if info:
        result["checks"].append(info)

    by_key = {check["key"]: check for check in result["checks"]}
    match_scores = {
        "name": by_key["name"]["score"],
        "organizer": by_key["organizer"]["score"],
        "end_date": 100.0 if by_key["date"]["status"] == "pass" else 0.0,
        "event_name": by_key["event_name"]["score"],
    }

    return {
        "verdict": result["verdict"],
        "checks": result["checks"],
        "tamper_preview": tamper_preview,
        "page_image": page_image(image),
        "supporting_results": result["supporting_results"],
        "match_scores": match_scores,
        "verifikasi_ai": verifikasi_text,
        "ocr_text": final_output,
        "ocr_details": final_texts,
        "font_results": font_results,
        # Isi halaman hanya untuk mencari bukti, tidak ikut disimpan
        "google_results": [{key: r[key] for key in ("title", "link", "description")} for r in google_results or []],
    }


def process_internal_certificate(
    nama,
    penyelenggara,
    tanggal_mulai,
    tanggal_selesai,
    nama_kegiatan,
    nama_kegiatan_inggris,
    file_data,
    nim=None,
):
    """Sertifikat internal: dicocokkan dengan data kegiatan Telkom, tanpa pencarian web."""
    start, end = parse_date(tanggal_mulai), parse_date(tanggal_selesai)
    final_output, final_texts, font_results, official, tamper, tamper_preview, _ = read_certificate(file_data, penyelenggara, {
        "nama": nama,
        "nama_kegiatan": nama_kegiatan,
        "penyelenggara": penyelenggara,
        "tanggal_selesai": date_variations(end or start),
    }, listed=True)
    result = evaluate_internal(
        final_output,
        nama,
        [nama_kegiatan, nama_kegiatan_inggris],
        penyelenggara,
        [dt.date() for dt in (start, end) if dt],
        tamper,
        check_nim([final_output] + [item["text"] for item in final_texts], nim) if nim else None,
        official,
    )
    info = check_file_info(file_data, (start or end).date() if start or end else None)
    if info:
        result["checks"].append(info)
    return {
        "verdict": result["verdict"],
        "checks": result["checks"],
        "tamper_preview": tamper_preview,
        "ocr_text": final_output,
        "ocr_details": final_texts,
        "font_results": font_results,
    }
