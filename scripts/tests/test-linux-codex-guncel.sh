#!/bin/bash
# ACR-Claw — VM Codex güncellik denetimi (scripts/linux/codex-guncel.sh) testleri (07.11.2026).
# Sahte codex, npm ve codex-kur.sh kullanır; ağa ve gerçek kuruluma dokunmaz. Mac ve Linux'ta koşar
# (kilit denemesi yalnız flock olan makinede).
set -u
D="$(cd "$(dirname "${BASH_SOURCE[0]}")/../.." && pwd)"
BETIK="$D/scripts/linux/codex-guncel.sh"
L="$D/scripts/linux"
g=0; k=0
ok() { g=$((g+1)); echo "  GEÇTİ  $1"; }
ko() { k=$((k+1)); echo "  KALDI  $1"; }
T="$(mktemp -d "${TMPDIR:-/tmp}/codex-guncel-test.XXXXXX")"
trap 'kill $(jobs -p) 2>/dev/null; rm -rf -- "$T"' EXIT

hazirla() { # <kurulu sürüm> <npm son sürüm> [kurulum çıkış kodu]
    rm -rf "$T/kod" "$T/bin" "$T/durum" "$T/kayit"; mkdir -p "$T/kod/codex/guncel/bin" "$T/bin" "$T/durum" "$T/kayit"
    echo "$1" > "$T/kod/surum"
    cat > "$T/kod/codex/guncel/bin/codex" <<EOF
#!/bin/bash
[ "\$1" = --version ] && echo "codex-cli \$(cat "$T/kod/surum")"
EOF
    cat > "$T/bin/npm" <<EOF
#!/bin/bash
echo "\$*" >> "$T/kayit/npm"
echo "$2"
EOF
    cat > "$T/kod/codex-kur.sh" <<EOF
echo "\$1" >> "$T/kayit/kur"
[ "${3:-0}" = 0 ] || exit "${3:-0}"
echo "\$1" > "$T/kod/surum"
EOF
    chmod +x "$T/kod/codex/guncel/bin/codex" "$T/bin/npm"
}
kos() { # [--zorla]
    PATH="$T/bin:$PATH" CODEX_GUNCEL_KOD="$T/kod" CODEX_GUNCEL_DOSYA="$T/durum/codex-cli.md" \
        CODEX_GUNCEL_BECERI="$T/beceri.md" CODEX_GUNCEL_BUGUN="${BUGUN:-2026-11-07}" CODEX_GUNCEL_KILIT="$T/kilit" \
        CODEX_GUNCEL_KULLANICI="" bash "$BETIK" "$@" > "$T/cikti" 2>&1
}
alan() { sed -n "s/^$1: //p" "$T/durum/codex-cli.md" 2>/dev/null | head -1; }
printf 'The fallback CLI defaults to `gpt-image-2` here.\n' > "$T/beceri.md"

echo "=== VM Codex güncellik denetimi ==="
bash -n "$BETIK" && ok "sözdizimi temiz" || ko "sözdizimi bozuk"
bash -n "$L/codex-kur.sh" && ok "codex-kur.sh sözdizimi temiz" || ko "codex-kur.sh sözdizimi bozuk"

# 1. Güncel: kurulum yok, dosya yazılır.
hazirla 0.167.0 0.167.0; kos; rc=$?
[ "$rc" = 0 ] && [ "$(alan Durum)" = "güncel" ] && [ "$(alan Kurulu)" = 0.167.0 ] && [ ! -f "$T/kayit/kur" ] \
  && ok "güncel sürüm: dosya 'güncel', kurulum yok" || ko "güncel sürüm (rc=$rc, $(cat "$T/cikti"))"
[ "$(alan 'Beceri modeli')" = gpt-image-2 ] && [ "$(alan 'Beceri modeli değişimi')" = yok ] \
  && ok "beceri modeli okunur" || ko "beceri modeli okunmadı"
# GNU stat önce: GNU'da "-f" dosya sistemi kipidir ve hata vermeden yanlış değer basar.
[ "$(stat -c %a "$T/durum/codex-cli.md" 2>/dev/null || stat -f %Lp "$T/durum/codex-cli.md")" = 644 ] \
  && ok "durum dosyası herkesçe okunur (644)" || ko "durum dosyası izni yanlış"

# 2. Aynı gün ikinci çağrı ağa çıkmaz.
: > "$T/kayit/npm"; kos; rc=$?
[ "$rc" = 0 ] && [ ! -s "$T/kayit/npm" ] && ok "tarih bugünse npm sorulmaz" || ko "aynı gün npm yeniden soruldu"
# 2b. --zorla yeniden sorar.
kos --zorla; [ -s "$T/kayit/npm" ] && ok "--zorla aynı gün yeniden denetler" || ko "--zorla denetlemedi"

