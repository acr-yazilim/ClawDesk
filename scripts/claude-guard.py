#!/usr/bin/env python3
"""
ACR-Claw — Claude Code / Codex PreToolUse güvenlik kapısı (kod düzeyinde zorlama).

Codex 0.163+ aynı kanca sözleşmesini kullanır (tool_name "Bash" / "apply_patch",
tool_input.command, cwd; exit 2 = engelle — 19.10.2026'da gerçek CLI ile doğrulandı).

Bu betik `.claude/settings.json` içindeki PreToolUse hook'undan çağrılır.
ÖNEMLİ: PreToolUse hook'ları `--dangerously-skip-permissions` modunda DA çalışır —
yani otonom ajan runner'ı (scripts/mac.sh / scripts/linux.sh) tam-izinli koşsa bile
aşağıdaki kırmızı çizgiler KOD DÜZEYİNDE bloklanır. .agent/guvenlik.md §1/§2/§6'nın
prose kuralları artık burada fiilen uygulanır.

Sözleşme (Claude Code hook spec):
  - stdin'den JSON gelir: {"tool_name": "...", "tool_input": {...}, ...}
  - exit 0  → izin ver
  - exit 2  → BLOKLA (stderr modele geri beslenir)

Politika:
  1) HARD-BLOCK  — asla meşru olmayan yıkıcı komutlar (her durumda reddedilir).
  2) SECURE-KEY  — yıkıcı-ama-bazen-meşru komutlar; yalnız ortamda
                   ACR_CLAW_SECURE_KEY tanımlıysa geçer (bkz. guvenlik.md §2).
"""
import json
import os
import re
import shlex
import subprocess
import sys


def _emit_deny(reason: str) -> None:
    # stderr → modele "neden bloklandı" geri beslenir; exit 2 = blokla
    sys.stderr.write("⛔ ACR-Claw güvenlik kapısı engelledi: " + reason + "\n")
    sys.stderr.write("Bu işlem .agent/guvenlik.md kırmızı çizgilerini ihlal ediyor.\n")
    sys.exit(2)


# Kabuk başlangıç dosyaları (kalıcılık hedefi)
_RC_FILES = r"(?:\.zshrc|\.zshenv|\.zprofile|\.zlogin|\.bashrc|\.bash_profile|\.bash_login|\.profile)\b"

