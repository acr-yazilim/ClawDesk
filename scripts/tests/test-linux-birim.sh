#!/bin/bash
# =============================================================================
# ACR-Claw — Linux runner birimi ve kur.sh için bekçi testleri (07.11.2026, Astra bulguları)
# Statik: birimdeki koruma satırları silinirse, kur.sh yeniden ortak ağaca ACL verirse ya da root claw'ın evine
# yazarsa kırmızı yanar. Gerçek davranış VM'de ayrıca denenir (docs/SUNUCU-GELISTIRME-ALANI.md).
# Kullanım:  bash scripts/tests/test-linux-birim.sh
# =============================================================================
set -uo pipefail
SCRIPT_DIR="$(cd "$(dirname "${BASH_SOURCE[0]}")" && pwd)"
L="$SCRIPT_DIR/../linux"
BIRIM="$L/acr-claw-runner.service"; SERT="$L/sertlik.conf"; AJAN="$L/ajan/acr-claw-ajan@.service"; KUR="$L/kur.sh"
CODEX="$L/acr-claw-codex@.service"; SOKET="$L/acr-claw-codex.socket"
# Ortak kısıtlar sertlik.conf'ta (iki birime aynen kurulur); birimlere özgü satırlar kendi dosyalarında.
TUM="$(mktemp)"; trap 'rm -f "$TUM"' EXIT; cat "$BIRIM" "$SERT" > "$TUM"
PASS=0; FAIL=0
ok() { PASS=$((PASS + 1)); printf '  \033[32m✓\033[0m %s\n' "$1"; }
ko() { FAIL=$((FAIL + 1)); printf '  \033[31m✗\033[0m %s\n' "$1"; }
satir_var() { grep -qxF "$1" "${2:-$TUM}" && ok "${3:-birimde}: $1" || ko "${3:-birimde} yok: $1"; }
satir_yok() { grep -qE "$1" "$2" && ko "$3" || ok "$3"; }

echo "=== Linux runner birimi ve kur.sh bekçisi ==="
for s in "User=claw" "ExecStart=/bin/bash /opt/acr-claw/mac.sh" "KillMode=control-group" "ProtectSystem=strict" \
         "ProtectHome=tmpfs" "BindPaths=/home/claw/.claude-runner /home/claw/scripts -/home/claw/.cache -/home/claw/.npm -/home/claw/.reklam" \
         "BindReadOnlyPaths=-/home/claw/.ssh -/home/claw/.gitconfig" "ReadOnlyPaths=/opt/acr-claw" \
         "BindReadOnlyPaths=/opt/acr-claw/claude-yonetimli.json:/etc/claude-code/managed-settings.json" \
         'Environment="ACR_CLAW_GUARD_PYTHON=/usr/bin/python3 -I"' "RestrictNamespaces=user pid net" \
         "SystemCallFilter=@system-service chroot" "PrivateTmp=yes" "PrivateDevices=yes" \
         "NoNewPrivileges=yes" "CapabilityBoundingSet=" "RestrictSUIDSGID=yes" "ReadWritePaths=/run/acr-claw" \
         "Environment=ACR_CLAW_LOCK_ROOT=/run/acr-claw/locks" \
         "Environment=ACR_CLAW_LOCK_FILE=/run/acr-claw/genel.lock" "Environment=CLAUDE_RUNNER_YOLU=/opt/acr-claw/claude/claude" \
         "Environment=DISABLE_AUTOUPDATER=1" "EnvironmentFile=-/etc/acr-claw/ortam.env" \
         "Environment=PATH=/opt/acr-claw/bin:/opt/acr-claw/claude:/usr/local/bin:/usr/bin:/bin" \
         "InaccessiblePaths=/opt/acr-claw/codex /var/lib/acr-claw-codex"; do
    satir_var "$s"
