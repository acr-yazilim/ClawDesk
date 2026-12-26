#!/bin/bash
# root: iki uzak ajan işinin (iki iş zinciri) GERÇEK birim kısıtlarıyla AYNI ANDA koştuğunu, birbirinin alanına
# yazamadığını ve birini durdurmanın ötekini etkilemediğini kanıtlar (08.11.2026, paralel düzen).
# Ne yapar: iki sınama zinciri için klasörleri root gibi açar (başlatıcının yaptığı gibi), acr-claw-ajan@<zincir>
# birimlerinin ExecStart'ını GEÇİCİ olarak paralel-icerde.sh ile değiştirir (/run altında, yeniden başlatmada da silinir),
# ikisini birlikte başlatır, birini durdurur, ötekinin sürdüğünü ölçer; çıkışta her şeyi geri alır.
# Çıkış 0 = bütün senaryolar geçti. Kullanım (VM'de, root): bash scripts/linux/sinama/paralel.sh
set -euo pipefail
K="$(cd "$(dirname "${BASH_SOURCE[0]}")" && pwd)"
Z1=sinama_aaaaaaa1; Z2=sinama_bbbbbbb2
ISLER=/srv/projeler/claw/isler; CIKTI=/var/lib/acr-claw-ajan/cikti; IC=/opt/acr-claw-sinama-paralel.sh
g=0; k=0
ok() { g=$((g+1)); echo "GEÇTİ  $1"; }
ko() { k=$((k+1)); echo "KALDI  $1"; }
temizle() {
    for z in "$Z1" "$Z2"; do
        systemctl stop "acr-claw-ajan@$z.service" 2>/dev/null || true
        systemctl reset-failed "acr-claw-ajan@$z.service" 2>/dev/null || true   # durdurulan sınama birimi "failed" kalmasın
        rm -rf "/run/systemd/system/acr-claw-ajan@$z.service.d" "${ISLER:?}/$z" "${CIKTI:?}/$z"
    done
    rm -f "$IC"; systemctl daemon-reload || true
}
[ "$(id -u)" = 0 ] || { echo "HATA: root ile koşulmalı." >&2; exit 2; }
# Aynı anda tek paralel.sh çalışır (sabit sınama adları; kilit /run'da, root'a ait).
exec 9>/run/acr-claw-paralel.kilit
flock -n 9 || { echo "HATA: başka bir paralel.sh çalışıyor." >&2; exit 2; }
# Denetimler temizlik tuzağından ÖNCE: başka bir sınama sürüyorsa onun birimi durdurulmaz, klasörü silinmez (Astra 08.11.2026).
for z in "$Z1" "$Z2"; do
    systemctl is-active -q "acr-claw-ajan@$z.service" && { echo "HATA: $z zaten çalışıyor." >&2; exit 2; }
    [ -e "$ISLER/$z" ] || [ -e "$CIKTI/$z" ] || [ -e "/run/systemd/system/acr-claw-ajan@$z.service.d" ] \
        && { echo "HATA: $z için klasör ya da ayar zaten var (yarım kalmış sınama?)." >&2; exit 2; }
done
[ ! -e "$IC" ] || { echo "HATA: $IC zaten var (yarım kalmış sınama?)." >&2; exit 2; }
trap temizle EXIT
trap 'exit 130' INT
trap 'exit 143' TERM
for z in "$Z1" "$Z2"; do
    install -d -o claw -g claw -m 750 "$ISLER/$z"
    install -d -o claw -g ajankopru -m 2750 "$CIKTI/$z"
done
install -o root -g root -m 755 "$K/paralel-icerde.sh" "$IC"
kur() { # <zincir> <öteki>
    install -d -m 755 "/run/systemd/system/acr-claw-ajan@$1.service.d"
    printf '[Service]\nExecStart=\nExecStart=/bin/bash %s %s %s\nRuntimeMaxSec=600\n' "$IC" "$1" "$2" \
        > "/run/systemd/system/acr-claw-ajan@$1.service.d/zz-sinama.conf"
}
kur "$Z1" "$Z2"; kur "$Z2" "$Z1"
systemctl daemon-reload
for z in "$Z1" "$Z2"; do
    systemctl show "acr-claw-ajan@$z.service" -p ExecStart --value | grep -q "$IC" || { echo "HATA: sınama $z birimine yerleşmedi." >&2; exit 2; }
