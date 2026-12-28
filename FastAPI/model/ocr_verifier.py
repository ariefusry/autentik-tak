import cv2, torch
from PIL import Image
from datetime import datetime
from rapidfuzz import fuzz
import numpy as np



# Import global model loader
from model.ocr_loader import processor, model, reader, device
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

# Sisi terpanjang saat mencari letak teks. EasyOCR saja memuncak di 5,5 GB pada 2560 (bawaan), 4 GB pada 1920
# dengan hasil baca setara pada 8 sertifikat. Pada 1600 satu tanggal salah terbaca.
OCR_CANVAS = 1920
# Gambar yang sisi terpanjangnya di bawah ini diperbesar dua kali, hanya untuk dibaca
SMALL_SIDE = 1400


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
    # Cek timpaan tetap memakai gambar asli, karena pembesaran mengubah jejak suntingan
    zoom = 2 if max(img.shape[:2]) < SMALL_SIDE else 1
    page = cv2.resize(img, None, fx=zoom, fy=zoom, interpolation=cv2.INTER_LANCZOS4) if zoom > 1 else img

    # Convert ke grayscale
    gray = cv2.cvtColor(page, cv2.COLOR_RGB2GRAY)

    # Kurangi noise
    gray = cv2.bilateralFilter(gray, 11, 17, 17)

    # Adaptive threshold
    thresh = cv2.adaptiveThreshold(
        gray, 255,
        cv2.ADAPTIVE_THRESH_GAUSSIAN_C,
        cv2.THRESH_BINARY,
        31, 10
    )

    # === 3. OCR EasyOCR (global reader) ===
    results = reader.readtext(thresh, canvas_size=OCR_CANVAS)
    
    # === 4. OCR TroCR (FILTERED) ===
    final_texts = []

    CONF_THRESHOLD = 0.6
    KEYWORDS = [
        "nama", "name", "participant", "peserta",
        "certificate", "sertifikat",
        "tanggal", "date",
        "webinar", "workshop", "seminar",
        penyelenggara.lower()
    ]

    MAX_TROCR_BOXES = 25  # proteksi GPU
    trocr_count = 0
    
    font_results = []
    
    FUZZ_THRESHOLD = 70


    for i, (bbox, text_easy, prob) in enumerate(results):

        if prob < 0.01:
            continue
        # === Crop bbox (dipakai untuk OCR & Font) ===
        x_min = max(0, int(min(p[0] for p in bbox)))
        y_min = max(0, int(min(p[1] for p in bbox)))
        x_max = int(max(p[0] for p in bbox))
        y_max = int(max(p[1] for p in bbox))

        crop = page[y_min:y_max, x_min:x_max]
        if crop.size == 0:
            continue

        image = Image.fromarray(crop).convert("RGB")

        image_np = np.array(image)
        do_font_classification = False
        for key, val in targets.items():
            if not val:
                continue
            if isinstance(val, list):
                match_score = max(fuzz.partial_ratio(text_easy.lower(), str(v).lower()) for v in val)
            else:
                match_score = fuzz.partial_ratio(text_easy.lower(), str(val).lower())

            if match_score >= FUZZ_THRESHOLD:
                do_font_classification = True
                break

        font_pred = predict_font(image_np) if do_font_classification else None

        font_results.append({
            "text": text_easy,
            "font_class": font_pred["class"] if font_pred else None,
            "google_font": font_pred["google_font"][0] if font_pred and font_pred["google_font"] else None,
            "style": font_pred["google_font"][1] if font_pred and font_pred["google_font"] else None,
            "font_confidence": float(font_pred["confidence"]) if font_pred else None,
            "ocr_confidence": float(prob),
            "bbox": {
                "x_min": x_min // zoom,
                "y_min": y_min // zoom,
                "x_max": x_max // zoom,
                "y_max": y_max // zoom
            }
        })
        

        text_lower = text_easy.lower()

        # === FILTER 1: confidence rendah ATAU keyword penting ===
        use_trocr = (
            prob < CONF_THRESHOLD or
            any(k in text_lower for k in KEYWORDS)
        )

        if not use_trocr:
            # pakai EasyOCR saja
            final_texts.append({
                "easyocr": text_easy,
                "trocr": text_easy,
                "confidence": prob,
                "accuracy": None,  # TrOCR tidak dijalankan, jadi tidak ada pembanding
                "font": font_pred
            })
            continue

        # === LIMIT JUMLAH TroCR ===
        if trocr_count >= MAX_TROCR_BOXES:
            final_texts.append({
                "easyocr": text_easy,
                "trocr": text_easy,
                "confidence": prob,
                "accuracy": None,  # TrOCR tidak dijalankan, jadi tidak ada pembanding
                "font": font_pred
            })
            continue

        pixel_values = processor(
            images=image,
            return_tensors="pt"
        ).pixel_values.to(device)

        with torch.no_grad():
            generated_ids = model.generate(pixel_values)

        text_trocr = processor.batch_decode(
            generated_ids,
            skip_special_tokens=True
        )[0]

        acc = fuzz.ratio(text_easy.lower(), text_trocr.lower())

        final_texts.append({
            "easyocr": text_easy,
            "trocr": text_trocr,
            "confidence": prob,
            "accuracy": acc,
            "font": font_pred
        })

        trocr_count += 1

    add_boxes(final_texts, font_results, img)

    # Gabungkan hasil TroCR yang valid
    final_output = " ".join([
        item["trocr"]
        for item in final_texts
        if item["confidence"] > 0.01
    ])

    # Bacaan EasyOCR, karena TrOCR kadang mengubah angka yang sudah benar
    official = check_official(img, " ".join(item["easyocr"] for item in final_texts), targets["nama"])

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
        # Kedua hasil OCR dipakai, karena TrOCR kadang mengubah angka yang sudah benar
        check_nim([final_output] + [item["easyocr"] for item in final_texts], nim) if nim else None,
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