done
satir_yok '^KillMode=process' "$TUM" "birimde KillMode=process yok"
# Codex köprüsü (08.11.2026): Claude birimleri eski sertlikte; Codex yalnız kendi biriminde, köprüden.
satir_yok '^(RestrictNamespaces|SystemCallFilter)=.*(mnt|ipc|uts|cgroup|mount|pivot_root)' "$SERT" "Claude birimlerinde bağlama ad alanı ve mount çağrıları kapalı"
satir_yok '^(Environment=PATH=.*/opt/acr-claw/codex/bin|Environment=CODEX_HOME|BindPaths=.*\.codex)' "$SERT" "Claude birimlerinde gerçek Codex, CODEX_HOME ve ~/.codex yok"
satir_yok '^RuntimeDirectory' "$SERT" "kilit klasörü RuntimeDirectory değil (gruplar farklı; tmpfiles kurar)"
satir_yok '^Group=' "$SERT" "ortak sertlik grup yazmaz (drop-in birim dosyasındaki grubu ezerdi)"
satir_var "d /run/acr-claw 0700 claw claw -" "$L/acr-claw-tmpfiles.conf" "tmpfiles'ta"
satir_yok 'codex exec .*(-s|--sandbox) danger-full-access' "$L/istem-reklam-gelistirme.md" "ajan talimatı Codex'i tam erişimle çağırmaz"
satir_yok 'codex exec .*(-s|--sandbox) danger-full-access' "$L/sinama/codex.sh" "Codex sınaması tam erişimle çağırmaz"
grep -qF "codex sandbox -c 'sandbox_mode=\"workspace-write\"'" "$L/sinama/codex-kum.sh" && ok "kum havuzu sınaması Codex'in kum havuzunu workspace-write ile doğrudan çağırır" \
  || ko "kum havuzu sınaması Codex'in kum havuzunu workspace-write ile çağırmıyor"
# Codex birimi: ayrı kullanıcı, kum havuzu izni yalnız burada, dosya görünümü dar, ortam.env yok.
for s in "User=clawcodex" "Group=clawcodex" "SupplementaryGroups=claw clawajan" \
         "ExecStart=/usr/bin/python3 -I /opt/acr-claw/codex-kopru.py hizmet" "StandardInput=socket" \
         "Slice=acr-claw-codex.slice" "Environment=CODEX_HOME=/var/lib/acr-claw-codex/ev/.codex" \
         "Environment=PATH=/opt/acr-claw/codex/guncel/bin:/usr/local/bin:/usr/bin:/bin" "ProtectSystem=strict" "ProtectHome=yes" \
         "ReadWritePaths=/var/lib/acr-claw-codex/ev" "TemporaryFileSystem=/srv:ro" "BindReadOnlyPaths=/srv/projeler/claw" \
         "InaccessiblePaths=-/var/lib/acr-claw-ajan -/var/lib/acr-claw-ajan-ev -/etc/acr-claw -/run/acr-claw -/run/acr-claw-codex" \
         "PrivateTmp=yes" "PrivatePIDs=yes" "PrivateDevices=yes" "NoNewPrivileges=yes" "CapabilityBoundingSet=" \
         "ProtectProc=invisible" "RestrictNamespaces=user pid net mnt ipc uts cgroup" \
         "SystemCallFilter=@system-service chroot mount umount2 pivot_root" "SystemCallErrorNumber=EPERM" "RuntimeMaxSec=3h" \
         "MemoryMax=8G" "UMask=0077"; do
    satir_var "$s" "$CODEX" "Codex biriminde"
done
satir_yok '^EnvironmentFile=' "$CODEX" "Codex birimine ortam.env (araç anahtarları) verilmez"
satir_yok '^(ReadWritePaths|BindPaths)=.*/srv' "$CODEX" "Codex birimi proje alanına yazamaz"
satir_yok '^ExecStartPre=' "$CODEX" "Codex biriminde ExecStartPre yok (standart girdi sokettir; root reddi hizmette)"
grep -q 'if os.getuid() == 0:' "$L/codex-kopru.py" && ok "köprü hizmeti root olarak koşmayı reddeder" || ko "köprü hizmetinde root reddi yok"
grep -q 'gelen != beklenen' "$L/codex-kopru.py" && grep -q 'SO_PEERCRED' "$L/codex-kopru.py" && ok "köprü hizmeti bağlananın claw olduğunu denetler" || ko "köprüde bağlanan denetimi yok"
for s in "ListenStream=/run/acr-claw-codex/kopru.sock" "SocketUser=root" "SocketGroup=claw" "SocketMode=0660" "Accept=yes" "MaxConnections=6"; do
    satir_var "$s" "$SOKET" "Codex soketinde"
