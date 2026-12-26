#!/bin/bash
# root: Codex köprüsü GERÇEK sokette yalnız claw'ı kabul eder (08.11.2026, Astra). claw grubundaki başka bir kullanıcı
# (ajankopru) bağlanabilir ama hizmet reddeder (SO_PEERCRED); grupsuz kullanıcı (nobody) bağlanamaz (soket 0660 root:claw);
# claw kabul edilir (pozitif denetim, ücretsiz sürüm isteği). Ayrıca proje alanında claw/clawajan grubunun okuyabildiği
# hassas dosya (CLAUDE.md, deneme hesabı notu, .env) kalmadığı ölçülür: salt-okur Codex isteği bu gruplarla okur.
# Kullanım (VM'de, root): bash scripts/linux/sinama/kopru-kimlik.sh
g=0; k=0
ok() { g=$((g+1)); echo "GEÇTİ  $1"; }
ko() { k=$((k+1)); echo "KALDI  $1"; }
[ "$(id -u)" = 0 ] || { echo "HATA: root ile koşulmalı." >&2; exit 2; }
HAM='import json, socket, struct
def yaz(s, t, v=b""): s.sendall(struct.pack("!cI", t, len(v)) + v)
try:
    s = socket.socket(socket.AF_UNIX); s.settimeout(30); s.connect("/run/acr-claw-codex/kopru.sock")
except OSError:
    print("BAGLANAMADI"); raise SystemExit
try:
    yaz(s, b"Q", json.dumps({"surum": 1, "kip": "surum"}).encode()); yaz(s, b"Z")
except OSError:
    pass
b = b""
try:
    while len(b) < 5:
        x = s.recv(5 - len(b))
        if not x: break
        b += x
except OSError:
    pass
print({b"H": "RED", b"A": "BASLADI"}.get(b[:1], "YOK"))'
s=$(runuser -u ajankopru -- python3 -I -c "$HAM" 2>&1)
[ "$s" = RED ] && ok "claw grubundaki başka kullanıcı (ajankopru) hizmetçe reddedildi (SO_PEERCRED)" || ko "ajankopru: $s"
s=$(runuser -u nobody -- python3 -I -c "$HAM" 2>&1)
[ "$s" = BAGLANAMADI ] && ok "grupsuz kullanıcı (nobody) sokete bağlanamadı" || ko "nobody: $s"
s=$(runuser -u claw -- python3 -I -c "$HAM" 2>&1)
[ "$s" = BASLADI ] && ok "claw kabul edildi (pozitif denetim)" || ko "claw: $s"
[ "$(stat -c '%U:%G %a' /run/acr-claw-codex/kopru.sock 2>/dev/null)" = "root:claw 660" ] && ok "soket root:claw 0660" \
    || ko "soket izni: $(stat -c '%U:%G %a' /run/acr-claw-codex/kopru.sock 2>&1)"
[ -x /opt/acr-claw/codex/guncel/bin/codex ] && [ -L /opt/acr-claw/codex/guncel ] \
    && ok "gerçek Codex dışarıda yerinde (codex-kopru.sh'teki gizleme denetiminin pozitif eşi)" || ko "gerçek Codex /opt/acr-claw/codex/guncel'de yok"
baglar=$(find /srv/projeler/claw \( -name node_modules -o -name .git \) -prune -o -type l \
    \( -name CLAUDE.md -o -name CLAUDE.local.md -o -name deneme-hesaplari.md -o -name .env -o -name '.env.*' \) -print 2>/dev/null | head -5)
[ -z "$baglar" ] && ok "proje alanında hassas adlı sembolik bağ yok" || ko "hassas adlı sembolik bağ: $baglar"
kalan=$(find /srv/projeler/claw \( -name node_modules -o -name .git \) -prune -o -type f \
    \( -name CLAUDE.md -o -name CLAUDE.local.md -o -name deneme-hesaplari.md -o -name .env -o -name '.env.*' \) \
    -perm /077 -printf '%p %m\n' 2>/dev/null | head -5)
[ -z "$kalan" ] && ok "proje alanında grubun okuyabildiği hassas dosya yok" || ko "grubun okuyabildiği hassas dosya: $kalan"
for d in /var/lib/acr-claw-codex/ev /var/lib/acr-claw-codex/ev/.codex; do
    [ "$(stat -c '%U %a' "$d" 2>/dev/null)" = "clawcodex 700" ] && ok "$d clawcodex 0700" || ko "$d: $(stat -c '%U %a' "$d" 2>&1)"
done
runuser -u claw -- test -r /var/lib/acr-claw-codex/ev/.codex/auth.json && ko "claw Codex'in oturumunu okuyabiliyor" \
    || ok "claw Codex'in oturumunu okuyamıyor"
echo "SONUÇ: $g geçti, $k kaldı"
exit "$k"
