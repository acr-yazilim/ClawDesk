#!/bin/bash
# root: verilen sınama betiğini (ör. codex-kum.sh) Codex biriminin (acr-claw-codex@<ad>) GERÇEK kısıtları içinde bir kez
# koşturur (08.11.2026, Codex köprüsü). kos-ajan.sh'in Codex birimi eşidir. Birim normalde soketten bağlantı başına açılır;
# burada her çalıştırma kendi benzersiz örneğini açar (sinama_ öneki) ve /run altında geçici ek ayarla yalnız ExecStart'ı
# ve standart girdiyi değiştirir (oneshot, girdi boş). Öteki bütün kısıtlar birimin kendisidir. Çıkışta YALNIZ bu
# çalıştırmanın kurduğunu geri alır. Çıkış 0 = sınamanın bütün senaryoları geçti.
# Kullanım (VM'de, root): bash scripts/linux/sinama/kos-codex.sh codex-kum.sh
set -euo pipefail
K="$(cd "$(dirname "${BASH_SOURCE[0]}")" && pwd)"
BETIK="${1:-}"
case "$BETIK" in */*|"") echo "HATA: yalnız sinama/ içindeki betik adı" >&2; exit 2 ;; esac
[ -f "$K/$BETIK" ] || { echo "HATA: sınama betiği yok: $BETIK" >&2; exit 2; }
[ "$(id -u)" = 0 ] || { echo "HATA: root ile koşulmalı." >&2; exit 2; }
[ -f /etc/systemd/system/acr-claw-codex@.service ] || { echo "HATA: acr-claw-codex@.service kurulu değil (kur.sh)." >&2; exit 2; }
# Aynı anda tek kos-codex çalışır (kilit /run'da; root'a ait).
exec 9>/run/acr-claw-kos-codex.kilit
flock -n 9 || { echo "HATA: başka bir kos-codex.sh çalışıyor." >&2; exit 2; }
Z="sinama_$(od -An -N4 -tx1 /dev/urandom | tr -d ' \n')"; B="acr-claw-codex@$Z.service"
IC="/opt/acr-claw-sinama-codex-$Z.sh"; DROP="/run/systemd/system/$B.d"
# Denetimler temizlik tuzağından ÖNCE: var olan bir şey bu çalıştırmanın değildir, silinmez.
for v in "$IC" "$DROP"; do [ ! -e "$v" ] || { echo "HATA: zaten var: $v" >&2; exit 2; }; done
systemctl is-active -q "$B" && { echo "HATA: $B zaten çalışıyor." >&2; exit 2; }
KURULAN=(); BASLATTIM=0
temizle() {
    local hata=0
    if [ "$BASLATTIM" = 1 ]; then
        systemctl stop "$B" 2>/dev/null || hata=1
        systemctl reset-failed "$B" 2>/dev/null || true
    fi
    for v in ${KURULAN[@]+"${KURULAN[@]}"}; do rm -rf -- "$v" || hata=1; done
    systemctl daemon-reload || hata=1
    [ "$hata" = 0 ] || echo "UYARI: temizlik tam değil ($B); elle bak." >&2
}
trap temizle EXIT
trap 'exit 130' INT
trap 'exit 143' TERM
install -o root -g root -m 755 "$K/$BETIK" "$IC"; KURULAN+=("$IC")
install -d -m 755 "$DROP"; KURULAN+=("$DROP")
# RemainAfterExit: bitince de çalıştırma kimliği okunabilsin; günlük o kimlikle seçilir. Temizlik birimi durdurur.
printf '[Service]\nType=oneshot\nRemainAfterExit=yes\nExecStart=\nExecStart=/bin/bash %s\nStandardInput=null\nTimeoutStartSec=900\n' \
    "$IC" > "$DROP/zz-sinama.conf"
systemctl daemon-reload
systemctl show "$B" -p ExecStart --value | grep -q "$IC" || { echo "HATA: sınama birime yerleşmedi." >&2; exit 2; }
[ "$(systemctl show "$B" -p User --value)" = clawcodex ] || { echo "HATA: sınama birimi clawcodex değil." >&2; exit 2; }
T=$(date '+%Y-%m-%d %H:%M:%S')
set +e
BASLATTIM=1
systemctl start "$B"; rc=$?
set -e
IID=$(systemctl show "$B" -p InvocationID --value)
[ -n "$IID" ] || { echo "HATA: çalıştırma kimliği okunamadı." >&2; exit 2; }
gunluk=$(journalctl _SYSTEMD_INVOCATION_ID="$IID" --since "$T" -o cat --no-pager)
printf '%s\n' "$gunluk" | grep -E 'GEÇTİ|KALDI|SONUÇ' || true
[ "$(printf '%s\n' "$gunluk" | grep -cE '^SONUÇ: ')" = 1 ] && printf '%s\n' "$gunluk" | grep -qE '^SONUÇ: [0-9]+ geçti, 0 kaldı$' \
    || { echo "HATA: bu çalıştırmada tek ve başarılı sonuç satırı yok." >&2; rc=1; }
echo "Codex birimi ($Z) çıkışı: $rc"
exit "$rc"
