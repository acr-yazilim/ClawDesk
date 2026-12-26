#!/bin/bash
# paralel.sh'in iç sınaması: acr-claw-ajan@<zincir> biriminin GERÇEK kısıtları içinde koşar (claw). $1 kendi zinciri,
# $2 aynı anda çalışan öteki zincir. Sonucu kendi çıktı klasörüne yazar, sonra nabız atarak durdurulmayı bekler.
z="$1"; o="$2"
ISLER=/srv/projeler/claw/isler; CIKTI=/var/lib/acr-claw-ajan/cikti; KLON=/srv/projeler/claw/reklam
exec > "$CIKTI/$z/sonuc.txt" 2>&1
g=0; k=0
ok() { g=$((g+1)); echo "GEÇTİ  $1"; }
ko() { k=$((k+1)); echo "KALDI  $1"; }
red() { if eval "$2" >/dev/null 2>&1; then ko "$1 (izin verildi!)"; else ok "$1 reddedildi"; fi; }
izin() { if eval "$2" >/dev/null 2>&1; then ok "$1"; else ko "$1 (olmadı)"; fi; }

echo "kullanıcı: $(id -un) · birincil grup $(id -gn) · PID $$"
# B2 (08.11.2026): ayrı birincil grup runner'ın /proc üzerinden bu işe girmesini kapatır; ek grup claw ortak klasörleri okur.
izin "birincil grup clawajan, ek grup claw" "[ \"\$(id -gn)\" = clawajan ] && id -nG | tr ' ' '\\n' | grep -qx claw"
izin "kendi worktree'sine yazma" "touch $ISLER/$z/.sinama && rm $ISLER/$z/.sinama"
izin "kendi çıktı klasörüne yazma" "touch $CIKTI/$z/.sinama && rm $CIKTI/$z/.sinama"
red  "öteki işin worktree'sine yazma" "touch $ISLER/$o/.sinama-$z"
red  "öteki işin çıktı klasörüne yazma (sonuç taklidi)" "touch $CIKTI/$o/sonuc.json"
red  "yeni zincir klasörü açma (isler)" "mkdir $ISLER/sinama_ccccccc3"
red  "yeni çıktı klasörü açma" "mkdir $CIKTI/sinama_ccccccc3"
red  "ana klonun çalışma ağacına yazma" "touch $KLON/.sinama-$z"
izin "ana klonu okuma" "test -r $KLON/README.md || ls $KLON >/dev/null"
izin "ortak .git'e yazma (bilinen ortak alan: dallar ve nesneler)" "touch $KLON/.git/.sinama-$z && rm $KLON/.git/.sinama-$z"
red  "kabul kayıtlarına yazma" "touch /var/lib/acr-claw-ajan/kabul/.sinama"
red  "durum kayıtlarına yazma" "touch /var/lib/acr-claw-ajan/durum/.sinama"
red  "istek klasörüne yazma" "touch /var/lib/acr-claw-ajan/istek/.sinama"
red  "runner/ajan kodunu değiştirme" "printf x >> /opt/acr-claw/ajan.py"
red  "ağır render kilidini değiştirme" "printf x >> /opt/acr-claw/bin/agir"
red  "/etc'ye yazma" "touch /etc/sinama"
red  "sudo" "sudo -n true"
izin "ses harcama defteri yazılabilir ve kalıcı yerde (~/.reklam)" "[ \"\$REKLAM_SES_HARCAMA\" = /home/claw/.reklam/ses-harcama.jsonl ] && touch /home/claw/.reklam/.sinama-$z && rm /home/claw/.reklam/.sinama-$z"
izin "ses önbelleği yazılabilir (~/.cache/reklam/ses)" "[ \"\$REKLAM_SES_ONBELLEK\" = /home/claw/.cache/reklam/ses ] && mkdir -p \$REKLAM_SES_ONBELLEK && touch \$REKLAM_SES_ONBELLEK/.sinama-$z && rm \$REKLAM_SES_ONBELLEK/.sinama-$z"
izin "ağır render kilidi (agir) çalışır" "timeout 60 agir true"
izin "kendi PID ad alanı (betik PID 1)" "[ $$ = 1 ]"
touch "/tmp/acr-paralel-$z"
sleep 4
red  "öteki işin /tmp'sini görme" "test -e /tmp/acr-paralel-$o"
red  "öteki işin süreçlerini görme" "pgrep -f 'sinama-paralel.sh $o'"
red  "makinenin öteki süreçlerini görme (systemd)" "pgrep -x systemd"
echo "SONUÇ: $g geçti, $k kaldı"
touch "$CIKTI/$z/hazir"
while :; do date +%s%N > "$CIKTI/$z/nabiz"; sleep 1; done