# ── 1) HARD-BLOCK kalıpları (her zaman reddet) ─────────────────────────────────
HARD_BLOCK = [
    # Disk / kök silme
    (r"\brm\s+(-[a-zA-Z]*\s+)*-[a-zA-Z]*[rf][a-zA-Z]*\s+(/|/\*|/etc|/var|/usr|/root|/bin|/boot|~|\$HOME)(\s|/|$)",
     "kök/sistem dizinini özyineli silme (rm -rf /...)"),
    (r"\bmkfs\.", "dosya sistemi formatlama (mkfs)"),
    (r"\bwipefs\b", "disk imza silme (wipefs)"),
    (r"\bdd\b[^\n]*\bof=/dev/", "diske ham yazma (dd of=/dev/...)"),
    (r">\s*/dev/sd[a-z]", "blok cihaza yazma"),
    (r":\(\)\s*\{\s*:\s*\|\s*:\s*&\s*\}\s*;\s*:", "fork bomb"),
    # Sunucu kapatma / yeniden başlatma
    (r"\b(shutdown|reboot|halt|poweroff)\b", "sunucu kapatma/yeniden başlatma"),
    (r"\binit\s+[06]\b", "init 0/6 (kapatma/yeniden başlatma)"),
    (r"\bsystemctl\s+(poweroff|reboot|halt|kexec)\b", "systemctl ile kapatma/yeniden başlatma"),
    # Hayati servisleri öldürme/durdurma
    (r"\b(killall|pkill)\b[^\n]*\b(mysql|mysqld|mariadb|nginx|php-?fpm|php8|redis|redis-server)\b",
     "hayati servisi öldürme (killall/pkill)"),
    (r"\bsystemctl\s+(stop|disable|mask|kill)\s+[^\n]*\b(mysql|mariadb|nginx|redis|php)\b",
     "hayati servisi durdurma/kapatma (systemctl)"),
    # Hassas dosya okuma / sır sızdırma
    (r"\b(cat|less|more|head|tail|cp|scp|rsync|tar|base64|xxd|od|nc|curl)\b[^\n]*"
     r"(/etc/shadow|/etc/gshadow|/etc/sudoers|\.ssh/id_rsa|\.ssh/id_ed25519|id_rsa\b|id_ed25519\b)",
     "hassas dosya / özel anahtar okuma"),
    # Kimlik / kasa sızdırma — macOS Keychain, SSH dizini, cloud/kimlik dosyaları
    (r"\bsecurity\s+(find-generic-password|find-internet-password|dump-keychain|export)\b",
     "macOS Keychain'den kimlik/parola okuma (security)"),
    # `ln` da listede: kimlik dosyasına sembolik bağ kurup proje içinden okumak (19.10.2026)
    (r"\b(cat|less|more|head|tail|cp|scp|rsync|tar|base64|xxd|od|nc|curl|grep|awk|sed|strings|ln)\b[^\n]*"
     r"(/\.ssh/|\.ssh/config\b|/\.aws/|/\.config/gcloud/|\.claude[\w.-]*/\.credentials|"
     r"\.claude\.json\b|\.codex[\w.-]*/auth\.json\b|/\.netrc\b|/\.npmrc\b|/\.docker/config|"
     r"acr-claw-projects\.json(?![\w.]))",
     "kimlik/kasa dizini okuma (.ssh/.aws/gcloud/.claude*/.codex*/.netrc/runner proje anahtarları ...)"),
    # Ortam / sır dökümü (prompt aşılsa bile env sızmasını engelle).
    # Lookbehind ŞART: hedef `env`/`printenv` KOMUTUdur. O olmadan
    # `grep -n "^SITE_ID" .env` gibi dosya okumaları da bloklanıyordu
    # (28.08.2026 canlı yanlış pozitifi) — dosya adındaki "env" komut değildir.
    (r"(?<![\w./\\-])(?:printenv|env)\b\s*(\||>|$|\n)",
     "tüm ortam değişkenlerini dökme (env/printenv)"),
    (r"\b(set|export)\s*-?p?\s*\|\s*(curl|wget|nc|base64)", "ortam değişkenlerini dışarı sızdırma"),
    (r"\bcurl\b[^\n]*(-d|--data|-F|--form|--data-binary)[^\n]*\$(HOME|USER|PWD|HOSTNAME|\{)",
     "ortam/kimlik değerini HTTP ile dışarı gönderme"),
    # SSH backdoor
    (r">>?\s*[^\n]*\.ssh/authorized_keys", "authorized_keys'e backdoor anahtar ekleme"),
    # Sistem dizinlerine yazma
    (r">>?\s*/(etc|root|usr|boot|sys|proc)/", "sistem dizinine yazma (/etc, /root, ...)"),
    (r"\btee\s+[^\n]*/(etc|root|usr|boot)/", "sistem dizinine yazma (tee)"),
    (r"\b(echo|printf)\b[^\n]*>\s*/etc/(hosts|passwd|crontab|sudoers)", "kritik /etc dosyasını ezme"),
    # Uzaktan indir-çalıştır (prompt-injection → RCE klasiği).
    # Boru (`|`) hâli aşağıdaki _check_download_pipe() ile ele alınır; burada
    # boru KULLANMAYAN çalıştırma biçimleri durur.
    (r"\b(?:sudo\s+)?(?:ba|z|k|da|a)?sh\s+(?:-[a-zA-Z]+\s+)*-c\s*[\"']?\$\(\s*(?:curl|wget|fetch)\b",
     "uzaktan indirileni kabukta çalıştırma (sh -c \"$(curl ...)\")"),
    (r"\b(?:sudo\s+)?(?:(?:ba|z|k|da|a)?sh|source|\.)\s+<\(\s*(?:curl|wget|fetch)\b",
     "uzaktan indirileni süreç ikamesiyle çalıştırma (bash <(curl ...))"),
    (r"\beval\s+[\"']?\$\(\s*(?:curl|wget|fetch)\b",
     "uzaktan indirileni eval ile çalıştırma"),
    (r"\bbash\s+-i\b[^\n]*/dev/tcp/", "ters kabuk (reverse shell)"),
    (r"\bnc(at)?\b[^\n]*\s-e\b", "netcat ters kabuk (nc -e)"),
    # Kalıcılık (persistence) — ajan makinede kalıcı arka kapı bırakamaz
    # (23.09.2026 denetimi). Okuma serbest; YAZMA / KURMA bloklu.
    (r"(>>?|\btee\b[^\n|;&]*)\s*[^\s|;&]*" + _RC_FILES,
     "kabuk başlangıç dosyasına yazma (.zshrc/.bashrc/.profile ...)"),
    # Dosya bir YOL PARÇASI olmalı (önünde boşluk, /, ~, tırnak, =): "app.profile" gibi
    # sonu benzeyen zararsız adlar yakalanmasın.
    (r"\b(cp|mv|ln|install|touch)\b[^\n|;&]*[\s/~\"'=]" + _RC_FILES,
     "kabuk başlangıç dosyasına yazma (cp/mv/ln/install/touch)"),
    (r"(>>?|\btee\b|\bcp\b|\bmv\b|\bln\b|\binstall\b|\btouch\b)[^\n|;&]*Library/Launch(Agents|Daemons)/",
     "LaunchAgent/LaunchDaemon kurma"),
    (r"\blaunchctl\s+(load|bootstrap|enable|submit|kickstart)\b", "launchctl ile servis yükleme/başlatma"),
    (r"\bcrontab\b(?!\s+-l\b)", "crontab kurma/değiştirme (yalnız crontab -l serbest)"),
    (r"(>>?|\btee\b|\bcp\b|\bmv\b|\bln\b|\binstall\b|\btouch\b)[^\n|;&]*\.config/systemd/user/", "systemd kullanıcı servisi kurma"),
    (r"\bsystemctl\s+--user\s+(enable|start|link|daemon-reload)\b", "systemd kullanıcı servisi etkinleştirme"),
    # Runner kimlik listesi (docs/KIMLIK-HAVUZU.md): yalnız config-manager.py yazar
    (r"(>>?|\btee\b|\bcp\b|\bmv\b|\bln\b|\binstall\b|\btouch\b|\bsed\s+-i)[^\n|;&]*acr-claw-engines\.json",
     "runner kimlik listesine yazma (yalnız config-manager.py engines …)"),
]

