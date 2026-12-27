"""Membaca file unggahan menjadi gambar RGB, dengan batas ukuran."""
import io

import numpy as np
import pypdfium2 as pdfium
import pypdfium2.raw as pdfium_c
from PIL import Image, ImageOps

MAX_SIDE = 3200
MAX_PIXELS = 50_000_000
PDF_DPI = 300


class UnsupportedFile(ValueError):
    """File bukan PDF, JPG, atau PNG yang bisa dibaca."""


def _full_page_image(page):
    """Piksel asli kalau halaman hanya berisi satu gambar, supaya jejak suntingan tidak hilang karena render ulang."""
    objects = list(page.get_objects(max_depth=1))
    if len(objects) != 1 or objects[0].type != pdfium_c.FPDF_PAGEOBJ_IMAGE or page.get_rotation():
        return None
    a, b, c, d, e, f = objects[0].get_matrix().get()
    width, height = page.get_size()
    if b or c or abs(e) > 1 or abs(f) > 1 or abs(a - width) > 1 or abs(d - height) > 1:
        return None
    columns, rows = objects[0].get_px_size()
    if max(columns, rows) < 1000 or columns * rows > MAX_PIXELS:
        return None
    return objects[0].get_bitmap(render=False).to_pil().convert("RGB")


def _load_pdf(data):
    try:
        document = pdfium.PdfDocument(data)
        try:
            page = document[0]
            scan = _full_page_image(page)
            if scan is not None:
                return scan
            # Skala dihitung dari ukuran halaman supaya halaman raksasa tidak memenuhi memori.
            scale = min(PDF_DPI / 72, MAX_SIDE / max(page.get_size()))
            return page.render(scale=scale).to_pil().convert("RGB")
        finally:
            document.close()
    except (pdfium.PdfiumError, IndexError, ZeroDivisionError) as error:
        raise UnsupportedFile("PDF tidak bisa dibaca") from error


def _load_picture(data):
    try:
        picture = Image.open(io.BytesIO(data), formats=("JPEG", "PNG"))
        if picture.width * picture.height > MAX_PIXELS:
            raise UnsupportedFile("Resolusi gambar terlalu besar")
        picture = ImageOps.exif_transpose(picture)
        if picture.mode in ("RGBA", "LA", "P"):
            picture = picture.convert("RGBA")
            background = Image.new("RGBA", picture.size, "white")
            picture = Image.alpha_composite(background, picture)
        return picture.convert("RGB")
    except (OSError, SyntaxError, Image.DecompressionBombError) as error:
        raise UnsupportedFile("Gambar tidak bisa dibaca") from error


def load_image(data):
    """Halaman pertama PDF, atau gambar JPG/PNG, sebagai array RGB."""
    # Jenis file dibaca dari isinya, bukan dari nama yang dikirim pengguna.
    picture = _load_pdf(data) if data[:1024].lstrip().startswith(b"%PDF") else _load_picture(data)
    picture.thumbnail((MAX_SIDE, MAX_SIDE), Image.Resampling.LANCZOS)
    return np.array(picture)