# 3. Eski: tam sürüm kurulur, yeniden ölçülür.
hazirla 0.166.0 0.167.0; kos; rc=$?
[ "$rc" = 0 ] && [ "$(cat "$T/kayit/kur" 2>/dev/null)" = 0.167.0 ] && [ "$(alan Durum)" = güncel ] \
  && [ "$(alan Kurulum)" = "0.166.0 → 0.167.0 kuruldu" ] && ok "eski sürüm: codex-kur.sh 0.167.0 ile kurar" \
  || ko "eski sürüm kurulumu (rc=$rc, kur=$(cat "$T/kayit/kur" 2>/dev/null), $(alan Kurulum))"

# 4. Kurulum başarısız: ESKİ, çıkış 1, tarih yazılır.
hazirla 0.166.0 0.167.0 3; kos; rc=$?
[ "$rc" = 1 ] && [ "$(alan Durum)" = "ESKİ" ] && [ "$(alan Tarih)" = 2026-11-07 ] \
  && case "$(alan Kurulum)" in "KURULUM BAŞARISIZ"*) true ;; *) false ;; esac \
  && ok "kurulum başarısız: ESKİ, çıkış 1" || ko "başarısız kurulum (rc=$rc, $(alan Kurulum))"

# 4a. codex-kur.sh ertelediyse (4: Codex sürüm kilidini tutuyor): çıkış 3, durum dosyası yazılmaz.
hazirla 0.166.0 0.167.0 4; kos; rc=$?
[ "$rc" = 3 ] && [ ! -f "$T/durum/codex-cli.md" ] && [ "$(cat "$T/kayit/kur" 2>/dev/null)" = 0.167.0 ] \
  && ok "codex-kur.sh ertelediyse (sürüm kilidi) denetim de ertelenir, dosya yazılmaz" || ko "ertelenen kurulum (rc=$rc)"

# 4b. Kurulum 0 döndü ama sürüm değişmedi: başarı sayılmaz.
hazirla 0.166.0 0.167.0; printf 'echo "$1" >> "%s/kayit/kur"\n' "$T" > "$T/kod/codex-kur.sh"; kos; rc=$?
[ "$rc" = 1 ] && [ "$(alan Durum)" = "ESKİ" ] && ok "sürümü değiştirmeyen kurulum başarı sayılmaz" || ko "sahte başarı kabul edildi (rc=$rc)"

# 5. Daha yeni kurulum eski sürüme düşürülmez.
hazirla 0.168.0 0.167.0; kos; rc=$?
[ "$rc" = 0 ] && [ ! -f "$T/kayit/kur" ] && [ "$(alan Kurulu)" = 0.168.0 ] && ok "yeni kurulum düşürülmez" || ko "sürüm düşürmeye kalktı"

# 6. npm geçersiz yanıt (ön sürüm, boş, hata metni): dosyaya dokunulmaz, çıkış 2.
for yanit in "0.168.0-alpha.1" "" "npm ERR! network"; do
    hazirla 0.166.0 "$yanit"; kos; rc=$?
    [ "$rc" = 2 ] && [ ! -f "$T/durum/codex-cli.md" ] && [ ! -f "$T/kayit/kur" ] \
      && ok "npm yanıtı '$yanit': dosya yok, kurulum yok, çıkış 2" || ko "npm yanıtı '$yanit' (rc=$rc)"
done

# 7. Codex kurulu değil: hiçbir şey yapılmaz.
hazirla 0.166.0 0.167.0; rm -f "$T/kod/codex/guncel/bin/codex"; kos; rc=$?
[ "$rc" = 0 ] && [ ! -f "$T/durum/codex-cli.md" ] && [ ! -s "$T/kayit/npm" ] && ok "Codex yoksa denetim yok" || ko "Codex yokken iş yaptı (rc=$rc)"

# 8. Kurulu sürüm okunamıyor: çıkış 2, dosya yok.
hazirla 0.166.0 0.167.0; echo "bozuk" > "$T/kod/surum"; kos; rc=$?
[ "$rc" = 2 ] && [ ! -f "$T/durum/codex-cli.md" ] && ok "okunamayan kurulu sürüm: çıkış 2" || ko "okunamayan sürüm (rc=$rc)"

# 9. Codex çalışırken kurulum ertelenir: çıkış 3, dosya yok, kurulum yok.
hazirla 0.166.0 0.167.0
printf '#!/bin/bash\nsleep 30\n' > "$T/kod/codex/guncel/bin/calisan"; chmod +x "$T/kod/codex/guncel/bin/calisan"
"$T/kod/codex/guncel/bin/calisan" & cpid=$!
sleep 0.3; kos; rc=$?; kill "$cpid" 2>/dev/null; wait "$cpid" 2>/dev/null
[ "$rc" = 3 ] && [ ! -f "$T/kayit/kur" ] && [ ! -f "$T/durum/codex-cli.md" ] && ok "Codex çalışırken kurulum ertelenir" || ko "çalışırken kurdu (rc=$rc)"
kos; rc=$?
[ "$rc" = 0 ] && [ "$(cat "$T/kayit/kur" 2>/dev/null)" = 0.167.0 ] && ok "ertelenen kurulum sonraki koşuda yapılır" || ko "ertelenen kurulum yapılmadı (rc=$rc)"

