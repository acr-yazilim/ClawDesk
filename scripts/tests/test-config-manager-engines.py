#!/usr/bin/env python3
"""
ACR-Claw — config-manager.py `engines` komut satırı testleri (docs/KIMLIK-HAVUZU.md).

Kimlik listesi ayrı dosyada (ACR_CLAW_ENGINES_FILE ile geçici dosyaya yönlendirilir);
gerçek ~/scripts dosyalarına DOKUNULMAZ. Ekran (tkinter) yüklenmeden çalışmalıdır.

Kullanım:  python3 scripts/tests/test-config-manager-engines.py
"""
import json
import os
import subprocess
import sys
import tempfile

CM = os.path.normpath(os.path.join(os.path.dirname(os.path.abspath(__file__)), "..", "config-manager.py"))
PASS = 0
FAIL = 0


def ok(cond, label, extra=""):
    global PASS, FAIL
    if cond:
        PASS += 1
        print("  \033[32m✓\033[0m " + label)
    else:
        FAIL += 1
        print("  \033[31m✗\033[0m " + label + (" — " + extra if extra else ""))


def run(path, *args, runner=False):
    env = dict(os.environ, ACR_CLAW_ENGINES_FILE=path)
    env.pop("ACR_CLAW_RUNNER", None)
    if runner:
        env["ACR_CLAW_RUNNER"] = "1"  # runner'ın ajan oturumu (mac.sh claude'u bununla başlatır)
    p = subprocess.run([sys.executable, CM, "engines", *args], capture_output=True, text=True, env=env)
    return p.returncode, p.stdout, p.stderr


def ids(path):
    return [e["id"] for e in json.load(open(path))["engines"]]


print("=== config-manager.py engines testleri ===")
with tempfile.TemporaryDirectory() as d:
    f = os.path.join(d, "engines.json")

    rc, out, _ = run(f, "list")
    ok(rc == 0 and out.startswith("claude-1\tclaude\t~/.claude-runner"), "liste yoksa bugünkü tek kimlik gösterilir", out)
    ok(not os.path.exists(f), "list dosya oluşturmaz")

    rc, out, _ = run(f, "add", "claude-2", "~/.claude-runner-2")
    ok(rc == 0 and ids(f) == ["claude-1", "claude-2"], "ilk eklemede bugünkü kimlik ilk sırada korunur")
    ok(oct(os.stat(f).st_mode & 0o777) == "0o600", "dosya yalnız sahibine açık (600)")
    ok(json.load(open(f))["engines"][1] == {"id": "claude-2", "type": "claude", "config_dir": "~/.claude-runner-2"},
       "kayıt biçimi")

    rc, _, err = run(f, "add", "claude-2", "~/baska")
    ok(rc == 2 and "zaten" in err and ids(f) == ["claude-1", "claude-2"], "aynı ad ikinci kez eklenmez")
    rc, _, _ = run(f, "add", "kötü ad!", "~/x")
    ok(rc == 2 and ids(f) == ["claude-1", "claude-2"], "geçersiz ad reddedilir")
    rc, _, _ = run(f, "add", "x", "satır\nkırığı")
    ok(rc == 2, "satır kırığı içeren dizin reddedilir")

    rc, out, _ = run(f, "list")
    ok(out.splitlines() == ["claude-1\tclaude\t~/.claude-runner", "claude-2\tclaude\t~/.claude-runner-2"], "liste sırası", out)

    rc, _, _ = run(f, "remove", "claude-1")
    ok(rc == 0 and ids(f) == ["claude-2"], "çıkarma")
    rc, _, err = run(f, "remove", "yok")
    ok(rc == 2 and "yok" in err, "olmayan kimlik çıkarılamaz")
    rc, _, err = run(f, "bilinmeyen")
    ok(rc == 2 and "Kullanım" in err, "bilinmeyen alt komut kullanım yazar")

    # Runner'ın ajan oturumundan (ACR_CLAW_RUNNER=1) kimlik listesi değiştirilemez; liste okunabilir (Astra, 13.12.2026)
    before = open(f).read()
    rc, _, err = run(f, "add", "claude-9", "~/.claude-runner-9", runner=True)
    ok(rc != 0 and "ACR_CLAW_RUNNER=1" in err and open(f).read() == before, "runner oturumunda add reddedilir, dosya değişmez", err)
    rc, _, err = run(f, "remove", "claude-2", runner=True)
    ok(rc != 0 and open(f).read() == before, "runner oturumunda remove reddedilir, dosya değişmez", err)
    rc, out, _ = run(f, "list", runner=True)
    ok(rc == 0 and out.startswith("claude-2"), "runner oturumunda list serbest", out)

    # Ekran (tkinter) yüklenmeden çalışır: modül tkinter'ı engines yolunda içe aktarmaz
    env = dict(os.environ, ACR_CLAW_ENGINES_FILE=f, PYTHONPATH=d)
    open(os.path.join(d, "tkinter.py"), "w").write("raise ImportError('tkinter yüklenmemeli')\n")
    p = subprocess.run([sys.executable, CM, "engines", "list"], capture_output=True, text=True, env=env, cwd=d)
    ok(p.returncode == 0, "engines komutu tkinter olmadan çalışır", p.stderr[-200:])

print()
print("=== Sonuç: %d geçti, %d kaldı ===" % (PASS, FAIL))
sys.exit(1 if FAIL else 0)