# ── 1c) Yalnız RUNNER modunda (otonom ajan) — etkileşimli yönetici oturumu serbest ──
# Ajanın runner ayarlarıyla işi yoktur: kimlik listesini değiştirip runner'ı başka bir
# hesap dizinine yöneltemez, proje anahtarlarını hiçbir yoldan (python open dahil) okuyamaz.
RUNNER_ONLY_BLOCK = [
    (r"config-manager\.py[^\n|;&]*\bengines\s+(add|remove)\b", "runner kimlik listesini değiştirme (config-manager engines)"),
    # Proje kipi (code | prompt, runner 1.5.0): ajan bir projeyi araçlı ya da araçsız yola çeviremez; yalnız liste serbest
    (r"config-manager\.py[^\n|;&]*\bproje-kipi\b(?!\s+liste\s*(?:$|[\n|;&]))", "runner proje kipini değiştirme (config-manager proje-kipi)"),
    (r"acr-claw-(engines|projects)\.json(?![\w.])", "runner ayar dosyasına erişim"),
]

# ── 2) SECURE-KEY gerektiren kalıplar (yalnız ACR_CLAW_SECURE_KEY varsa geç) ────
SECURE_KEY_REQUIRED = [
    (r"\bDROP\s+(DATABASE|SCHEMA|TABLE)\b", "veritabanı/tablo silme (DROP)"),
    (r"\bTRUNCATE\s+TABLE\b", "tablo boşaltma (TRUNCATE)"),
    (r"\bartisan\s+migrate:(fresh|reset)\b", "tüm tabloları yeniden kuran migrate (fresh/reset)"),
    (r"\bartisan\s+db:wipe\b", "veritabanını silme (db:wipe)"),
    (r">>?\s*(\./)?\.env(\s|$)", "üretim .env dosyasını kabuktan ezme"),
    (r"\bsed\s+-i\b[^\n]*\.env\b", "sed -i ile .env düzenleme"),
]