# 10. Beceri modeli değişince bildirilir; beceri yoksa 'okunamadı'.
hazirla 0.167.0 0.167.0; kos
printf 'The fallback CLI defaults to `gpt-image-3` here.\n' > "$T/beceri.md"; BUGUN=2026-11-08 kos
[ "$(alan 'Beceri modeli değişimi')" = "DEĞİŞTİ (önce: gpt-image-2)" ] && ok "beceri modeli değişimi yazılır" || ko "değişim yazılmadı ($(alan 'Beceri modeli değişimi'))"
rm -f "$T/beceri.md"; BUGUN=2026-11-09 kos
[ "$(alan 'Beceri modeli')" = okunamadı ] && ok "beceri yoksa 'okunamadı'" || ko "beceri yokken model yazdı"
printf 'The fallback CLI defaults to `gpt-image-2` here.\n' > "$T/beceri.md"

# 11. Kilit tutuluyken ertelenir (yalnız flock olan makinede).
if command -v flock >/dev/null 2>&1; then
    hazirla 0.166.0 0.167.0
    ( exec 8>"$T/kilit"; flock 8; sleep 5 ) & lpid=$!
    sleep 0.3; kos; rc=$?; kill "$lpid" 2>/dev/null; wait "$lpid" 2>/dev/null
    [ "$rc" = 3 ] && [ ! -f "$T/kayit/kur" ] && ok "kilit tutuluyken ertelenir" || ko "kilit yok sayıldı (rc=$rc)"
else
    echo "  (flock yok: kilit denemesi atlandı)"
fi

# 12. Bilinmeyen seçenek.
hazirla 0.167.0 0.167.0; kos --bilinmeyen; [ $? = 2 ] && ok "bilinmeyen seçenek: çıkış 2" || ko "bilinmeyen seçenek kabul edildi"

# 13. codex-kur.sh geçersiz sürümü reddeder (root denetiminden önce, kurulum başlamadan).
for s in "" "latest" "0.1;id" "1.2.3-beta"; do
    bash "$L/codex-kur.sh" "$s" >/dev/null 2>&1; [ $? = 2 ] && ok "codex-kur.sh '$s' reddeder" || ko "codex-kur.sh '$s' kabul etti"
done

# 14. Birimler: kök sertlik ve kur.sh kurulumu.
S="$L/acr-claw-codex-guncel.service"; Z="$L/acr-claw-codex-guncel.timer"; KUR="$L/kur.sh"
for s in 'ExecStart=/opt/acr-claw/codex-guncel.sh' 'SuccessExitStatus=3' 'ProtectSystem=full' 'ProtectHome=read-only' \
         'PrivateTmp=yes' 'NoNewPrivileges=yes' 'StateDirectory=acr-claw'; do
    grep -qx "$s" "$S" && ok "birimde: $s" || ko "birimde eksik: $s"
done
grep -qx 'OnCalendar=hourly' "$Z" && grep -qx 'Persistent=true' "$Z" && ok "zamanlayıcı saatlik ve kalıcı" || ko "zamanlayıcı ayarı eksik"
grep -q 'codex-guncel.sh" "$KOD/codex-guncel.sh" 755' "$KUR" && grep -q 'codex-kur.sh" "$KOD/codex-kur.sh" 755' "$KUR" \
  && ok "kur.sh iki betiği root'a ait kopyalar" || ko "kur.sh betikleri kopyalamıyor"
grep -q 'enable --now acr-claw-codex-guncel.timer' "$KUR" && ok "kur.sh zamanlayıcıyı açar" || ko "kur.sh zamanlayıcıyı açmıyor"
grep -q 'runuser -u "\$KULLANICI"' "$BETIK" && grep -Eq '^KULLANICI="\$\{CODEX_GUNCEL_KULLANICI-nobody\}"' "$BETIK" \
  && ok "npm ve sürüm sorgusu varsayılan olarak nobody ile koşar" || ko "nobody düşürmesi yok"

grep -q '^KILIT="${CODEX_GUNCEL_KILIT:-/var/lib/acr-claw/' "$BETIK" && ! grep -q '/run/lock\|/tmp/' <(grep -v '^#' "$BETIK") \
  && ok "kilit root'a ait klasörde (herkese açık /run/lock ya da /tmp değil)" || ko "kilit herkese açık klasörde"

echo "SONUÇ: $g geçti, $k kaldı"
[ "$k" = 0 ]
