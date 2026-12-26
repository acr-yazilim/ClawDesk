#!/usr/bin/env python3
"""claude --output-format stream-json çıktısını okunur CANLI log satırlarına çevirir.
mac.sh bunu pipe olarak kullanır; `tail -f ~/scripts/acr-claw.log` ile ajanın
her adımı (tool çağrıları, mesajlar) gerçek zamanlı izlenir.

ACR_CLAW_RESULT_FILE verilirse oturum sonunda küçük bir ÖZET yazılır (kimlik havuzu,
docs/KIMLIK-HAVUZU.md): {"seen_result", "is_error", "result", "tool_uses", "num_turns"}.
Kota/kimlik hatası günlükte metin aranarak değil bu yapılandırılmış sonuçtan sınıflanır.

Günlüğe giden HER satırda ACR-Claw anahtarları maskelenir (21.10.2026): iş anahtarı dpa_…,
proje anahtarı dpk_…, yapay zeka anahtarı dak_…, istem iş anahtarı dpi_… (runner 1.5.0,
docs/ISTEM-ISI.md) → "dpa_****". Ajanın Bash komutları (`K=dpa_…; curl …`) böylece günlükte
açık kalmaz. `--mask` ile çağrılınca betik yalnız bu süzgeçtir (JSON ayrıştırmaz): mac.sh
claude'un stderr'ini ve kendi günlük satırlarını buradan geçirir — desen tek yerde durur."""
import json
import os
import re
import sys
import time

SECRET_PATTERN = r"(?<![A-Za-z0-9])(dpa|dpk|dak|dpi)_[A-Za-z0-9]+"
SECRET_RE = re.compile(SECRET_PATTERN)
SECRET_RE_BYTES = re.compile(SECRET_PATTERN.encode("ascii"))


def mask_secrets(text):
    return SECRET_RE.sub(r"\1_****", text)


def mask_stream():
    """stdin → stdout, satır satır, maskeli. Bayt düzeyinde: bozuk UTF-8 satırı da düşmez."""
    out = sys.stdout.buffer
    for line in sys.stdin.buffer:
        out.write(SECRET_RE_BYTES.sub(rb"\1_****", line))
        out.flush()


if __name__ == "__main__" and sys.argv[1:2] == ["--mask"]:
    mask_stream()
    sys.exit(0)

SUMMARY = {"seen_result": False, "is_error": False, "result": "", "tool_uses": 0, "num_turns": 0}


def write_summary():
    path = os.environ.get("ACR_CLAW_RESULT_FILE")
    if not path:
        return
    try:
        tmp = path + ".tmp"
        with open(tmp, "w") as f:
            json.dump(SUMMARY, f, ensure_ascii=False)
        os.replace(tmp, path)
    except OSError:
        pass


def ts():
    return time.strftime("[%Y-%m-%d %H:%M:%S]")


def emit(line):
    print(mask_secrets(f"{ts()}     {line}"), flush=True)


def compact(val, n=160):
    s = str(val).replace("\n", " ⏎ ").strip()
    return s[:n] + ("…" if len(s) > n else "")


TOOL_DETAIL_KEYS = ("command", "file_path", "path", "pattern", "query", "url", "prompt")

for raw in sys.stdin:
    raw = raw.strip()
    if not raw:
        continue
    try:
        ev = json.loads(raw)
    except json.JSONDecodeError:
        emit(compact(raw))
        continue

    t = ev.get("type")
    if t == "system" and ev.get("subtype") == "init":
        emit(f"🚀 Claude oturumu başladı (model: {ev.get('model', '?')})")
    elif t == "assistant":
        for block in (ev.get("message") or {}).get("content", []):
            bt = block.get("type")
            if bt == "text" and block.get("text", "").strip():
                emit(f"💬 {compact(block['text'])}")
            elif bt == "tool_use":
                SUMMARY["tool_uses"] += 1
                name = block.get("name", "?")
                inp = block.get("input") or {}
                detail = next((inp[k] for k in TOOL_DETAIL_KEYS if inp.get(k)), "")
                emit(f"🔧 {name}: {compact(detail, 140)}" if detail else f"🔧 {name}")
    elif t == "user":
        # Sadece tool HATALARINI göster (normal sonuçlar gürültü olur)
        for block in (ev.get("message") or {}).get("content", []):
            if isinstance(block, dict) and block.get("type") == "tool_result" and block.get("is_error"):
                emit(f"⚠️ Tool hatası: {compact(block.get('content', ''), 140)}")
    elif t == "result":
        SUMMARY.update({
            "seen_result": True,
            "is_error": bool(ev.get("is_error")),
            "result": str(ev.get("result") or "")[:6000],
            "num_turns": ev.get("num_turns") if isinstance(ev.get("num_turns"), int) else 0,
        })
        write_summary()
        if ev.get("is_error"):
            emit(f"🏁 Oturum HATAYLA bitti: {compact(ev.get('result', ''))}")
        else:
            secs = round((ev.get("duration_ms") or 0) / 1000)
            emit(f"🏁 Oturum bitti ({ev.get('num_turns', '?')} tur, {secs}sn)")
        res = ev.get("result")
        if res and not ev.get("is_error"):
            print(mask_secrets(str(res)), flush=True)

# Akış sonucu olmadan bittiyse (süreç öldü, bağlantı koptu) yine bir özet bırak
write_summary()
