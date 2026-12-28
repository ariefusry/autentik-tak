import hmac
import os
import threading

from fastapi import APIRouter, Depends, File, Form, Header, HTTPException, UploadFile

from model.autofill import suggest
from model.image_loader import UnsupportedFile, load_image
from model.ocr_loader import read_texts
from model.ocr_verifier import process_certificate, process_internal_certificate

MAX_FILE_BYTES = int(os.getenv("MAX_FILE_MB", "5")) * 1024 * 1024

# Model dipakai bersama, jadi OCR dijalankan satu per satu.
ocr_lock = threading.Lock()


def require_token(x_service_token: str = Header("")):
    """Hanya Laravel yang boleh memanggil layanan ini."""
    expected = os.getenv("SERVICE_TOKEN", "")
    if not expected:
        raise HTTPException(503, "SERVICE_TOKEN belum diatur")
    if not hmac.compare_digest(x_service_token.encode(), expected.encode()):
        raise HTTPException(401, "Token tidak sah")


def read_upload(berkas: UploadFile = File(...)):
    data = berkas.file.read(MAX_FILE_BYTES + 1)
    if len(data) > MAX_FILE_BYTES:
        raise HTTPException(413, "File terlalu besar")
    return data


router = APIRouter(
    prefix="/certificate", tags=["Certificate Verification"], dependencies=[Depends(require_token)]
)


@router.post("/suggest")
def suggest_form(data: bytes = Depends(read_upload)):
    """Isian formulir yang tertulis di sertifikat. Tidak ada yang disimpan atau dikirim keluar."""
    try:
        with ocr_lock:
            return suggest(read_texts(load_image(data)))
    except UnsupportedFile as error:
        raise HTTPException(415, str(error)) from error


@router.post("/verify")
def verify_certificate(
    nama: str = Form(...),
    tahun_akademik: str = Form(None),
    penyelenggara: str = Form(...),
    tanggal_mulai: str = Form(None),
    tanggal_selesai: str = Form(None),
    nama_kegiatan: str = Form(...),
    nama_kegiatan_inggris: str = Form(None),
    data: bytes = Depends(read_upload),
):
    try:
        with ocr_lock:
            return process_certificate(
                nama,
                tahun_akademik,
                penyelenggara,
                tanggal_mulai,
                tanggal_selesai,
                nama_kegiatan,
                nama_kegiatan_inggris,
                data,
            )
    except UnsupportedFile as error:
        raise HTTPException(415, str(error)) from error


@router.post("/verify-internal")
def verify_internal_certificate(
    nama: str = Form(...),
    penyelenggara: str = Form(...),
    tanggal_mulai: str = Form(None),
    tanggal_selesai: str = Form(None),
    nama_kegiatan: str = Form(...),
    nama_kegiatan_inggris: str = Form(None),
    nim: str = Form(None),
    data: bytes = Depends(read_upload),
):
    try:
        with ocr_lock:
            return process_internal_certificate(
                nama,
                penyelenggara,
                tanggal_mulai,
                tanggal_selesai,
                nama_kegiatan,
                nama_kegiatan_inggris,
                data,
                nim,
            )
    except UnsupportedFile as error:
        raise HTTPException(415, str(error)) from error
