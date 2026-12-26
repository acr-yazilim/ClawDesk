#!/bin/bash
# root: icerde.sh'yi (ya da verilen sınama betiğini, ör. araclar.sh) acr-claw-runner biriminin GERÇEK kısıtları içinde bir kez koşturur, birimi her durumda (hata,
# Ctrl-C, SIGTERM dahil) eski hâline döndürür ve sonucu çıkış koduyla bildirir: 0 = bütün senaryolar geçti.
# Hazırlık adımı başarısızsa ya da icerde.sh bu çalıştırmada sonuç satırı yazmadıysa başarı SAYILMAZ.
set -euo pipefail
K="$(cd "$(dirname "${BASH_SOURCE[0]}")" && pwd)"
BETIK="${1:-icerde.sh}"
case "$BETIK" in */*|"") echo "HATA: yalnız sinama/ içindeki betik adı" >&2; exit 2 ;; esac
D=/etc/systemd/system/acr-claw-runner.service.d; B=acr-claw-runner.service
# Önkontroller temizlik tuzağından ÖNCE (Astra 08.11.2026): gerçek bir runner koşusu ya da başka bir kos.sh sürüyorsa hiçbir
# şeye dokunulmaz. Aynı anda tek kos.sh çalışır (kilit /run'da, root'a ait).
[ "$(id -u)" = 0 ] || { echo "HATA: root ile koşulmalı." >&2; exit 2; }
[ -f "$K/$BETIK" ] || { echo "HATA: sınama betiği yok: $BETIK" >&2; exit 2; }
exec 9>/run/acr-claw-kos.kilit
flock -n 9 || { echo "HATA: başka bir kos.sh çalışıyor." >&2; exit 2; }
case "$(systemctl show "$B" -p ActiveState --value)" in inactive|failed) ;; *) echo "HATA: $B şu an çalışıyor; sınama koşulmadı." >&2; exit 2 ;; esac
# Zamanlayıcı açıksa sınama sırasında gerçek bir koşu başlayabilir: sınama yalnız zamanlayıcı kapalıyken koşar.
systemctl is-active -q acr-claw-runner.timer && { echo "HATA: acr-claw-runner.timer açık; önce durdurun (sınama gerçek koşuyla yarışmasın)." >&2; exit 2; }
[ ! -e "$D/zz-sinama.conf" ] && [ ! -e /opt/acr-claw-sinama.sh ] || { echo "HATA: yarım kalmış sınama ayarı var; elle bak." >&2; exit 2; }
ONCEKI_IID=$(systemctl show "$B" -p InvocationID --value)
BASLATTIM=0
temizle() {
    # Birim yalnız bu çağrı başlattıysa durdurulur (RemainAfterExit: sınama birimi "active (exited)" kalır).
    if [ "$BASLATTIM" = 1 ]; then systemctl stop "$B" || echo "UYARI: $B durdurulamadı; elle bak." >&2; systemctl reset-failed "$B" 2>/dev/null || true; fi
    rm -f "$D/zz-sinama.conf" /opt/acr-claw-sinama.sh
    systemctl daemon-reload || true
}
trap temizle EXIT
trap 'exit 130' INT
trap 'exit 143' TERM
install -o root -g root -m 755 "$K/$BETIK" /opt/acr-claw-sinama.sh
mkdir -p "$D"
# RemainAfterExit: birim bitince de çalıştırma kimliği (InvocationID) okunabilsin; günlük o kimlikle seçilir.
printf '[Service]\nExecStart=\nExecStart=/bin/bash /opt/acr-claw-sinama.sh\nRemainAfterExit=yes\n' > "$D/zz-sinama.conf"
systemctl daemon-reload
[ "$(systemctl show "$B" -p ExecStart --value | grep -c acr-claw-sinama.sh)" = 1 ] \
    || { echo "HATA: sınama birime yerleşmedi." >&2; exit 2; }
T=$(date '+%Y-%m-%d %H:%M:%S')
set +e
BASLATTIM=1
systemctl start "$B"; rc=$?
set -e
# Günlük bu çalıştırmanın kimliğiyle seçilir (saniyelik --since önceki koşunun sonucunu da alabiliyordu; Astra 08.11.2026).
IID=$(systemctl show "$B" -p InvocationID --value)
[ -n "$IID" ] && [ "$IID" != "$ONCEKI_IID" ] || { echo "HATA: bu çalıştırmanın kimliği okunamadı." >&2; exit 2; }
gunluk=$(journalctl _SYSTEMD_INVOCATION_ID="$IID" --since "$T" -o cat --no-pager)
printf '%s\n' "$gunluk" | grep -E 'GEÇTİ|KALDI|SONUÇ|kullanıcı' || true
[ "$(printf '%s\n' "$gunluk" | grep -cE '^SONUÇ: ')" = 1 ] && printf '%s\n' "$gunluk" | grep -qE '^SONUÇ: [0-9]+ geçti, 0 kaldı$' \
    || { echo "HATA: bu çalıştırmada tek ve başarılı sonuç satırı yok." >&2; rc=1; }
for f in /tmp/acr-sinama-isaret /var/tmp/acr-sinama-isaret; do
    printf '%s dışarıdan görünüyor mu: ' "$f"; if [ -e "$f" ]; then echo EVET; rc=1; else echo hayır; fi
done
echo "birim çıkışı: $rc"
exit "$rc"
