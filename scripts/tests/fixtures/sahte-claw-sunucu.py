#!/usr/bin/env python3
"""Sahte Claw sunucusu — YALNIZ TEST (scripts/tests/test-mac-sh-prompt.sh).

Runner'ın gerçek curl çağrıları bu sunucuya gider; ağa çıkılmaz. Sunucu 127.0.0.1'de boş bir kapıda açılır ve kapı
numarasını <kapı_dosyası>'na yazar. Her istek (yol, x- başlıkları, gövde) <günlük>'e bir JSON satırı olarak eklenir.

Davranış planla kurulur: POST /__plan gövdesi {"claim": [...], "renew": [...], "release": kod, "result": [...],
"result_error": "lease_lost", "prompt_only": true}. Liste sırayla tüketilir; claim listesi bitince "iş yok" döner,
ötekilerde son değer tekrar eder. /__plan günlüğü de sıfırlar. "prompt_only": sunucunun istem projesi kuralı —
X-Runner-Capabilities başlığında prompt_v1 yoksa claim {"claimed": false, "reason": "capability"} alır. GET
/todos… istekleri günlüğe yazılır ve boş liste alır (kod yolunun karar, açık iş ve onay sorguları).

Kullanım: python3 sahte-claw-sunucu.py <günlük> <kapı_dosyası>
"""
import json
import os
import re
import sys
import threading
from http.server import BaseHTTPRequestHandler, ThreadingHTTPServer

LOG, PORT_FILE = sys.argv[1], sys.argv[2]
LOCK = threading.Lock()
STATE = {"plan": {}, "i": {}}
NO_JOB = {"code": 200, "body": {"claimed": False, "reason": "empty"}}


def take(name, default):
    seq = STATE["plan"].get(name)
    if not isinstance(seq, list):
        return seq if seq is not None else default
    i = STATE["i"].get(name, 0)
    STATE["i"][name] = i + 1
    if i < len(seq):
        return seq[i]
    if name == "claim" or not seq:
        return default
    return seq[-1]


class Handler(BaseHTTPRequestHandler):
    def log_message(self, *args):
        pass

    def reply(self, code, obj):
        data = json.dumps(obj, ensure_ascii=False).encode("utf-8")
        self.send_response(code)
        self.send_header("Content-Type", "application/json")
        self.send_header("Content-Length", str(len(data)))
        self.end_headers()
        self.wfile.write(data)

    def do_GET(self):
        with LOCK:
            headers = {k: v for k, v in self.headers.items() if k.lower().startswith("x-")}
            with open(LOG, "a", encoding="utf-8") as f:
                f.write(json.dumps({"method": "GET", "path": self.path, "headers": headers, "body": ""},
                                   ensure_ascii=False) + "\n")
        if "/todos" in self.path:
            return self.reply(200, {"todos": []})
        return self.reply(404, {"error": "Not found"})

    def do_POST(self):
        size = int(self.headers.get("Content-Length") or 0)
        body = self.rfile.read(size) if size else b""
        path = self.path
        with LOCK:
            if path == "/__plan":
                STATE["plan"] = json.loads(body or b"{}")
                STATE["i"] = {}
                open(LOG, "w").close()
                return self.reply(200, {"ok": True})
            headers = {k: v for k, v in self.headers.items() if k.lower().startswith("x-") or k.lower() == "content-type"}
            with open(LOG, "a", encoding="utf-8") as f:
                f.write(json.dumps({"path": path, "headers": headers, "body": body.decode("utf-8", "replace")},
                                   ensure_ascii=False) + "\n")
            if path.endswith("/claim"):
                caps = [c.strip() for c in self.headers.get("X-Runner-Capabilities", "").lower().split(",")]
                if STATE["plan"].get("prompt_only") and "prompt_v1" not in caps:
                    return self.reply(200, {"claimed": False, "reason": "capability"})
                c = take("claim", NO_JOB)
                return self.reply(c.get("code", 200), c.get("body", {}))
            if path.endswith("/attempts/renew"):
                code = take("renew", 200)
                return self.reply(code, {"ok": True} if code == 200 else {"error": "lease_lost"})
            if path.endswith("/attempts/release"):
                return self.reply(take("release", 200), {"ok": True})
            if re.search(r"/prompt-jobs/[0-9]+/result$", path):
                code = take("result", 200)
                return self.reply(code, {"ok": True, "receipt": False} if code == 200
                                  else {"error": STATE["plan"].get("result_error", "lease_lost")})
            if path.endswith("/heartbeat"):
                return self.reply(200, {"ok": True})
        return self.reply(404, {"error": "Not found"})


server = ThreadingHTTPServer(("127.0.0.1", 0), Handler)
with open(PORT_FILE + ".tmp", "w") as f:
    f.write(str(server.server_address[1]))
os.replace(PORT_FILE + ".tmp", PORT_FILE)
server.serve_forever()
