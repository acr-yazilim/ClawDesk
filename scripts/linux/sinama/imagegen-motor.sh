#!/bin/bash
# Runner/ajan biriminin İÇİNDE reklam motorunun GERÇEK çizim yolu Codex köprüsünden (08.11.2026): motor/cekirdek/imagegen.mjs
# → cizimUret, motor kodu değişmeden (`codex exec --sandbox workspace-write -C … -c model=… -i <ref> -- <görev>`).
# Kabul motorun kendi denetimidir (çıkış 0, taze, geçerli PNG, yön). Ücret: tek küçük görsel.
# Koşturma: kos.sh imagegen-motor.sh (runner) ya da kos-ajan.sh imagegen-motor.sh (KUM_KOK).
g=0; k=0
ok() { g=$((g+1)); echo "GEÇTİ  $1"; }
ko() { k=$((k+1)); echo "KALDI  $1"; }
M=/srv/projeler/claw/reklam/motor/cekirdek/imagegen.mjs
K="${KUM_KOK:-/srv/projeler/claw/reklam}/tmp/codex-motor"
[ -f "$M" ] || { ko "motor yok: $M"; echo "SONUÇ: $g geçti, $k kaldı"; exit 1; }
rm -rf "$K"; mkdir -p "$K/qa"
# Referans: küçük bir PNG (motorun -i ile verdiği biçim).
python3 -I -c 'import struct,zlib,sys
def p(t,v): return struct.pack("!I",len(v))+t+v+struct.pack("!I",zlib.crc32(t+v)&0xffffffff)
g=h=16; ham=b"".join(b"\x00"+b"\x10\x20\x60"*g for _ in range(h))
open(sys.argv[1],"wb").write(b"\x89PNG\r\n\x1a\n"+p(b"IHDR",struct.pack("!IIBBBBB",g,h,8,2,0,0,0))+p(b"IDAT",zlib.compress(ham))+p(b"IEND",b""))' "$K/ref.png"
sonuc=$(cd /srv/projeler/claw/reklam && timeout 900 node --input-type=module -e "
const m = await import('$M');
try {
  const r = await m.cizimUret({ dizin: '$K', qa: '$K/qa', ad: 'motor-daire', boyut: '1024x1024',
    istem: 'Koyu mavi düz zemin, ortada tek beyaz daire, yazı yok. Referansın rengini kullan.',
    referanslar: [{ dosya: '$K/ref.png', not: 'renk referansı' }] });
  console.log('SONUC ' + JSON.stringify(r));
} catch (e) { console.log('HATA ' + e.message); process.exitCode = 1; }" 2>&1); rc=$?
printf '%s\n' "$sonuc" | tail -3 | sed 's/^/  | /'
if [ "$rc" = 0 ] && printf '%s' "$sonuc" | grep -q '^SONUC ' && [ -f "$K/motor-daire.png" ]; then
    ok "cizimUret köprüden çizdi ve motorun kabul denetimi geçti: $K/motor-daire.png"
else
    ko "cizimUret (çıkış $rc): $(printf '%s' "$sonuc" | tail -1 | cut -c1-200)"
fi
grep -q 'codex köprüsü: reddedildi' "$K/qa/"*.log 2>/dev/null && ko "köprü isteği reddetti (günlük: $K/qa)" || ok "köprü motorun komut satırını reddetmedi"
echo "SONUÇ: $g geçti, $k kaldı"
exit "$k"
