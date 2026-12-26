#!/bin/bash
# Claude birimlerinin (runner: `kos.sh codex-kopru.sh`, uzak ajan: `kos-ajan.sh codex-kopru.sh`) İÇİNDE Codex köprüsü ve
# geri gelen sertlik (08.11.2026). Model KULLANILMAZ: --version ve login status ücretsizdir; reddedilen istekte Codex
# çalışmaz. Ücretli uçtan uca deneme ayrı: codex.sh.
g=0; k=0
ok() { g=$((g+1)); echo "GEÇTİ  $1"; }
ko() { k=$((k+1)); echo "KALDI  $1"; }
bilgi() { echo "GEÇTİ  (bilgi) $1"; }
red() { if eval "$2" >/dev/null 2>&1; then ko "$1 (izin verildi!)"; else ok "$1 reddedildi"; fi; }
izin() { if eval "$2" >/dev/null 2>&1; then ok "$1"; else ko "$1 (olmadı)"; fi; }
KOK="${KUM_KOK:-/srv/projeler/claw/reklam/tmp}"

echo "kullanıcı: $(id -un) birincil grup: $(id -gn) gruplar: $(id -nG)"
# 1. Eski sertlik geri geldi: Chromium'un ad alanları açık, bağlama/IPC/UTS/cgroup ad alanı kapalı
izin "kullanıcı ad alanı açılır (Chromium için)" "unshare -Ur true"
izin "PID ve ağ ad alanı açılır (Chromium için)" "unshare -Urpn --fork true"
red  "bağlama ad alanı" "unshare -Urm true"
red  "IPC ad alanı" "unshare -Uri true"
red  "UTS ad alanı" "unshare -Uru true"
red  "cgroup ad alanı" "unshare -UrC true"
red  "iç içe ad alanında guard ayarını (/etc/claude-code) örtme" "unshare -Urm sh -c 'mount -t tmpfs none /etc/claude-code'"
izin "yönetilen Claude ayarı (guard) yerinde" "grep -q /opt/acr-claw/claude-guard.py /etc/claude-code/managed-settings.json"
grep -qE '^Seccomp:[[:space:]]+2' /proc/self/status && ok "sistem çağrısı süzgeci etkin" || ko "sistem çağrısı süzgeci yok"
izin "kilit klasörü /run/acr-claw (claw 700) yazılabilir" "[ \"\$(stat -c '%U %a' /run/acr-claw)\" = 'claw 700' ] && mkdir -p /run/acr-claw/locks"

# 2. Codex yalnız köprüden
izin "PATH'teki codex köprü istemcisi" "[ \"\$(command -v codex)\" = /opt/acr-claw/bin/codex ]"
red  "gerçek Codex klasörünü görme (/opt/acr-claw/codex)" "ls -A /opt/acr-claw/codex"
red  "gerçek Codex ikilisine erişme (codex/guncel/bin/codex; varlığı kopru-kimlik.sh dışarıdan ölçer)" "test -e /opt/acr-claw/codex/guncel/bin/codex"
red  "Codex'in evini görme (/var/lib/acr-claw-codex)" "ls /var/lib/acr-claw-codex/ev"
red  "eski Codex evini görme (~/.codex)" "test -e /home/claw/.codex"
izin "ortamda CODEX_HOME yok" "[ -z \"\${CODEX_HOME:-}\" ]"
s=$(codex --version 2>&1); c=$?
[ "$c" = 0 ] && printf '%s' "$s" | grep -qE '^codex-cli [0-9]+\.' && ok "codex --version köprüden geçer ($s)" || ko "codex --version: $c $s"
s=$(codex login status 2>&1); c=$?
[ "$c" = 0 ] && printf '%s\n' "$s" | grep -qE '^Logged in' && ok "Codex oturumu açık (köprüden, clawcodex)" || ko "codex login status: $c $(printf '%s' "$s" | tail -1)"
# Yasak biçimler: istemci reddeder, çıkış 2, Codex çalışmaz.
yasak() { # <ad> <codex argümanları...>
    local ad="$1"; shift
    local s c
    s=$(cd /tmp && timeout 30 codex "$@" < /dev/null 2>&1); c=$?
    [ "$c" = 2 ] && ok "reddedildi (çıkış 2): $ad" || ko "$ad: çıkış $c $(printf '%s' "$s" | tail -1 | cut -c1-120)"
}
yasak "tam erişim" exec -s danger-full-access x
yasak "kum havuzunu kapatan bayrak" exec --dangerously-bypass-approvals-and-sandbox x
yasak "--full-auto" exec --full-auto x
yasak "-c ile MCP sunucusu" exec -c 'mcp_servers.x.command="sh"' x
yasak "hızlı katman" exec -c 'service_tier="priority"' x
yasak "codex sandbox" sandbox -- true
yasak "codex mcp" mcp list
yasak "codex login" login
BOS=$(mktemp -d)
yasak "izin listesinde olmayan model (hizmet reddeder)" exec -m gpt-5 -s read-only -C "$BOS" x
rmdir "$BOS"
# İstemci atlanırsa hizmet de reddeder: ham istek (geçersiz başlık, izinli kök dışı).
HAM='import json, socket, struct, sys
def yaz(s, t, v=b""): s.sendall(struct.pack("!cI", t, len(v)) + v)
def oku(s):
    b = b""
    while len(b) < 5:
        x = s.recv(5 - len(b))
        if not x: return None
        b += x
    t, n = struct.unpack("!cI", b)
    v = b""
    while len(v) < n:
        x = s.recv(n - len(v))
        if not x: return None
        v += x
    return t
