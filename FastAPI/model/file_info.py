"""Info berkas dari metadata. Hanya informasi: mudah dihapus, dan sertifikat asli pun sering lewat alat PDF."""
import io
import re
from datetime import date

import pypdfium2 as pdfium
from PIL import Image

# Hanya nama dari daftar ini yang ditampilkan, karena metadata bisa berisi apa saja
APPS = [
    "Photoshop", "Illustrator", "InDesign", "GIMP", "Canva", "CorelDRAW", "Affinity", "Photopea", "Pixelmator", "Paint.NET",
    "PicsArt", "Snapseed", "Lightroom", "Inkscape", "Figma", "iLovePDF", "Sejda", "Smallpdf", "PDFescape", "Foxit", "Nitro",
    "Acrobat", "LibreOffice", "PowerPoint", "Word",
]
SOFTWARE, DATE_TIME = 305, 306  # nomor tag EXIF


def _day(text):
    match = re.match(r"(?:D:)?(\d{4}):?(\d{2}):?(\d{2})", text or "")
    try:
        return date(*map(int, match.groups())) if match else None
    except ValueError:
        return None


def _read_pdf(data):
    document = pdfium.PdfDocument(data)
    try:
        meta = document.get_metadata_dict()
    finally:
        document.close()
    # PDF "linearized" memang punya dua penanda akhir sejak dibuat
    saves = data.count(b"%%EOF") - (b"/Linearized" in data[:1024])
    return f'{meta.get("Creator")} {meta.get("Producer")}', _day(meta.get("CreationDate")), _day(meta.get("ModDate")), saves > 1


def _read_picture(data):
    with Image.open(io.BytesIO(data), formats=("JPEG", "PNG")) as picture:
        exif = picture.getexif()
        software = f'{exif.get(SOFTWARE)} {picture.info.get("Software")}'
    tool = re.search(rb'CreatorTool(?:>|=")([^<"]{1,80})', data[:200_000])
    return f'{software} {tool[1].decode("utf-8", "ignore") if tool else ""}', None, _day(str(exif.get(DATE_TIME))), False


def check_file_info(data, event_date):
    """Baris info, atau None kalau metadatanya tidak memuat apa pun yang berguna."""
    try:
        software, created, modified, resaved = (_read_pdf if data[:1024].lstrip().startswith(b"%PDF") else _read_picture)(data)
    except (pdfium.PdfiumError, OSError, SyntaxError, ValueError):
        return None
    app = next((name for name in APPS if re.search(rf"\b{re.escape(name)}\b", software, re.IGNORECASE)), None)
    if modified == created:
        modified = None
    if not (app or created or modified or resaved):
        return None
    return {
        "key": "file", "status": "info", "code": "file_info", "score": None,
        "app": app,
        "created": created and created.isoformat(),
        "modified": modified and modified.isoformat(),
        "before_event": bool(created and event_date and created < event_date),
        "resaved": resaved,
    }
