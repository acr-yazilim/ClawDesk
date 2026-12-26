#!/bin/bash
# root: verilen sınama betiğini (ör. codex-kum.sh) bir uzak ajan biriminin (acr-claw-ajan@<zincir>) GERÇEK kısıtları içinde
# bir kez koşturur. kos.sh'in uzak ajan birimi eşidir (08.11.2026; Astra: "iki birimi ayrı sınayın"). Her çalıştırma kendi
# benzersiz sınama zincirini açar (gerçek işlerin adıyla çakışmaz: sinama_ öneki); klasörleri başlatıcının yaptığı gibi
# kurar (paralel.sh ile aynı), birimin ExecStart'ını /run altında geçici olarak değiştirir. Çıkışta YALNIZ bu çalıştırmanın
# kurduğunu geri alır. Sınama betiği yazılabilir klasörü KUM_KOK'tan alır.
# Çıkış 0 = sınamanın bütün senaryoları geçti. Kullanım (VM'de, root): bash scripts/linux/sinama/kos-ajan.sh codex-kum.sh
set -euo pipefail
K="$(cd "$(dirname "${BASH_SOURCE[0]}")" && pwd)"
BETIK="${1:-}"
case "$BETIK" in */*|"") echo "HATA: yalnız sinama/ içindeki betik adı" >&2; exit 2 ;; esac
[ -f "$K/$BETIK" ] || { echo "HATA: sınama betiği yok: $BETIK" >&2; exit 2; }
[ "$(id -u)" = 0 ] || { echo "HATA: root ile koşulmalı." >&2; exit 2; }
# Aynı anda tek kos-ajan çalışır (kilit /run'da; root'a ait).
exec 9>/run/acr-claw-kos-ajan.kilit
flock -n 9 || { echo "HATA: başka bir kos-ajan.sh çalışıyor." >&2; exit 2; }
Z="sinama_$(od -An -N4 -tx1 /dev/urandom | tr -d ' \n')"; B="acr-claw-ajan@$Z.service"
ISLER=/srv/projeler/claw/isler; CIKTI=/var/lib/acr-claw-ajan/cikti; IC="/opt/acr-claw-sinama-$Z.sh"
DROP="/run/systemd/system/$B.d"
# Denetimler temizlik tuzağından ÖNCE: var olan bir şey bu çalıştırmanın değildir, silinmez.
for v in "$ISLER/$Z" "$CIKTI/$Z" "$IC" "$DROP"; do [ ! -e "$v" ] || { echo "HATA: zaten var: $v" >&2; exit 2; }; done
systemctl is-active -q "$B" && { echo "HATA: $B zaten çalışıyor." >&2; exit 2; }
KURULAN=(); BASLATTIM=0
temizle() {
    local hata=0
    if [ "$BASLATTIM" = 1 ]; then
        systemctl stop "$B" 2>/dev/null || hata=1
        systemctl reset-failed "$B" 2>/dev/null || true   # durdurulan sınama birimi "failed" kalmasın
    fi
    for v in ${KURULAN[@]+"${KURULAN[@]}"}; do rm -rf -- "$v" || hata=1; done
    systemctl daemon-reload || hata=1
    [ "$hata" = 0 ] || echo "UYARI: temizlik tam değil ($B); elle bak." >&2
}
trap temizle EXIT
trap 'exit 130' INT
trap 'exit 143' TERM
install -d -o claw -g claw -m 750 "$ISLER/$Z"; KURULAN+=("$ISLER/$Z")
install -d -o claw -g ajankopru -m 2750 "$CIKTI/$Z"; KURULAN+=("$CIKTI/$Z")
install -o root -g root -m 755 "$K/$BETIK" "$IC"; KURULAN+=("$IC")
install -d -m 755 "$DROP"; KURULAN+=("$DROP")
# Birim Type=exec'tir; sınama bitene kadar beklemek için burada oneshot olur. RemainAfterExit: bitince de çalıştırma
# kimliği (InvocationID) okunabilsin; günlük o kimlikle seçilir. Temizlik birimi durdurur.
printf '[Service]\nType=oneshot\nRemainAfterExit=yes\nExecStart=\nExecStart=/bin/bash %s\nEnvironment=KUM_KOK=%s\nTimeoutStartSec=900\n' "$IC" "$ISLER/$Z" \
    > "$DROP/zz-sinama.conf"
systemctl daemon-reload
systemctl show "$B" -p ExecStart --value | grep -q "$IC" || { echo "HATA: sınama birime yerleşmedi." >&2; exit 2; }
T=$(date '+%Y-%m-%d %H:%M:%S')
set +e
BASLATTIM=1
systemctl start "$B"; rc=$?
set -e
# Günlük bu çalıştırmanın kimliğiyle seçilir; tek ve başarılı bir sonuç satırı beklenir.
IID=$(systemctl show "$B" -p InvocationID --value)
[ -n "$IID" ] || { echo "HATA: çalıştırma kimliği okunamadı." >&2; exit 2; }
gunluk=$(journalctl _SYSTEMD_INVOCATION_ID="$IID" --since "$T" -o cat --no-pager)
printf '%s\n' "$gunluk" | grep -E 'GEÇTİ|KALDI|SONUÇ' || true
[ "$(printf '%s\n' "$gunluk" | grep -cE '^SONUÇ: ')" = 1 ] && printf '%s\n' "$gunluk" | grep -qE '^SONUÇ: [0-9]+ geçti, 0 kaldı$' \
    || { echo "HATA: bu çalıştırmada tek ve başarılı sonuç satırı yok." >&2; rc=1; }
echo "birim ($Z) çıkışı: $rc"
exit "$rc"