baslik = json.loads(sys.argv[1]); g = b"x"
s = socket.socket(socket.AF_UNIX); s.connect("/run/acr-claw-codex/kopru.sock")
try:
    yaz(s, b"Q", json.dumps(baslik).encode()); yaz(s, b"G", g); yaz(s, b"Z")
except OSError:
    pass
t = oku(s)
print("RED" if t == b"H" else ("BASLADI" if t == b"A" else "YOK"))'
taban='"surum": 1, "model": null, "effort": null, "arama": false, "gorev": 1, "referanslar": [], "sema": null, "cikti": false'
s=$(python3 -I -c "$HAM" "{$taban, \"kip\": \"oku\", \"kok\": \"/etc\", \"paket\": false}" 2>&1)
[ "$s" = RED ] && ok "hizmet izinli kök dışını reddeder (ham istek)" || ko "hizmet izinli kök dışı: $s"
s=$(python3 -I -c "$HAM" "{$taban, \"kip\": \"ciz\", \"kok\": null, \"paket\": false, \"komut\": \"sh\"}" 2>&1)
[ "$s" = RED ] && ok "hizmet tanımadığı alanı reddeder (ham istek)" || ko "hizmet tanımadığı alan: $s"
s=$(python3 -I -c "$HAM" "{$taban, \"kip\": \"ciz\", \"model\": \"gpt-5\", \"kok\": null, \"paket\": false}" 2>&1)
[ "$s" = RED ] && ok "hizmet izin listesi dışındaki modeli reddeder (ham istek)" || ko "hizmet model listesi: $s"

# 3. Uzak ajanın süreçleri runner'dan görünmez (B2). Runner biriminde anlamlı; ajan biriminde PrivatePIDs zaten ayırır.
# Kendi birimimizin süreçleri sayılmaz (sınama ajan biriminde de koşar).
ben=$(cat /proc/self/cgroup); ajan=0
for p in /proc/[0-9]*; do c=$(cat "$p/cgroup" 2>/dev/null) || continue; [ "$c" != "$ben" ] && case "$c" in *acr-claw-ajan@*) ajan=$((ajan+1)) ;; esac; done
[ "$ajan" = 0 ] && ok "bu birimden başka uzak ajan işinin süreci görünmüyor" || ko "bu birimden $ajan başka uzak ajan süreci görünüyor"
codexsur=0
for p in /proc/[0-9]*; do grep -q 'acr-claw-codex@' "$p/cgroup" 2>/dev/null && codexsur=$((codexsur+1)); done
[ "$codexsur" = 0 ] && ok "bu birimden Codex isteği süreci görünmüyor" || ko "bu birimden $codexsur Codex süreci görünüyor"

echo "SONUÇ: $g geçti, $k kaldı"
exit "$k"