done
satir_var "MemoryMax=24G" "$L/acr-claw-codex.slice" "Codex diliminde"
satir_var 'exec /usr/bin/python3 -I /opt/acr-claw/codex-kopru.py istemci "$@"' "$L/codex-istemci.sh" "codex istemcisinde"
satir_yok '^PrivateTmp=no' "$TUM" "birimde PrivateTmp=no yok"
satir_yok '^(ExecStart|Environment)=.*/home/claw/(scripts|\.local)' "$TUM" "birim kodu claw'ın yazabildiği yerden çalıştırmaz"
satir_yok '^BindPaths=(.* )?/home/claw( |$)' "$TUM" "birim claw'ın evinin tamamını yazılabilir bağlamaz"
satir_yok '^BindPaths=.*\.(ssh|bashrc|profile|local)' "$TUM" "birim .ssh, kabuk dosyaları ve ~/.local'i yazılabilir bağlamaz"
# Uzak ajan birimi: ortak sertliği kullanır, kendine özgü yalnız iş klasörü yazılabilir; kur.sh iki birime de kurar.
satir_var "ExecStart=/usr/bin/python3 -I /opt/acr-claw/ajan.py calistir %i" "$AJAN" "ajan biriminde"
# B2 (08.11.2026): ajan ayrı birincil grupla koşar; runner'ın /proc/<pid>/root üzerinden girişi kapanır.
satir_var "Group=clawajan" "$AJAN" "ajan biriminde"
satir_var "SupplementaryGroups=claw" "$AJAN" "ajan biriminde"
satir_var "Group=claw" "$BIRIM" "runner biriminde"
# Paralel düzen (08.11.2026): birim yalnız KENDİ zincirinin çıktı klasörüne ve worktree'sine yazar; kendi PID ad alanında;
# bütün işler ortak dilimde (toplam sınır).
satir_var "ReadWritePaths=-/var/lib/acr-claw-ajan/cikti/%i" "$AJAN" "ajan biriminde"
satir_var "ReadWritePaths=-/srv/projeler/claw/isler/%i" "$AJAN" "ajan biriminde"
satir_var "PrivatePIDs=yes" "$AJAN" "ajan biriminde"
satir_var "Slice=acr-claw-ajan.slice" "$AJAN" "ajan biriminde"
satir_yok '^ReadWritePaths=[^%]*/(cikti|isler)/?$' "$AJAN" "ajan birimi bütün çıktı ya da iş klasörlerine yazamaz (yalnız %i)"
satir_var "MemoryMax=64G" "$L/ajan/acr-claw-ajan.slice" "ajan diliminde"
satir_var "CPUQuota=2800%" "$L/ajan/acr-claw-ajan.slice" "ajan diliminde"
grep -q 'projeler_conf /.git' "$KUR" && ok "kur.sh ajan birimine ana klondan yalnız .git iznini verir" || ko "kur.sh ajan birimine klonun tamamını veriyor"
grep -q 'acr-claw-ajan@$ad.service.d/klon.conf' "$L/ajan/kur-ajan.sh" && ok "eski düzenin birimi (zincir = proje) klon iznini kendi drop-in'inden alır" || ko "eski düzen birimine klon izni yok"
grep -q 'zincir birimi ana klonun tamamına yazabiliyor' "$L/ajan/kur-ajan.sh" && ok "kur-ajan.sh yeni zincir biriminin klona yazamadığını doğrular" || ko "kur-ajan.sh klon izni denetimi yok"
satir_var "KillMode=control-group" "$AJAN" "ajan biriminde"
satir_yok '^(ProtectSystem|BindPaths|CapabilityBoundingSet)=' "$AJAN" "ajan birimi ortak kısıtları kendisi yazmaz (tek kaynak sertlik.conf)"
satir_yok '^(ProtectSystem|BindPaths|CapabilityBoundingSet)=' "$BIRIM" "runner birimi ortak kısıtları kendisi yazmaz (tek kaynak sertlik.conf)"
# Drop-in eksik kalsa da root koşmasın: kullanıcı ve root reddi iki birimin KENDİ dosyasında da var
for b in "$BIRIM" "$AJAN"; do
    satir_var "User=claw" "$b" "$(basename "$b")"
    satir_var "ExecStartPre=/bin/sh -c 'test \"\$(id -u)\" -ne 0'" "$b" "$(basename "$b")"