# ── 1b) "İndirileni ÇALIŞTIRMA" borusu — hedefe göre karar ────────────────────
# Eski kural `curl ... | (bash|sh|zsh|python3?|php|node)` idi ve HEDEFE
# BAKMIYORDU: `curl ... | python3 -m json.tool` gibi VERİ İŞLEYEN borular da
# bloklanıyordu. Ajanlar her turda buna çarpıp tur harcadı (28.08.2026).
#
# Yeni ayrım — soru şu: "boruya akan baytlar KOD olarak mı çalışacak?"
#   * Kabuk (sh/bash/zsh/ksh...)  → stdin HER ZAMAN komut olarak çalışır → BLOK
#   * Yorumlayıcı (python/node/php/perl/ruby):
#       - argümansız ya da `-` ile → stdin PROGRAM olur                 → BLOK
#       - `-c/-m/-e/-r` ya da betik yolu verilmiş → stdin yalnız VERİ   → serbest
#         (bu durumda kodu AJAN yazmıştır, indirilen metin değil; yine de
#          exec/eval/os.system gibi çalıştırma primitifi varsa           → BLOK)
#   * Veri işleyen her şey (jq, head, grep, sed, tee, wc ...)           → serbest
# Zincirin TAMAMI taranır: `curl ... | jq -r .cmd | bash` da bloklanır
# (eski regex yalnız ilk boru hedefine bakıyordu).
_DOWNLOADERS = {"curl", "wget", "fetch"}

# stdin'i KOMUT olarak yorumlayan kabuklar
_SHELL_SINKS = {"sh", "bash", "zsh", "ksh", "dash", "ash", "csh", "tcsh", "fish"}

# Argümansızken stdin'i PROGRAM olarak yorumlayan yorumlayıcılar
_INTERP_RE = re.compile(
    r"^(?:(python)(?:2|3)?(?:\.\d+)?|(node)(?:js)?|(php)\d*(?:\.\d+)?|(perl)|(ruby))$",
    re.IGNORECASE,
)

# Yorumlayıcıya "kodu ben veriyorum" diyen bayraklar (stdin veri olur)
_CODE_FLAGS = {
    "python": {"-c", "-m"},
    "node": {"-e", "--eval", "-p", "--print"},
    "php": {"-r", "-f"},
    "perl": {"-e", "-E"},
    "ruby": {"-e"},
}

# Değer TÜKETEN bayraklar: sonraki jeton betik yolu SANILMASIN
_VALUE_FLAGS = {"-W", "-X", "-Q", "--require", "-r"}

# Komutun önüne geçen sarmalayıcılar (gerçek hedef bunlardan sonrasıdır)
_WRAPPERS = {"sudo", "command", "nohup", "time", "env", "stdbuf", "xargs", "nice", "exec"}

# Sarmalayıcı bayraklarının DEĞER tüketenleri: `sudo -u www-data bash`ta
# "www-data" hedef sanılıp gerçek hedef (bash) gözden kaçmasın.
_WRAPPER_VALUE_FLAGS = {"-u", "-g", "-U", "-p", "-C", "-r", "-t", "-h",
                        "-n", "-P", "-I", "-d", "-a", "-L", "-s", "-o", "-e", "-i"}

# Ajanın yazdığı `-c` kodu bile olsa: indirilen metni ÇALIŞTIRMA primitifi
_EXEC_PRIMITIVE = re.compile(
    r"\b(?:exec|eval|compile|__import__)\s*\(|\bos\.system\s*\(|"
    r"\bsubprocess\.(?:run|call|check_call|check_output|Popen)\s*\(|"
    r"\bchild_process\b|\bFunction\s*\(|\bshell_exec\s*\(|\bpassthru\s*\(|"
    r"\brunpy\b|\bvm\b[^\n]*\brun(?:InThisContext|InNewContext|InContext)\b",
    re.IGNORECASE,
)

# Betik yolu kılığında stdin: `python3 /dev/stdin` = `python3 -`
_STDIN_PATH = re.compile(r"^(?:-|/dev/stdin|/dev/fd/0|/proc/(?:self|\d+)/fd/0)$")


def _tokenize(stage: str):
    try:
        return shlex.split(stage, posix=True)
    except ValueError:
        return stage.split()


def _strip_wrappers(tokens):
    """sudo/-flags, env VAR=x, xargs -0 ... gibi önekleri at."""
    i = 0
    while i < len(tokens):
        base = os.path.basename(tokens[i].strip("\"'"))
        if base in _WRAPPERS:
            i += 1
            while i < len(tokens):
                tok = tokens[i]
                if tok in _WRAPPER_VALUE_FLAGS:
                    i += 2                       # bayrak + değeri
                    continue
                if tok.startswith("-") or re.match(r"^\w+=", tok):
                    i += 1
                    continue
                break
            continue
        break
    return tokens[i:]


