#!/bin/bash
# Runner/ajan biriminin İÇİNDE Codex köprüsüyle uçtan uca (kos.sh codex.sh / kos-ajan.sh codex.sh): oturum açık mı,
# image_gen görsel üretebiliyor mu, salt-okur istek doğrudan kökte ve paketlenmiş geçici klasörde çalışıyor mu
# (08.11.2026). Görsel ve çıktılar birimin yazabildiği klasöre düşer (runner: klonun git dışı tmp/'si; ajan: KUM_KOK).
# Ücret: tek küçük görsel + iki kısa metin isteği (effort low).
g=0; k=0
ok() { g=$((g+1)); echo "GEÇTİ  $1"; }
ko() { k=$((k+1)); echo "KALDI  $1"; }
K="${KUM_KOK:-/srv/projeler/claw/reklam}"
command -v codex >/dev/null && ok "codex yolda ($(codex --version 2>/dev/null))" || ko "codex yolda değil"
s=$(codex login status 2>&1); c=$?
[ "$c" = 0 ] && printf '%s\n' "$s" | grep -qE '^Logged in' && ok "Codex oturumu açık" || ko "Codex oturumu yok (çıkış $c: $(printf '%s' "$s" | tail -1))"
mkdir -p "$K/tmp/codex-deneme"; rm -f "$K/tmp/codex-deneme/"*.png "$K/tmp/codex-oku"*.txt
# Çizim: Codex boş bir klasörde çizer; resim -C klasörüne aynı göreli yolla geri gelir.
bas=$(date +%s)
cevap=$(cd "$K" && timeout 600 codex exec --ephemeral --skip-git-repo-check -s workspace-write -C "$K" \
  "image_gen aracıyla küçük bir deneme görseli üret: koyu mavi zemin üzerinde ortada tek beyaz daire, yazı yok. Üretilen görseli tmp/codex-deneme/daire.png olarak kaydet. Başka hiçbir dosyaya dokunma. Son satıra yalnız dosyanın yolunu yaz." \
  < /dev/null 2>&1); rc=$?
echo "codex çıkış: $rc"; printf '%s\n' "$cevap" | tail -5 | sed 's/^/  | /'
f=$(ls -t "$K"/tmp/codex-deneme/*.png 2>/dev/null | head -1)
if [ "$rc" = 0 ] && [ -n "$f" ] && [ "$(stat -c %Y "$f")" -ge "$bas" ] && python3 -c 'import sys; from PIL import Image; im=Image.open(sys.argv[1]); print(im.size); assert min(im.size) >= 64' "$f"; then
    ok "image_gen görsel üretti, köprüden geldi (çıkış 0, taze, geçerli): $f"
else
    ko "görsel üretilmedi ya da geçersiz (çıkış $rc)"
fi
# Salt-okur, izinli kökte doğrudan (codexSurucu biçimi: istem standart girdiden, son mesaj -o'ya).
printf 'Yalnız TAMAM yaz, başka hiçbir şey yazma.' | (cd "$K" && timeout 300 codex exec -m gpt-6-astra -c 'model_reasoning_effort="low"' \
  -c 'service_tier="default"' -s read-only -C "$K" --skip-git-repo-check --ephemeral --color never -o "$K/tmp/codex-oku.txt" - >/dev/null 2>&1); rc=$?
[ "$rc" = 0 ] && [ "$(tr -d '[:space:]' < "$K/tmp/codex-oku.txt" 2>/dev/null)" = TAMAM ] && ok "salt-okur istek (doğrudan kök) son mesajı -o'ya yazdı" \
    || ko "salt-okur istek (doğrudan kök): $(head -c 200 "$K/tmp/codex-oku.txt" 2>/dev/null)"
# Salt-okur, /tmp'de geçici klasör (ekip zincirinin yalıtılmış denetim ortamı gibi): içerik paketlenir.
G=$(mktemp -d); printf 'MAVI-KUS-42\n' > "$G/not.md"
printf 'not.md dosyasındaki kelimeyi aynen yaz, başka hiçbir şey yazma.' | (cd "$G" && timeout 300 codex exec -m gpt-6-astra \
  -c 'model_reasoning_effort="low"' -s read-only -C "$G" --skip-git-repo-check --ephemeral -o "$K/tmp/codex-oku-paket.txt" - >/dev/null 2>&1); rc=$?
[ "$rc" = 0 ] && [ "$(tr -d '[:space:]' < "$K/tmp/codex-oku-paket.txt" 2>/dev/null)" = MAVI-KUS-42 ] && ok "salt-okur istek (paketlenmiş geçici klasör) dosyayı okudu" \
    || ko "salt-okur istek (paket): $(head -c 200 "$K/tmp/codex-oku-paket.txt" 2>/dev/null)"
rm -rf "$G"
echo "SONUÇ: $g geçti, $k kaldı"
exit "$k"
