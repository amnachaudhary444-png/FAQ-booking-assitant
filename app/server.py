"""HTTP API + static widget.

Run:  uvicorn app.server:app --port 8000
Then open http://localhost:8000/ for the demo page.
"""
from __future__ import annotations

import os
from pathlib import Path

from fastapi import FastAPI, HTTPException
from fastapi.middleware.cors import CORSMiddleware
from fastapi.responses import FileResponse
from fastapi.staticfiles import StaticFiles
from pydantic import BaseModel, Field

from .assistant import Assistant

STATIC = Path(__file__).parent.parent / "static"

app = FastAPI(title="Booking assistant")
app.add_middleware(
    CORSMiddleware,
    # the business website(s) that embed the widget, comma-separated
    allow_origins=[o for o in os.environ.get("ALLOWED_ORIGINS", "http://localhost:8000").split(",") if o],
    allow_methods=["POST", "GET"],
    allow_headers=["Content-Type"],
)
assistant = Assistant(data_dir=os.environ.get("DATA_DIR", "data"))


class ChatIn(BaseModel):
    session_id: str | None = None
    message: str = Field(max_length=4000)


class HoldIn(BaseModel):
    session_id: str
    hold_id: str


@app.post("/api/session")
def new_session():
    cfg = assistant.cfg
    return {"session_id": assistant.new_session(),
            "greeting": f"Hi! I'm the {cfg['name']} assistant. I can answer questions about the clinic "
                        "and book appointments. How can I help?",
            "disclaimer": f"AI assistant. Not medical advice. In an emergency call 911. Front desk: {cfg['phone']}",
            "phone": cfg["phone"]}


@app.post("/api/chat")
def chat(body: ChatIn):
    sid = body.session_id
    if not sid or sid not in assistant.sessions:
        raise HTTPException(409, "session expired")
    return assistant.chat(sid, body.message)


@app.post("/api/confirm")
def confirm(body: HoldIn):
    if body.session_id not in assistant.sessions:
        raise HTTPException(409, "session expired")
    return assistant.confirm(body.session_id, body.hold_id)


@app.post("/api/cancel-hold")
def cancel_hold(body: HoldIn):
    if body.session_id not in assistant.sessions:
        raise HTTPException(409, "session expired")
    return assistant.cancel_hold(body.session_id, body.hold_id)


@app.get("/")
def demo():
    return FileResponse(STATIC / "demo.html")


app.mount("/static", StaticFiles(directory=STATIC), name="static")