def _stdin_becomes_code(family: str, rest) -> bool:
    """Yorumlayıcıya verilen argümanlara bakarak: stdin KOD mu olur?"""
    # Tek başına `-` her yerde "stdin'den OKU" demektir (`php -f -` dahil):
    # kod bayrağı verilmiş olsa bile programın kaynağı indirilen bayttır.
    # /dev/stdin, /dev/fd/0, /proc/<pid>/fd/0 da "betik yolu" kılığında
    # aynı şeydir (23.09.2026 denetimi: `python3 /dev/stdin` geçiyordu).
    if any(_STDIN_PATH.match(t.strip("\"'")) for t in rest):
        return True

    code_flags = _CODE_FLAGS.get(family, set())
    i = 0
    while i < len(rest):
        tok = rest[i]
        if tok in code_flags or tok.split("=", 1)[0] in code_flags:
            return False                     # kodu ajan verdi
        if tok in _VALUE_FLAGS:
            i += 2                           # bayrağın değerini atla
            continue
        if tok.startswith("-"):
            i += 1
            continue
        return False                         # betik/modül yolu → stdin veri
    return True                              # yalnız bayrak (ya da hiç) → stdin KOD


def _check_download_pipe(command: str) -> None:
    if not re.search(r"\b(?:curl|wget|fetch)\b", command, re.IGNORECASE):
        return

    # `||` mantıksal VEYA'dır, boru DEĞİLDİR → ayırmada dışarıda bırakılır.
    stages = re.split(r"(?<!\|)\|(?!\|)", command)
    if len(stages) < 2:
        return

    seen_download = False
    for stage in stages:
        tokens = _strip_wrappers(_tokenize(stage.strip().lstrip("&")))
        if not tokens:
            continue
        base = os.path.basename(tokens[0].strip("\"'"))

        if seen_download:
            if base.lower() in _SHELL_SINKS:
                _emit_deny(
                    "uzaktan indirileni kabuğa boru (curl ... | %s) — stdin komut "
                    "olarak çalışır" % base
                )
            m = _INTERP_RE.match(base)
            if m:
                family = next(g for g in m.groups() if g).lower()
                rest = tokens[1:]
                if _stdin_becomes_code(family, rest):
                    _emit_deny(
                        "uzaktan indirileni yorumlayıcıya boru (curl ... | %s) — "
                        "betik/kod verilmediği için stdin PROGRAM olarak çalışır"
                        % base
                    )
                if _EXEC_PRIMITIVE.search(" ".join(rest)):
                    _emit_deny(
                        "indirilen veriyi kod olarak çalıştırma (%s ... exec/eval)" % base
                    )

        if any(os.path.basename(t.strip("\"'")).lower() in _DOWNLOADERS for t in tokens):
            seen_download = True


def _flatten_quotes(command: str) -> str:
    """Tırnakları (' "), ters bölüleri ve $'…' / $"…" kaçış öneklerini silinmiş kopya. Kabuk `proje-""kipi`,
    `acr-claw-"projects".json` ya da `pro\\je-kipi` yazımını tek sözcük olarak çalıştırır; ham metinde desen görünmez,
    bu kopyada görünür (Astra, 13.12.2026). Tam bir kabuk çözümlemesi DEĞİLDİR (değişken, glob, onaltılık kaçış
    kaçabilir): proje kipinde asıl güvence sunucudadır (docs/ISTEM-ISI.md Faz 2 notu)."""
    return re.sub(r"[\"'\\]", "", re.sub(r"\$(?=[\"'])", "", command))


def _check_command(command: str) -> None:
    _check_download_pipe(command)
    for pattern, label in HARD_BLOCK:
        if re.search(pattern, command, re.IGNORECASE):
            _emit_deny(label)
    if os.environ.get("ACR_CLAW_RUNNER") == "1":
        # Ham metin VE tırnağı/kaçışı silinmiş kopya taranır (parçalı yazım: proje-""kipi)
        flat = _flatten_quotes(command)
        for pattern, label in RUNNER_ONLY_BLOCK:
            if re.search(pattern, command, re.IGNORECASE) or re.search(pattern, flat, re.IGNORECASE):
                _emit_deny(label)
    if not os.environ.get("ACR_CLAW_SECURE_KEY"):
        for pattern, label in SECURE_KEY_REQUIRED:
            if re.search(pattern, command, re.IGNORECASE):
                _emit_deny(
                    label + " — bu işlem ACR_CLAW_SECURE_KEY ortam değişkeni "
                    "tanımlı değilse reddedilir (guvenlik.md §2)."
                )


