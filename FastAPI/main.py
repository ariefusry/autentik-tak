from fastapi import FastAPI
from routers.certificate_router import router as certificate_router

app = FastAPI()

app.include_router(certificate_router)

@app.get("/")
def root():
    return {"message": "API running"}