done
grep -q 'if os.getuid() == 0:' "$L/ajan/ajan.py" && ok "çalıştırıcı root olarak koşmayı reddeder" || ko "çalıştırıcıda root reddi yok"
d_satir=$(grep -n 'sertlik.conf" "$BIRIM_DIZIN/$b.d/sertlik.conf"' "$KUR" | head -1 | cut -d: -f1)
u_satir=$(grep -n 'acr-claw-runner.service" "$BIRIM_DIZIN/acr-claw-runner.service"' "$KUR" | head -1 | cut -d: -f1)
[ -n "$d_satir" ] && [ -n "$u_satir" ] && [ "$d_satir" -lt "$u_satir" ] && ok "kur.sh drop-in'leri birim dosyalarından ÖNCE kurar" || ko "kur.sh kurulum sırası yanlış"
grep -q 'User=claw Group=clawajan SupplementaryGroups=claw ProtectSystem=strict NoNewPrivileges=yes PrivatePIDs=yes' "$L/ajan/kur-ajan.sh" && ok "kur-ajan.sh izleyiciyi açmadan önce birim kısıtlarını (grup dahil) doğrular" || ko "kur-ajan.sh kısıt doğrulaması yok"
grep -q 'usermod -aG claw,clawajan' "$L/ajan/kur-ajan.sh" && ok "köprü kullanıcısı ajanın dosyalarını okur (claw, clawajan)" || ko "ajankopru clawajan grubunda değil"
grep -q 'User=clawcodex Group=clawcodex PrivatePIDs=yes ProtectSystem=strict ProtectHome=yes' "$KUR" && grep -q 'systemctl restart acr-claw-codex.socket' "$KUR" \
  && [ "$(grep -n 'User=clawcodex Group=clawcodex' "$KUR" | head -1 | cut -d: -f1)" -lt "$(grep -n 'systemctl restart acr-claw-codex.socket' "$KUR" | head -1 | cut -d: -f1)" ] \
  && ok "kur.sh Codex biriminin kısıtlarını doğrulamadan soketi açmaz" || ko "kur.sh Codex birimi doğrulaması yok ya da sırası yanlış"
grep -q "grep -qwE 'mnt|no'" "$KUR" && grep -q 'ad alanı kısıtı okunamadı; köprü açılmadı' "$KUR" \
  && ok "kur.sh Claude birimlerinde bağlama ad alanının kapalı olduğunu doğrular (sorgu hatası geçmez)" || ko "kur.sh ad alanı doğrulaması yok ya da hatayı geçiriyor"
grep -q 'yarım kalmış Codex çevrimi okunamadı' "$KUR" && ok "kur.sh yarım çevrimin içeriğini okuyamazsa hiçbir şey silmez" || ko "kur.sh okuma hatasında kurulumu silebilir"
grep -q 'runuser -u "$KULLANICI" -- cat "$ESKI_OTURUM" | runuser -u "$KODEX"' "$KUR" && ok "Codex oturumu claw okur, clawcodex yazar (root iki eve de yazmaz)" || ko "oturum taşıma root yazımı içeriyor olabilir"
for g in sudo docker claw clawajan; do grep -q "for g in .*$g" "$KUR" && ok "kur.sh clawcodex için $g grubunu reddeder" || ko "kur.sh clawcodex $g denetimi yok"; done
for f in codex-kopru.py codex-kopru.json; do grep -q "kopyala \"\$KAYNAK/linux/$f\"" "$KUR" && ok "kur.sh $f'yi kurar" || ko "kur.sh $f'yi kurmuyor"; done
grep -q 'kopyala "$KAYNAK/linux/codex-istemci.sh" "$KOD/bin/codex"' "$KUR" && ok "kur.sh köprü istemcisini PATH'teki codex olarak kurar" || ko "kur.sh codex istemcisini kurmuyor"
# Astra 1. tur (08.11.2026): kurulum eski kısıtlarla süren birim varken hiçbir şeye dokunmaz; soket kurulum boyunca kapalı.
c_satir=$(grep -n '^if ! liste="$(systemctl list-units' "$KUR" | head -1 | cut -d: -f1)
k_satir=$(grep -n 'kopyala "$KAYNAK/mac.sh"' "$KUR" | head -1 | cut -d: -f1)
[ -n "$c_satir" ] && [ -n "$k_satir" ] && [ "$c_satir" -lt "$k_satir" ] && grep -q "'acr-claw-ajan@\*.service' 'acr-claw-codex@\*.service'" "$KUR" \
  && ok "kur.sh süren runner/ajan/Codex birimi varken kod kopyalamadan durur" || ko "kur.sh süren birim denetimi yok ya da geç"
