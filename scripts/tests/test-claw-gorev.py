#!/usr/bin/env python3
"""scripts/claw-gorev.sh testleri (07.11.2026): sahte Claw sunucusuyla, ağa çıkmadan.
Kullanım: python3 scripts/tests/test-claw-gorev.py"""
import http.server
import json
import os
import subprocess
import sys
import tempfile
import threading

BETIK = os.path.join(os.path.dirname(os.path.abspath(__file__)), "..", "claw-gorev.sh")
ANAHTAR = "K" * 64
istekler = []
gecti = kaldi = 0


def kontrol(kosul, ad):
    global gecti, kaldi
    gecti, kaldi = (gecti + 1, kaldi) if kosul else (gecti, kaldi + 1)
    print(("  ✓ " if kosul else "  ✗ ") + ad)


class Sahte(http.server.BaseHTTPRequestHandler):
    def log_message(self, *a):
        pass

    def _yanit(self, kod, govde):
        b = json.dumps(govde).encode()
        self.send_response(kod); self.send_header("Content-Type", "application/json"); self.end_headers(); self.wfile.write(b)

    def _kayit(self):
        n = int(self.headers.get("Content-Length") or 0)
        govde = json.loads(self.rfile.read(n) or b"{}") if n else None
        istekler.append((self.command, self.path, self.headers.get("X-API-Key"), govde))
        return govde

    def do_GET(self):
        self._kayit()
        if self.headers.get("X-API-Key") != ANAHTAR:
            return self._yanit(401, {"error": "Unauthorized"})
        if self.path.startswith("/todos/7"):
            return self._yanit(200, {"todo": {"id": 7, "status": "decision", "title": "Deneme", "decision_question": "A mı B mi?",
                                              "decision_options": ["A", "B"], "decision_answer": None},
                                     "comments": [{"created_at": "2026-11-07 20:00:00", "body": "dal claw/7-deneme"}]})
        if self.path.startswith("/todos?status=review"):
            return self._yanit(200, {"todos": [{"id": 7, "status": "review", "title": "Deneme"}]})
        return self._yanit(200, {"todos": []})

    def do_POST(self):
        g = self._kayit()
        if self.path == "/todos":
            return self._yanit(201, {"todo": {"id": 9, "title": g["title"]}})
        if self.path == "/todos/5/status":
            return self._yanit(500, {"error": "x"})
        return self._yanit(200, {"ok": True})


sunucu = http.server.HTTPServer(("127.0.0.1", 0), Sahte)
threading.Thread(target=sunucu.serve_forever, daemon=True).start()
url = f"http://127.0.0.1:{sunucu.server_port}"

with tempfile.TemporaryDirectory() as t:
    proje = os.path.join(t, "proje", "alt"); os.makedirs(proje)
    open(os.path.join(t, "proje", ".env"), "w").write(f"ACR_CLAW_URL={url}\nACR_CLAW_KEY='{ANAHTAR}'\n")

    def kos(*args, girdi=None, cwd=proje):
        r = subprocess.run(["bash", BETIK, *args], input=girdi, capture_output=True, text=True, cwd=cwd,
                           env={"PATH": "/usr/bin:/bin:/usr/local/bin:/opt/homebrew/bin"})
        return r.returncode, r.stdout + r.stderr

    rc, out = kos("yaz", "Ses düzelt", "-", "--oncelik", "high", girdi="Ayrıntılı tarif\nikinci satır")
    son = istekler[-1]
    kontrol(rc == 0 and "iş #9 kuyrukta" in out, "yaz: iş numarası döner")
    kontrol(son[0] == "POST" and son[1] == "/todos" and son[3] == {"title": "Ses düzelt", "description": "Ayrıntılı tarif\nikinci satır", "priority": "high"},
            "yaz: başlık, çok satırlı açıklama ve öncelik doğru gider")
    kontrol(son[2] == ANAHTAR and ANAHTAR not in out, "anahtar üst klasördeki .env'den alınır, ekrana yazılmaz")

    rc, out = kos("durum", "7")
    kontrol(rc == 0 and "KARAR BEKLİYOR: A mı B mi?" in out and "dal claw/7-deneme" in out, "durum: karar sorusu ve son yorum görünür")

    rc, out = kos("liste")
    kontrol(rc == 0 and "#7 [review] Deneme" in out, "liste: incelemedeki iş görünür")

    rc, out = kos("kapat", "8")
    kontrol(rc == 0 and istekler[-1][1] == "/todos/8/status" and istekler[-1][3] == {"status": "done"}, "kapat: done gönderir")

    rc, out = kos("kapat", "5")
    kontrol(rc != 0 and "HTTP 500" in out, "sunucu hatası sıfırdan farklı çıkış verir")

    rc, out = kos("yorum", "8", "-", girdi='Tırnak " ve satır\nsonu')
    kontrol(rc == 0 and istekler[-1][3] == {"body": 'Tırnak " ve satır\nsonu'}, "yorum: özel karakterler bozulmadan gider")

    bos = os.path.join(t, "bos"); os.makedirs(bos)
    rc, out = kos("liste", cwd=bos)
    kontrol(rc == 2 and ".env yok" in out, ".env yoksa açık hata")

sunucu.shutdown()
print(f"\n=== Sonuç: {gecti} geçti, {kaldi} kaldı ===")
sys.exit(1 if kaldi else 0)
