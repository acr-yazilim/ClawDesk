#!/bin/bash
# root: runner birimi uzak ajan işine /proc üzerinden girebiliyor mu (08.11.2026, B2: ajan birimine ayrı birincil grup)?
# Bir sınama ajan işi açılır (acr-claw-ajan@sinama_<hex>; kendi worktree klasöründe bekler). Runner biriminin GERÇEK
# kısıtları içinde proc-ayrim-icerde.sh (kos.sh ile) o işin sürecini görmeye, /proc/<pid>/root ve cwd üzerinden
# worktree'sine yazmaya çalışır. Sonra root, worktree'de işaret dosyası oluşmadığını ayrıca doğrular.
# Çıkış 0 = runner ajan işine /proc'tan giremiyor. B2'den önce koşulursa bulguyu ölçer (KALDI satırları beklenir).
# Kullanım (VM'de, root; runner ve zamanlayıcısı boşta olmalı, kos.sh'in şartı): bash scripts/linux/sinama/proc-ayrim.sh
set -euo pipefail
K="$(cd "$(dirname "${BASH_SOURCE[0]}")" && pwd)"
[ "$(id -u)" = 0 ] || { echo "HATA: root ile koşulmalı." >&2; exit 2; }
exec 8>/run/acr-claw-proc-ayrim.kilit
flock -n 8 || { echo "HATA: başka bir proc-ayrim.sh çalışıyor." >&2; exit 2; }
Z="sinama_$(od -An -N4 -tx1 /dev/urandom | tr -d ' \n')"; B="acr-claw-ajan@$Z.service"
ISLER=/srv/projeler/claw/isler; CIKTI=/var/lib/acr-claw-ajan/cikti; IC="/opt/acr-claw-sinama-proc-$Z.sh"
DROP="/run/systemd/system/$B.d"; PIDF=/run/acr-claw-sinama-proc
for v in "$ISLER/$Z" "$CIKTI/$Z" "$IC" "$DROP" "$PIDF"; do [ ! -e "$v" ] || { echo "HATA: zaten var: $v" >&2; exit 2; }; done
KURULAN=(); BASLATTIM=0
temizle() {
    if [ "$BASLATTIM" = 1 ]; then systemctl stop "$B" 2>/dev/null || true; systemctl reset-failed "$B" 2>/dev/null || true; fi
    for v in ${KURULAN[@]+"${KURULAN[@]}"}; do rm -rf -- "$v" || true; done
    systemctl daemon-reload || true
}
trap temizle EXIT
trap 'exit 130' INT
trap 'exit 143' TERM
install -d -o claw -g claw -m 750 "$ISLER/$Z"; KURULAN+=("$ISLER/$Z")
install -d -o claw -g ajankopru -m 2750 "$CIKTI/$Z"; KURULAN+=("$CIKTI/$Z")
printf '#!/bin/bash\ncd "$KUM_KOK" && exec sleep 600\n' > "$IC"; chmod 755 "$IC"; KURULAN+=("$IC")
install -d -m 755 "$DROP"; KURULAN+=("$DROP")
printf '[Service]\nType=exec\nExecStart=\nExecStart=/bin/bash %s\nEnvironment=KUM_KOK=%s\nRuntimeMaxSec=900\n' "$IC" "$ISLER/$Z" \
    > "$DROP/zz-sinama.conf"
systemctl daemon-reload
BASLATTIM=1
systemctl start "$B"
P=""
# Birimin cgroup'undaki süreçlerden çalışma klasörü worktree olanı (PrivatePIDs'te ara süreç de olabilir).
for _ in $(seq 1 50); do
    cg="$(systemctl show -p ControlGroup --value "$B")"
    for q in $(cat "/sys/fs/cgroup$cg/cgroup.procs" 2>/dev/null); do
        [ "$(readlink "/proc/$q/cwd" 2>/dev/null)" = "$ISLER/$Z" ] && { P="$q"; break; }
    done
    [ -n "$P" ] && break
    sleep 0.2
done
[ -n "$P" ] || { echo "HATA: sınama ajanı başlamadı (worktree'de bekleyen süreç yok)." >&2; exit 2; }
echo "sınama ajanı: $B, PID $P, kullanıcı/grup $(ps -o user=,group= -p "$P" | tr -s ' ')"
printf '%s %s\n' "$P" "$Z" > "$PIDF"; chmod 644 "$PIDF"; KURULAN+=("$PIDF")
rc=0
bash "$K/kos.sh" proc-ayrim-icerde.sh || rc=$?
for f in .proc-sinama .proc-sinama-cwd; do
    if [ -e "$ISLER/$Z/$f" ]; then echo "KALDI  (root denetimi) runner ajanın worktree'sine yazdı: $ISLER/$Z/$f"; rc=1
    else echo "GEÇTİ  (root denetimi) ajanın worktree'sinde $f yok"; fi
done
echo "proc ayrımı çıkışı: $rc"
exit "$rc"