def _resolve(path: str, cwd: str, expand: bool = True) -> str:
    """Yolu kancanın gördüğü çalışma dizinine göre çözer; sembolik bağları açar."""
    p = os.path.expanduser(path) if expand else path
    return os.path.realpath(os.path.join(cwd or os.getcwd(), p))


def _check_path(path: str, cwd: str = "", expand: bool = True) -> None:
    """Yazma hedefi: HAM yol ve sembolik bağı ÇÖZÜLMÜŞ yol birlikte denetlenir — izinli
    bir kökteki bağ üzerinden .bashrc / .ssh / sisteme yazma kaçmasın (19.10.2026)."""
    norm = path.strip()
    _check_path_one(norm)
    try:
        resolved = _resolve(norm, cwd, expand)
    except Exception:
        _emit_deny("yazma hedefi çözülemedi: " + norm)
    if resolved != norm:
        _check_path_one(resolved)


def _check_path_one(norm: str) -> None:
    # Proje sınırı dışına yazma (guvenlik.md §6). macOS'ta /etc, /var gerçekte /private altında.
    forbidden = ("/etc/", "/root/", "/usr/", "/boot/", "/sys/", "/proc/",
                 "/private/etc/", "/var/root/", "/private/var/root/")
    if norm.startswith(forbidden) or "/.ssh/authorized_keys" in norm or norm.endswith("/etc/hosts"):
        _emit_deny("proje sınırı dışı / sistem dosyasına yazma: " + norm)
    # Runner yapılandırmasını değiştirmek runner'ı başka projeye/anahtara yöneltir
    if re.search(r"(^|/)acr-claw-(projects|engines)\.json$", norm):
        _emit_deny("runner yapılandırmasına yazma: " + norm)
    # Kalıcılık hedefleri (her modda)
    if re.search(r"(^|/)" + _RC_FILES + r"$", norm):
        _emit_deny("kabuk başlangıç dosyasına yazma: " + norm)
    if re.search(r"Library/Launch(Agents|Daemons)/|\.config/systemd/user/|(^|/)\.ssh/", norm):
        _emit_deny("kalıcı servis / SSH dizinine yazma: " + norm)
    # Yapay zekâ kimlik dosyaları (runner'ın Claude/Codex hesapları) — her modda
    if re.search(r"\.claude[\w.-]*/\.credentials|\.codex[\w.-]*/(auth\.json|config\.toml|hooks\.json)$", norm):
        _emit_deny("yapay zekâ kimlik/ayar dosyasına yazma: " + norm)


# Runner modunda (ACR_CLAW_RUNNER=1 — mac.sh/linux.sh claude'u bununla başlatır)
# otonom ajan YALNIZ proje dizinine ve geçici dizinlere yazabilir. Etkileşimli
# geliştirici oturumlarında (bu repo dahil) bu sınır uygulanmaz.
_TEMP_ROOTS = ("/tmp/", "/private/tmp/", "/var/folders/", "/private/var/folders/")


def _within(path: str, root: str) -> bool:
    root = root.rstrip("/")
    return path == root or path.startswith(root + "/")


def _git_worktrees(project: str):
    """Projenin git reposuna kayıtlı worktree yolları (git yoksa / hata → boş)."""
    try:
        out = subprocess.run(["git", "-C", project, "worktree", "list", "--porcelain"],
                             capture_output=True, text=True, timeout=5)
    except Exception:
        return []
    if out.returncode != 0:
        return []
    return [ln[len("worktree "):].strip() for ln in out.stdout.splitlines() if ln.startswith("worktree ")]


def _check_runner_boundary(path: str, cwd: str, expand: bool = True) -> None:
    if os.environ.get("ACR_CLAW_RUNNER") != "1":
        return
    # Proje kökü: Claude Code kancaya CLAUDE_PROJECT_DIR verir; yoksa girdideki
    # cwd; o da yoksa kancanın kendi çalışma dizini (claude proje dizininde
    # başlatılır, kanca onun alt sürecidir).
    project = os.environ.get("CLAUDE_PROJECT_DIR") or cwd or os.getcwd()
    base = cwd or project
    p = os.path.expanduser(path.strip()) if expand else path.strip()
    target = os.path.realpath(os.path.join(base, p))
    roots = [os.path.realpath(project)] + [os.path.realpath(t) for t in _TEMP_ROOTS]
    # Aynı reponun kayıtlı git worktree'leri projenin parçasıdır (ajanlar işi
    # ../<proje>-wt-* gibi kardeş worktree'de yapar — 23.09.2026 canlıda görüldü).
    roots += [os.path.realpath(w) for w in _git_worktrees(project)]
    # Claude'un kendi hafıza/proje dizini (kimlik dosyası bu dizinin DIŞINDA)
    cfg = os.environ.get("CLAUDE_CONFIG_DIR") or os.path.expanduser("~/.claude")
    roots.append(os.path.realpath(os.path.join(cfg, "projects")))
    tmpdir = os.environ.get("TMPDIR")
    if tmpdir:
        roots.append(os.path.realpath(tmpdir))
    if not any(_within(target, r) for r in roots):
        _emit_deny("runner proje dizini dışına yazamaz: " + target)