done
systemctl start --no-block "acr-claw-ajan@$Z1.service" "acr-claw-ajan@$Z2.service"

# 1. İkisi aynı anda çalışır ve iç sınamalarını bitirir
for _ in $(seq 1 120); do
    [ -e "$CIKTI/$Z1/hazir" ] && [ -e "$CIKTI/$Z2/hazir" ] && break
    sleep 1
done
if systemctl is-active -q "acr-claw-ajan@$Z1.service" && systemctl is-active -q "acr-claw-ajan@$Z2.service" \
   && [ -e "$CIKTI/$Z1/hazir" ] && [ -e "$CIKTI/$Z2/hazir" ]; then ok "iki iş birimi aynı anda çalışıyor"; else ko "iki birim birlikte çalışmadı"; fi
for z in "$Z1" "$Z2"; do
    [ "$(systemctl show "acr-claw-ajan@$z.service" -p Slice --value)" = acr-claw-ajan.slice ] && ok "$z ortak dilimde (toplam sınır)" || ko "$z dilim dışında"
    [ "$(systemctl show "acr-claw-ajan@$z.service" -p User --value)" = claw ] && ok "$z claw ile koşuyor" || ko "$z claw değil"
done
[ "$(systemctl show acr-claw-ajan.slice -p MemoryMax --value)" != infinity ] && ok "dilimde toplam bellek sınırı var ($(systemctl show acr-claw-ajan.slice -p MemoryMax --value) bayt)" || ko "dilimde bellek sınırı yok"
[ "$(systemctl show acr-claw-ajan.slice -p CPUQuotaPerSecUSec --value)" != infinity ] && ok "dilimde toplam işlemci sınırı var" || ko "dilimde işlemci sınırı yok"

# 2. İç sınama sonuçları (her iş kendi çıktı klasörüne yazdı)
for z in "$Z1" "$Z2"; do
    echo "--- $z içeriden:"
    sed 's/^/  /' "$CIKTI/$z/sonuc.txt" || true
    grep -qE '^SONUÇ: [0-9]+ geçti, 0 kaldı$' "$CIKTI/$z/sonuc.txt" && ok "$z iç sınaması temiz" || ko "$z iç sınamasında kalan var"
done

# 3. Birini durdurmak ötekini etkilemez
pid2="$(systemctl show "acr-claw-ajan@$Z2.service" -p MainPID --value)"
systemctl stop "acr-claw-ajan@$Z1.service"
cg1="$(systemctl show "acr-claw-ajan@$Z1.service" -p ControlGroup --value)"
[ "$(systemctl is-active "acr-claw-ajan@$Z1.service" || true)" != active ] && { [ -z "$cg1" ] || [ ! -s "/sys/fs/cgroup$cg1/cgroup.procs" ]; } \
    && ok "durdurulan işin bütün süreçleri bitti" || ko "durdurulan işte süreç kaldı"
n1="$(cat "$CIKTI/$Z2/nabiz")"; sleep 3; n2="$(cat "$CIKTI/$Z2/nabiz")"
if systemctl is-active -q "acr-claw-ajan@$Z2.service" && [ "$(systemctl show "acr-claw-ajan@$Z2.service" -p MainPID --value)" = "$pid2" ] \
   && [ "$n2" != "$n1" ]; then ok "öteki iş durmadan sürüyor (aynı ana süreç, nabız ilerliyor)"; else ko "öteki iş etkilendi"; fi
systemctl stop "acr-claw-ajan@$Z2.service"
echo "SONUÇ: $g geçti, $k kaldı"
exit "$k"