s_satir=$(grep -n '^kapat acr-claw-codex.socket SOKET_ACIKTI' "$KUR" | head -1 | cut -d: -f1)
[ -n "$s_satir" ] && [ "$s_satir" -lt "$k_satir" ] && ok "kur.sh Codex soketini kurulumun başında kapatır" || ko "kur.sh soketi başta kapatmıyor"
grep -q 'runuser -u "$KULLANICI" -- chmod go= -- "$f"' "$KUR" && grep -q 'grubun okuyabildiği hassas dosya kaldı' "$KUR" \
  && ok "kur.sh eski CLAUDE.md/.env izinlerini claw olarak daraltır ve kalanı varsa soketi açmaz" || ko "kur.sh hassas dosya izni denetimi yok"
# Astra 2. tur: başlama yolları önce kapanır (soket, zamanlayıcı, bakım), başlatıcı turu beklenir, sonra süren birim aranır.
sk=$(grep -n '^kapat acr-claw-codex.socket SOKET_ACIKTI' "$KUR" | head -1 | cut -d: -f1)
zk=$(grep -n '^kapat acr-claw-runner.timer ZAMANLAYICI_ACIKTI' "$KUR" | head -1 | cut -d: -f1)
bk=$(grep -n 'ActiveState --value acr-claw-ajan-baslatici.service' "$KUR" | head -1 | cut -d: -f1)
[ -n "$sk" ] && [ -n "$zk" ] && [ -n "$bk" ] && [ "$sk" -lt "$c_satir" ] && [ "$zk" -lt "$c_satir" ] && [ "$bk" -lt "$c_satir" ] \
  && ok "kur.sh soketi ve zamanlayıcıyı kapatıp başlatıcı turunu bekledikten SONRA süren birimi arar" || ko "kur.sh başlangıç sırası yarışa açık"
grep -q 'geri_ac; echo "HATA: birimler listelenemedi' "$KUR" && ok "kur.sh birim listesi okunamazsa kurulmaz (hata yutulmaz)" || ko "kur.sh liste hatasını yutuyor"
grep -q 'install -d -o root -g root -m 755 "$KOD/codex" "$KOD/codex/surumler"' "$KUR" && ok "kur.sh Codex klasörünü her zaman açar (gizleme isteğe bağlı değil)" || ko "kur.sh Codex klasörünü açmıyor"
grep -q 'hassas adlı sembolik bağ var' "$KUR" && ok "kur.sh hassas adlı sembolik bağda durur" || ko "kur.sh hassas bağ denetimi yok"
# Astra 3. tur: sürüm kilidi — hizmet Codex'i paylaşımlı kilitle koşturur, codex-kur.sh sürümleri özel kilitle değiştirir.
grep -q 'flock -n -x 8 || {' "$L/codex-kur.sh" && grep -q 'exit 4; }' "$L/codex-kur.sh" && grep -q 'fcntl.LOCK_SH | fcntl.LOCK_NB' "$L/codex-kopru.py" \
  && grep -q 'kilit_fd = surum_kilidi(kilit, KILIT_BEKLEME)' "$L/codex-kopru.py" \
  && ok "Codex sürüm kilidi: kurulum özel, istek paylaşımlı kilitle (kurulum Codex'in dosyalarını çalışırken değiştirmez)" || ko "sürüm kilidi yok"
grep -q 'düzeni kur.sh çevirir' "$L/codex-kur.sh" && grep -q 'Codex yeni düzene çevrildi' "$KUR" \
  && ok "eski Codex düzenini yalnız kur.sh, kurulum penceresinde çevirir (codex-kur.sh eski düzende durur)" || ko "düzen çevrimi korumalı pencerede değil"
