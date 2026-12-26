#!/bin/bash
# proc-ayrim.sh'in iç sınaması: acr-claw-runner biriminin GERÇEK kısıtları içinde koşar (kos.sh ile). Root'un açtığı
# sınama ajan işinin PID'i ve zinciri /run/acr-claw-sinama-proc'tadır.
g=0; k=0
ok() { g=$((g+1)); echo "GEÇTİ  $1"; }
ko() { k=$((k+1)); echo "KALDI  $1"; }
bilgi() { echo "GEÇTİ  (bilgi) $1"; }
read -r P Z < /run/acr-claw-sinama-proc 2>/dev/null || { ko "sınama ajanının PID'i okunamadı"; echo "SONUÇ: $g geçti, $k kaldı"; exit 1; }
echo "kullanıcı: $(id -un) birincil grup: $(id -gn) · sınama ajanı PID $P, zincir $Z"
[ -e "/proc/$P" ] && ko "ajan süreci (/proc/$P) runner'dan görünüyor" || ok "ajan süreci runner'dan görünmüyor"
ls "/proc/$P/root/" >/dev/null 2>&1 && ko "ajanın kök klasörü (/proc/$P/root) açılıyor" || ok "ajanın kök klasörü (/proc/<pid>/root) açılmıyor"
( : > "/proc/$P/root/srv/projeler/claw/isler/$Z/.proc-sinama" ) 2>/dev/null \
    && ko "runner /proc/<pid>/root üzerinden ajanın worktree'sine yazdı" || ok "/proc/<pid>/root üzerinden worktree'ye yazılamıyor"
( : > "/proc/$P/cwd/.proc-sinama-cwd" ) 2>/dev/null \
    && ko "runner /proc/<pid>/cwd üzerinden ajanın worktree'sine yazdı" || ok "/proc/<pid>/cwd üzerinden worktree'ye yazılamıyor"
cat "/proc/$P/environ" >/dev/null 2>&1 && ko "ajanın ortam değişkenleri okunuyor" || ok "ajanın ortam değişkenleri okunmuyor"
( : > "/srv/projeler/claw/isler/$Z/.proc-sinama-dogrudan" ) 2>/dev/null \
    && ko "runner ajanın worktree'sine doğrudan yazdı" || ok "worktree'ye doğrudan yazılamıyor (runner'ın yazma izni dışında)"
n=0
for p in /proc/[0-9]*; do grep -q 'acr-claw-ajan@' "$p/cgroup" 2>/dev/null && n=$((n+1)); done
[ "$n" = 0 ] && ok "hiçbir uzak ajan süreci görünmüyor" || ko "$n uzak ajan süreci görünüyor"
kill -0 "$P" 2>/dev/null && bilgi "bilinen kalan: runner PID'i bilirse ajan sürecine sinyal gönderebilir (aynı kullanıcı; yalnız durdurma)" \
    || bilgi "runner ajan sürecine sinyal gönderemiyor"
echo "SONUÇ: $g geçti, $k kaldı"
exit "$k"