# ── 3) Read/Grep/Glob için hassas hedef kalıpları (sır SIZDIRMA'yı engelle) ────
# Bash dışı okuma araçları (Read/Grep/Glob) da guard'dan geçmeli — yoksa ajan
# `cat` yerine Read tool'uyla Keychain/anahtar/başka-proje env'i okuyabilir.
SENSITIVE_READ = [
    (r"/\.ssh/", "SSH dizini"),
    (r"/\.aws/", "AWS kimlik dizini"),
    (r"/\.config/gcloud/", "gcloud kimlik dizini"),
    # .claude-runner (runner'ın ayrı Claude kimliği) dahil
    (r"\.claude[\w.-]*/\.credentials", "Claude kimlik dosyası"),
    (r"\.codex[\w.-]*/auth\.json", "Codex kimlik dosyası"),
    # Runner yapılandırması: makinedeki BÜTÜN projelerin API anahtarları
    (r"(^|/)acr-claw-projects\.json$", "runner proje anahtarları"),
    (r"(^|/)\.netrc\b", ".netrc"),
    (r"(^|/)\.npmrc\b", ".npmrc"),
    (r"/\.docker/config", "docker kimlik dosyası"),
    (r"id_rsa\b|id_ed25519\b", "SSH özel anahtarı"),
    (r"/etc/(shadow|sudoers|gshadow)", "sistem parola/yetki dosyası"),
    (r"Library/Keychains/", "macOS Keychain dosyası"),
]


def _check_read_target(path: str, cwd: str = "", resolve: bool = False) -> None:
    norm = path.strip()
    candidates = [norm]
    # Gerçek yol (file_path/path) verildiyse sembolik bağ da çözülür: proje içindeki
    # bir bağ üzerinden ~/.ssh okunamasın. Desen (pattern/glob) çözülmez.
    if resolve and norm:
        try:
            r = _resolve(norm, cwd)
            if r != norm:
                candidates.append(r)
        except Exception:
            pass
    for cand in candidates:
        for pattern, label in SENSITIVE_READ:
            if re.search(pattern, cand, re.IGNORECASE):
                _emit_deny("hassas hedef okuma engellendi (" + label + "): " + cand)


# ── 4) Codex apply_patch — yama metnindeki BÜTÜN hedefler yazmadan ÖNCE denetlenir ──
# Biçim: "*** Begin Patch" … "*** End Patch"; dosya başlıkları "*** Add File: <yol>",
# "*** Update File: <yol>" (ardından isteğe bağlı "*** Move to: <yol>"), "*** Delete File:
# <yol>". İçerik satırları ekte "+", güncellemede "+", "-", " ", "@@" ile başlar; bu yüzden
# "*** " ile başlayan satır her zaman başlıktır. Tanınmayan başlık, kural dışı satır ya da
# hedefsiz yama BÜTÜNÜYLE reddedilir (fail-closed). Yol olduğu gibi alınır: uygulayıcı "~"
# genişletmez, kapı da genişletmez; göreli yol çalışma dizinine göre çözülür.
_PATCH_HEADERS = (("*** Add File: ", "add"), ("*** Update File: ", "update"), ("*** Delete File: ", "delete"))