grep -q 'zaten kurulu; yalnız etkin sürüm bağı yenilenir' "$L/codex-kur.sh" && ok "codex-kur.sh sağlam aynı sürümü yeniden kopyalamaz" || ko "codex-kur.sh aynı sürümü yeniden kopyalıyor"
grep -q 'install -o root -g root -m 644 /dev/null "$KOD/codex/.kilit"' "$KUR" && ok "kur.sh sürüm kilidi dosyasını kurar" || ko "kur.sh sürüm kilidi dosyasını kurmuyor"
grep -q 'if \[ "$krc" = 4 \]; then' "$L/codex-guncel.sh" && ok "codex-guncel.sh kilitle ertelenen kurulumu ertelenme sayar" || ko "codex-guncel.sh 4'ü bilmiyor"
grep -q 'basl_bitti' "$KUR" && grep -q "başlatıcısının turu bitmedi ya da durumu okunamadı" "$KUR" \
  && ok "kur.sh başlatıcı turunun bittiğini doğrulayamazsa kurmaz" || ko "kur.sh başlatıcı beklemesi süre dolunca sürüyor"
zs=$(grep -n 'elif \[ "$ZAMANLAYICI_ACIKTI" = 1 \]; then systemctl start acr-claw-runner.timer' "$KUR" | head -1 | cut -d: -f1)
so=$(grep -n 'systemctl is-active -q acr-claw-codex.socket || { echo "HATA: Codex soketi açılmadı.' "$KUR" | head -1 | cut -d: -f1)
[ -n "$zs" ] && [ -n "$so" ] && [ "$zs" -gt "$so" ] && ok "kur.sh runner zamanlayıcısını doğrulamalar ve soket açıldıktan SONRA açar" || ko "kur.sh zamanlayıcıyı erken açıyor"
grep -q 'local h=0' "$KUR" && grep -q 'eski hâle dönüş tam değil' "$KUR" && ok "kur.sh geri alma her adımı dener, hatayı bildirir" || ko "kur.sh geri alması yarım kalabilir"
# Astra 4. tur: durum sorgusu hatası "kapalı" sayılmaz; çevrim kesintiye dayanıklı; yarım düzen soketi açmaz.
grep -q 'durum_oku() { local st; st="$(systemctl show -p ActiveState --value "$1" 2>/dev/null)" || return 1' "$KUR" \
  && grep -q 'case "$st" in inactive|failed) return 0 ;; esac' "$KUR" && ! grep -q 'is-active -q acr-claw-codex.socket 2>/dev/null; then' "$KUR" \
  && ok "kur.sh yalnız açıkça kapalı (inactive/failed) durumu kabul eder; sorgu hatasında kurmaz" || ko "kur.sh sorgu hatasını kapalı sayabilir"
grep -q 'hz="$KOD/.codex-yeni.$$"' "$KUR" && grep -q 'yarım kalan Codex düzen çevrimi tamamlandı' "$KUR" && grep -q 'etkin sürüm bağı (guncel) yok ya da bozuk' "$KUR" \
  && ok "kur.sh Codex düzen çevrimini tek mv ile yapar, yarım kalanı tamamlar, bozuk düzende durur" || ko "kur.sh çevrimi kesintiye dayanıksız"
# Codex'in klasörü sabit, etkin sürüm bağla değişir: Claude birimlerindeki gizleme güncellemede delinmez.
grep -q 'mv -Tf "$H/.guncel.yeni" "$H/guncel"' "$L/codex-kur.sh" && ! grep -qE '^[^#]*mv "\$H" "\$H\.(yeni|eski)"' "$L/codex-kur.sh" \
  && ok "codex-kur.sh sabit klasörü yeniden adlandırmaz; etkin sürümü bağla atomik değiştirir" || ko "codex-kur.sh klasörü mv ile değiştiriyor"
grep -q 'CODEX = "/opt/acr-claw/codex/guncel/bin/codex"' "$L/codex-kopru.py" && grep -q 'CODEX="$KOD/codex/guncel/bin/codex"' "$L/codex-guncel.sh" \
  && ok "köprü ve güncellik denetimi etkin sürüm bağını kullanır" || ko "Codex yolu eski düzende"
grep -q 'guvenilir_proje_var((ortam or os.environ).get("CODEX_HOME"' "$L/codex-kopru.py" \
  && ok "köprü, Codex ayarında güvenilir proje varsa reddeder (proje .codex ayarı yüklenmesin)" || ko "güvenilir proje denetimi yok"
