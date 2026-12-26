#!/usr/bin/env python3
"""
ACR-Claw — scripts/config-manager.py tek-kopya kilidi testleri.

Hata (24.09.2026, Aydın'ın makinesinde yaşandı): masaüstündeki AcrClaw'a
tıklanınca pencere açılmıyordu. Kilit dosyasında kalan PID işletim sistemi
tarafından başka bir programa (Terminal) verilmişti; eski kontrol yalnız
"PID yaşıyor mu" diye baktığı için uygulama "zaten açığım" sanıp çıkıyordu.

Kapsam:
  1) Kilit PID'i başka bir programa ait ve yaşıyor → bayat sayılır, açılır.
  2) Kilit PID'i ölü → bayat sayılır, açılır.
  3) Kilit PID'i gerçekten config-manager → ikinci kopya AÇILMAZ (sys.exit 0).
  4) Kilit dosyası bozuk (sayı değil) → bayat sayılır, açılır.
  5) Kilit yok → açılır, kendi PID'ini yazar.

Gerçek kilit dosyasına ve osascript'e DOKUNULMAZ: modülün LOCK_FILE'ı geçici
dosyaya çevrilir, subprocess.run yalnız osascript çağrısında sahtelenir.

Kullanım:  python3 scripts/tests/test-config-manager-lock.py
Çıkış kodu: 0 = hepsi yeşil, 1 = en az bir test kırmızı
"""
import importlib.util
import os
import subprocess
import sys
import tempfile

HERE = os.path.dirname(os.path.abspath(__file__))
CM_PATH = os.path.normpath(os.path.join(HERE, "..", "config-manager.py"))

GREEN, RED, RESET = "\033[32m", "\033[31m", "\033[0m"
PASS = 0
FAIL = 0


def check(label, cond, detail=""):
    global PASS, FAIL
    if cond:
        PASS += 1
        print(f"{GREEN}✓{RESET} {label}")
    else:
        FAIL += 1
        print(f"{RED}✗ {label}{RESET} {detail}")


def load_module():
    spec = importlib.util.spec_from_file_location("config_manager", CM_PATH)
    mod = importlib.util.module_from_spec(spec)
    spec.loader.exec_module(mod)
    return mod


cm = load_module()
tmpdir = tempfile.mkdtemp(prefix="acr-cm-lock-")
cm.LOCK_FILE = os.path.join(tmpdir, ".config-manager.lock")

_real_run = subprocess.run
osascript_calls = []


def fake_run(cmd, *a, **kw):
    if cmd and cmd[0] == "osascript":
        osascript_calls.append(cmd)
        return subprocess.CompletedProcess(cmd, 0, "", "")
    return _real_run(cmd, *a, **kw)


subprocess.run = fake_run


def write_lock(content):
    with open(cm.LOCK_FILE, "w") as f:
        f.write(content)


def read_lock():
    with open(cm.LOCK_FILE) as f:
        return f.read().strip()


def run_check():
    """check_single_instance'ı çağır → 'exit' ya da 'opened'."""
    try:
        cm.check_single_instance()
        return "opened"
    except SystemExit:
        return "exit"


# 1) Yaşayan ama başka programa ait PID (Terminal vakasının benzeri)
other = subprocess.Popen(["sleep", "30"])
try:
    write_lock(str(other.pid))
    check("yabancı süreç PID'i: _pid_is_config_manager False",
          cm._pid_is_config_manager(other.pid) is False)
    res = run_check()
    check("yabancı süreç PID'i: uygulama AÇILIR", res == "opened", f"sonuç={res}")
    check("yabancı süreç PID'i: kilit bizim PID'imizle yazılır",
          read_lock() == str(os.getpid()), f"kilit={read_lock()}")
finally:
    other.kill()
    other.wait()

# 2) Ölü PID
dead = subprocess.Popen(["true"])
dead.wait()
write_lock(str(dead.pid))
check("ölü PID: _pid_is_config_manager False", cm._pid_is_config_manager(dead.pid) is False)
res = run_check()
check("ölü PID: uygulama AÇILIR", res == "opened", f"sonuç={res}")

# 3) Gerçekten config-manager olan süreç (argv'sinde 'config-manager' geçer)
real = subprocess.Popen([sys.executable, "-c", "import time; time.sleep(30)",
                         "config-manager.py"])
try:
    osascript_calls.clear()
    write_lock(str(real.pid))
    check("config-manager PID'i: _pid_is_config_manager True",
          cm._pid_is_config_manager(real.pid) is True)
    res = run_check()
    check("config-manager PID'i: ikinci kopya AÇILMAZ", res == "exit", f"sonuç={res}")
    check("config-manager PID'i: kilit DEĞİŞMEZ", read_lock() == str(real.pid),
          f"kilit={read_lock()}")
    if sys.platform == "darwin":
        check("config-manager PID'i: mevcut pencere öne getirilir (osascript)",
              len(osascript_calls) == 1, f"çağrı={len(osascript_calls)}")
finally:
    real.kill()
    real.wait()

# 4) Bozuk kilit içeriği
write_lock("bozuk")
res = run_check()
check("bozuk kilit: uygulama AÇILIR", res == "opened", f"sonuç={res}")

# 5) Kilit yok
os.remove(cm.LOCK_FILE)
res = run_check()
check("kilit yok: uygulama AÇILIR", res == "opened", f"sonuç={res}")
check("kilit yok: kilit yazılır", read_lock() == str(os.getpid()))

subprocess.run = _real_run
os.remove(cm.LOCK_FILE)
os.rmdir(tmpdir)

print(f"\n{PASS} geçti, {FAIL} kaldı")
sys.exit(1 if FAIL else 0)