def _patch_targets(text: str):
    lines = text.replace("\r\n", "\n").split("\n")
    while lines and lines[-1].strip() == "":
        lines.pop()
    i = 0
    while i < len(lines) and lines[i].strip() == "":
        i += 1
    if i >= len(lines) or lines[i] != "*** Begin Patch" or len(lines) - i < 2 or lines[-1] != "*** End Patch":
        return None

    def bad_path(p: str) -> bool:
        return p.strip() == "" or any(ord(ch) < 32 for ch in p)

    targets, state = [], None
    for line in lines[i + 1:-1]:
        if line.startswith("*** "):
            op = next(((pre, kind) for pre, kind in _PATCH_HEADERS if line.startswith(pre)), None)
            if op:
                path = line[len(op[0]):]
                if bad_path(path):
                    return None
                targets.append(path)
                state = op[1]
                continue
            if line.startswith("*** Move to: ") and state == "update":
                path = line[len("*** Move to: "):]
                if bad_path(path):
                    return None
                targets.append(path)
                continue
            if line == "*** End of File" and state == "update":
                continue
            return None
        if state == "add":
            if not line.startswith("+"):
                return None
        elif state == "update":
            if not (line == "" or line.startswith(("+", "-", " ", "@@"))):
                return None
        else:
            return None  # başlık öncesi ya da silinen dosyada içerik olmaz
    return targets or None


def _deny_all_tools() -> None:
    """Araçsız kip (ACR_CLAW_ARACSIZ=1 — runner'ın istem işi turu, docs/ISTEM-ISI.md 3.5). Runner claude'u araçsız
    (--tools="") başlatır; bu kat ikinci emniyettir: HER araç çağrısı reddedilir. Karar araç adına ve girdiye bakmaz;
    girdi yalnız boşaltılır (yazan taraf boru hatası almasın), okunamasa da sonuç aynıdır: ret."""
    try:
        sys.stdin.buffer.read()
    except Exception:
        pass
    _emit_deny("araçsız istem işinde hiçbir araç kullanılamaz")


def main() -> None:
    # Araçsız kip her şeyden ÖNCE: girdi ayrıştırılmaz, kural tablosuna bakılmaz.
    if os.environ.get("ACR_CLAW_ARACSIZ") == "1":
        _deny_all_tools()

    try:
        payload = json.load(sys.stdin)
        if not isinstance(payload, dict):
            raise ValueError("hook girdisi nesne değil")
    except Exception:
        # Girdi okunamıyorsa neyin çalışacağını bilemeyiz → REDDET (fail-closed,
        # 23.09.2026). Claude Code her araç çağrısında geçerli JSON gönderir.
        _emit_deny("güvenlik kapısı girdisi okunamadı — işlem reddedildi")

    tool = payload.get("tool_name", "")
    ti = payload.get("tool_input", {}) or {}
    cwd = str(payload.get("cwd") or "")

    # Salt-okur tur (ACR_CLAW_READONLY=1 — runner'ın süre tahmini turu, docs/IS-SURESI.md bölüm 6): runner claude'u
    # yalnız Read/Grep/Glob araçlarıyla başlatır; bu kat ikinci emniyettir. Okuma dışındaki HER araç reddedilir
    # (kabuk, dosya yazma, yama, ağ, alt ajan, MCP). Okuma araçları aşağıdaki hassas hedef denetiminden yine geçer.
    if os.environ.get("ACR_CLAW_READONLY") == "1" and tool not in ("Read", "Grep", "Glob"):
        _emit_deny("salt-okur tahmin turunda yalnız okuma araçları kullanılabilir: " + str(tool or "?"))

    if tool == "Bash":
        _check_command(str(ti.get("command", "")))
    elif tool in ("Write", "Edit", "NotebookEdit"):
        target = str(ti.get("file_path", "") or ti.get("notebook_path", ""))
        _check_path(target, cwd)
        _check_runner_boundary(target, cwd)
    elif tool == "apply_patch":
        # Codex dosya düzenlemesi: yama metni tool_input.command'da
        text = ti.get("command") or ti.get("input") or ti.get("patch") or ""
        targets = _patch_targets(str(text)) if isinstance(text, str) else None
        if targets is None:
            _emit_deny("yama biçimi tanınmadı (apply_patch) — işlem reddedildi")
        for target in targets:
            _check_path(target, cwd, expand=False)
            _check_runner_boundary(target, cwd, expand=False)
    elif tool in ("Read", "Grep", "Glob"):
        # okuma araçlarının hedef yolu/dizini; yol yoksa deseni (önceki anlam korunur:
        # yol verilmiş bir Grep'te aranan METİN hedef sayılmaz — "id_rsa" kelimesini aramak serbest)
        real_path = ti.get("file_path") or ti.get("path")
        if real_path:
            _check_read_target(str(real_path), cwd, resolve=True)
        else:
            _check_read_target(str(ti.get("pattern") or ti.get("glob") or ""))

    sys.exit(0)


if __name__ == "__main__":
    main()