for f in codex.sh codex-kopru.sh; do
    grep -q "grep -qE '^Logged in'" "$L/sinama/$f" && ! grep -q 'grep -qi "logged in"' "$L/sinama/$f" \
      && ok "sinama/$f 'Not logged in'i oturum açık saymaz" || ko "sinama/$f oturum denetimi gevşek"
done
grep -q 'for b in acr-claw-runner.service acr-claw-ajan@.service' "$KUR" && grep -q 'sertlik.conf" "$BIRIM_DIZIN/$b.d/sertlik.conf"' "$KUR" \
  && ok "kur.sh ortak sertliği iki birime de kurar" || ko "kur.sh sertlik.conf'u iki birime kurmuyor"
satir_yok '^\s*install -m 644 [^ ]+ "\$BIRIM_DIZIN' "$KUR" "kur.sh birim dosyalarını yerinde yazmaz (atomik yerleştirme)"
grep -q 'kabul/.bakim' "$KUR" && grep -q 'rm -f "$KOK/kabul/.bakim"' "$L/ajan/kur-ajan.sh" && ! grep -q 'systemctl stop acr-claw-ajan-baslatici' "$KUR" \
  && ok "kurulum yeni iş kabulünü bakım işaretiyle kapatır; başlatıcı (durdurma) çalışır" || ko "kurulum bakım işareti yok ya da başlatıcıyı durduruyor"
grep -q '_kum_tamam()' "$L/ajan/ajan.py" && ok "çalıştırıcı birim kısıtları eksikse işi başlatmaz" || ko "çalıştırıcıda kum denetimi yok"
satir_yok '^[^#]*setfacl' "$KUR" "kur.sh ACL vermez (runner ortak çalışma ağacına yazamaz)"
satir_yok '^[^#]*(install|cp|mv|chmod|chown)[^#]*/home/' "$KUR" "kur.sh (root) claw'ın evine yazmaz"
grep -q 'stat -c %U "\$p")" = "\$KULLANICI"' "$KUR" && ok "kur.sh yalnız claw'a ait proje klasörünü kabul eder" || ko "kur.sh proje sahibi denetimi yok"
grep -q 'root_dizini_mi "\$KOD"' "$KUR" && ok "kur.sh kod dizininin root'a ait olduğunu denetler" || ko "kod dizini denetimi yok"
for g in sudo docker; do grep -q "for g in .*$g" "$KUR" && ok "kur.sh $g grubunu reddeder" || ko "kur.sh $g denetimi yok"; done
grep -q 'nobody_olarak "\$KOD/claude/claude" --version' "$KUR" && ok "kur.sh Claude ikilisini root olarak çalıştırmaz (nobody)" || ko "kur.sh ikiliyi root olarak çalıştırıyor olabilir"
satir_yok '(\$\(|^\s*|;\s*|&&\s*)"\$KOD/claude/claude"' "$KUR" "kur.sh'de root yetkisiyle sürüm sorgusu yok"
grep -q 'usermod -s /usr/sbin/nologin' "$KUR" && ok "kur.sh claw'ın kabuğunu nologin yapar" || ko "nologin yok"
python3 -c 'import json,sys; d=json.load(open(sys.argv[1])); c=d["hooks"]["PreToolUse"][0]; assert c["matcher"]==".*"; assert c["hooks"][0]["command"]=="/usr/bin/python3 -I /opt/acr-claw/claude-guard.py"; assert c["hooks"][0].get("onFailure")=="block"' "$L/claude-yonetimli.json" \
  && ok "yönetilen ayar guard'ı her araçta root yolundan çalıştırır; çökerse engeller" || ko "yönetilen ayar bozuk"
bash -n "$KUR" && ok "kur.sh sözdizimi temiz" || ko "kur.sh sözdizimi bozuk"
if command -v systemd-analyze >/dev/null 2>&1; then
    out=$(systemd-analyze verify "$BIRIM" "$AJAN" "$CODEX" "$SOKET" "$L/acr-claw-codex.slice" 2>&1 | grep -v -E 'Failed to (resolve|prepare)|not executable|No such file|/opt/acr-claw' || true)
    [ -z "$out" ] && ok "systemd-analyze verify temiz" || ko "systemd-analyze: $out"
else
    printf '  ~ systemd-analyze yok (macOS), atlandı\n'
fi
echo
echo "=== Sonuç: $PASS geçti, $FAIL kaldı ==="
[ "$FAIL" -eq 0 ]
