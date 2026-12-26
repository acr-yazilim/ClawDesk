#!/bin/bash
# =================================================================
# ACR-Claw Worker Setup — Ubuntu 24.04
# Sadece Antigravity workstation — PHP/MySQL KURULMAZ
# Kullanım: bash setup-ubuntu.sh
# =================================================================

set -e
export DEBIAN_FRONTEND=noninteractive

RED='\033[0;31m'; GREEN='\033[0;32m'; YELLOW='\033[1;33m'; CYAN='\033[0;36m'; NC='\033[0m'
log() { echo -e "${CYAN}[ACR-Claw]${NC} $1"; }
ok()  { echo -e "${GREEN}[✓]${NC} $1"; }
warn(){ echo -e "${YELLOW}[!]${NC} $1"; }

ACR_USER="acr"
ACR_HOME="/home/${ACR_USER}"
# Rastgele güçlü şifre üret — sabit/kaynak-kontrolündeki şifre KULLANILMAZ.
# Kurulum sonunda bir kez ekrana yazılır, ardından kaydedilmez.
ACR_PASS="$(openssl rand -base64 24 2>/dev/null | tr -dc 'A-Za-z0-9' | cut -c1-24)"
[ -z "$ACR_PASS" ] && ACR_PASS="$(head -c 18 /dev/urandom | base64 | tr -dc 'A-Za-z0-9' | cut -c1-24)"

# =================================================================
# 1. TEMEL PAKETLER
# =================================================================
log "Sistem güncelleniyor..."
apt-get update -qq && apt-get upgrade -y -qq
apt-get install -y -qq \
    curl wget git jq unzip zip htop tmux \
    software-properties-common ca-certificates gnupg lsb-release \
    xdotool xclip xsel

ok "Temel paketler + xdotool + xclip kuruldu"

# =================================================================
# 2. ACR KULLANICISI
# =================================================================
log "acr kullanıcısı oluşturuluyor..."
if ! id "$ACR_USER" &>/dev/null; then
    useradd -m -s /bin/bash -G sudo "$ACR_USER"
    echo "${ACR_USER}:${ACR_PASS}" | chpasswd
fi

# SSH key
mkdir -p "${ACR_HOME}/.ssh"
cp /root/.ssh/authorized_keys "${ACR_HOME}/.ssh/" 2>/dev/null || true
chown -R ${ACR_USER}:${ACR_USER} "${ACR_HOME}/.ssh"
chmod 700 "${ACR_HOME}/.ssh"

ok "acr kullanıcısı hazır"

# =================================================================
# 3. MASAÜSTÜ ORTAMI (XFCE + XRDP)
# =================================================================
log "XFCE masaüstü ortamı kuruluyor..."
apt-get install -y -qq xfce4 xfce4-goodies dbus-x11 xfonts-base

log "XRDP kuruluyor..."
apt-get install -y -qq xrdp
systemctl enable xrdp
systemctl start xrdp

# XRDP → XFCE ayarı (acr kullanıcısı için)
echo "xfce4-session" > "${ACR_HOME}/.xsession"
chown ${ACR_USER}:${ACR_USER} "${ACR_HOME}/.xsession"

# Root için de
echo "xfce4-session" > /root/.xsession

# Ekran kilidi devre dışı (headless sunucu)
mkdir -p "${ACR_HOME}/.config/xfce4/xfconf/xfce-perchannel-xml"
cat > "${ACR_HOME}/.config/xfce4/xfconf/xfce-perchannel-xml/xfce4-power-manager.xml" << 'EOF'
<?xml version="1.0" encoding="UTF-8"?>
<channel name="xfce4-power-manager" version="1.0">
  <property name="xfce4-power-manager" type="empty">
    <property name="dpms-enabled" type="bool" value="false"/>
    <property name="blank-on-ac" type="int" value="0"/>
  </property>
</channel>
EOF
chown -R ${ACR_USER}:${ACR_USER} "${ACR_HOME}/.config"

# Firewall — XRDP'yi (3389) İNTERNETE AÇMA. RDP yalnızca SSH tüneli/VPN ile
# kullanılmalı (ör: ssh -L 3389:localhost:3389 acr@<host>). ufw devreye alınır,
# yalnız SSH (22) dışarıya açık bırakılır; 3389 yalnız localhost'tan erişilir.
ufw allow 22/tcp 2>/dev/null || true
ufw deny 3389/tcp 2>/dev/null || true
# XRDP'yi sadece loopback'e bağla (varsa)
if [ -f /etc/xrdp/xrdp.ini ]; then
    sed -i 's/^port=3389/port=tcp:\/\/127.0.0.1:3389/' /etc/xrdp/xrdp.ini 2>/dev/null || true
    systemctl restart xrdp 2>/dev/null || true
fi
ufw --force enable 2>/dev/null || true

ok "XFCE + XRDP kuruldu (Port 3389 — yalnız localhost; dışarıdan SSH tüneli ile erişin)"

# =================================================================
# 4. NODE.JS 20 LTS (Antigravity bağımlılığı)
# =================================================================
log "Node.js 20 LTS kuruluyor..."
curl -fsSL https://deb.nodesource.com/setup_20.x | bash -
apt-get install -y -qq nodejs
ok "Node.js: $(node -v) / npm: $(npm -v)"

# =================================================================
# 5. ANTIGRAVITY IDE (Google APT Repo)
# =================================================================
log "Antigravity kuruluyor..."

if command -v antigravity &>/dev/null; then
    ok "Antigravity zaten kurulu"
else
    # Google Artifact Registry APT repo
    mkdir -p /etc/apt/keyrings
    curl -fsSL https://us-central1-apt.pkg.dev/doc/repo-signing-key.gpg | \
        gpg --dearmor --yes -o /etc/apt/keyrings/antigravity-repo-key.gpg
    echo "deb [signed-by=/etc/apt/keyrings/antigravity-repo-key.gpg] https://us-central1-apt.pkg.dev/projects/antigravity-auto-updater-dev/ antigravity-debian main" | \
        tee /etc/apt/sources.list.d/antigravity.list > /dev/null
    apt-get update -qq
    apt-get install -y -qq antigravity
    ok "Antigravity kuruldu: $(antigravity --version 2>/dev/null || echo 'OK')"
fi

# =================================================================
# 6. CONFIG OKUMA
# =================================================================
SCRIPT_DIR="${ACR_HOME}/scripts"
CONFIG_FILE=""

# Config dosyasını bul (setup.sh yanında veya /root/config.json)
for f in "$(dirname "$0")/config.json" "/root/config.json" "${SCRIPT_DIR}/config.json"; do
    if [ -f "$f" ]; then CONFIG_FILE="$f"; break; fi
done

if [ -n "$CONFIG_FILE" ]; then
    log "Config bulundu: ${CONFIG_FILE}"
    API_BASE=$(jq -r '.api.base_url' "$CONFIG_FILE")
    CRON_INTERVAL=$(jq -r '.api.cron_interval // 15' "$CONFIG_FILE")
    GIT_SERVER_ALIAS=$(jq -r '.git_server.ssh_alias // "git-server"' "$CONFIG_FILE")
    GIT_SERVER_IP=$(jq -r '.git_server.ssh_ip // ""' "$CONFIG_FILE")
else
    warn "config.json bulunamadı — varsayılan ayarlar kullanılacak"
    API_BASE="http://localhost:8080/api/dev"
    CRON_INTERVAL=15
    GIT_SERVER_ALIAS="git-server"
    GIT_SERVER_IP=""
fi

ok "Config yüklendi — API: ${API_BASE}"

# =================================================================
# 7. SSH KEY (Worker → Git Server)
# =================================================================
log "SSH key oluşturuluyor..."
su - ${ACR_USER} -c '
    if [ ! -f ~/.ssh/id_rsa ]; then
        ssh-keygen -t rsa -b 4096 -f ~/.ssh/id_rsa -N "" -q
    fi
'

WORKER_PUBKEY=$(cat "${ACR_HOME}/.ssh/id_rsa.pub" 2>/dev/null || echo "")

# Git server SSH config
if [ -n "$GIT_SERVER_IP" ]; then
    su - ${ACR_USER} -c "cat >> ~/.ssh/config << SSHEOF

Host ${GIT_SERVER_ALIAS}
    HostName ${GIT_SERVER_IP}
    User root
    StrictHostKeyChecking accept-new
SSHEOF
chmod 600 ~/.ssh/config
"
    ok "SSH config: ${GIT_SERVER_ALIAS} → ${GIT_SERVER_IP}"
fi

ok "SSH key hazır"

# =================================================================
# 8. ORCHESTRATOR + CONFIG MANAGER
# =================================================================
log "ACR-Claw orchestrator ve config manager kuruluyor..."
mkdir -p "$SCRIPT_DIR"

# linux.sh → acr-claw.sh olarak kopyala (setup.sh'ın yanından)
SETUP_SOURCE_DIR="$(cd "$(dirname "$0")" && pwd)"
# >>> orchestrator-files (scripts/tests/test-setup-ubuntu-files.sh bu bloğu koşar)
# Repo'da orkestratör linux.sh adıyla durur; indirme paketinde (tar.gz) ise
# kurulu adıyla, acr-claw.sh olarak gelir. İkisi de kabul edilir.
ORCH_SRC=""
for cand in linux.sh acr-claw.sh; do
    if [ -f "${SETUP_SOURCE_DIR}/${cand}" ]; then
        ORCH_SRC="${SETUP_SOURCE_DIR}/${cand}"
        break
    fi
done
if [ -z "$ORCH_SRC" ]; then
    warn "linux.sh / acr-claw.sh bulunamadı — mevcut acr-claw.sh kullanılacak"
elif [ "$ORCH_SRC" -ef "${SCRIPT_DIR}/acr-claw.sh" ]; then
    ok "acr-claw.sh zaten yerinde"
else
    cp "$ORCH_SRC" "${SCRIPT_DIR}/acr-claw.sh.new" && mv -f "${SCRIPT_DIR}/acr-claw.sh.new" "${SCRIPT_DIR}/acr-claw.sh"
    ok "$(basename "$ORCH_SRC") → acr-claw.sh kopyalandı"
fi

# Güvenlik kapısı: acr-claw.sh, claude-guard.py'yi KENDİ dizininden PreToolUse
# hook'u olarak bağlar. Dosya yoksa hook her araç çağrısını düşürür — ajan
# hiçbir iş yapamaz. Bu yüzden orkestratörün yanına kurulması ZORUNLUDUR.
if [ -f "${SETUP_SOURCE_DIR}/claude-guard.py" ]; then
    if ! [ "${SETUP_SOURCE_DIR}/claude-guard.py" -ef "${SCRIPT_DIR}/claude-guard.py" ]; then
        cp "${SETUP_SOURCE_DIR}/claude-guard.py" "${SCRIPT_DIR}/claude-guard.py"
    fi
    ok "claude-guard.py (güvenlik kapısı) kuruldu"
elif [ -f "${SCRIPT_DIR}/claude-guard.py" ]; then
    warn "claude-guard.py pakette yok — mevcut kopya kullanılacak"
else
    warn "claude-guard.py BULUNAMADI — güvenlik kapısı olmadan ajan çalışamaz; paketi yeniden indirin"
fi
# <<< orchestrator-files

# Config manager (tkinter GUI)
if [ -f "${SETUP_SOURCE_DIR}/config-manager.py" ]; then
    cp "${SETUP_SOURCE_DIR}/config-manager.py" "${SCRIPT_DIR}/config-manager.py"
    ok "config-manager.py kopyalandı"
fi

# İkon kopyala
if [ -f "${SETUP_SOURCE_DIR}/acr-claw-icon.icns" ]; then
    cp "${SETUP_SOURCE_DIR}/acr-claw-icon.icns" "${SCRIPT_DIR}/acr-claw-icon.icns"
fi

chmod +x "${SCRIPT_DIR}/acr-claw.sh" "${SCRIPT_DIR}/config-manager.py" 2>/dev/null

# .desktop launcher — Config Manager
DESKTOP_FILE="${ACR_HOME}/.local/share/applications/acr-claw.desktop"
mkdir -p "$(dirname "$DESKTOP_FILE")"
cat > "$DESKTOP_FILE" << DESKTOPEOF
[Desktop Entry]
Name=ACR-Claw
Comment=ACR-Claw Otonom Geliştirme Sistemi
Exec=python3 ${ACR_HOME}/scripts/config-manager.py
Icon=${ACR_HOME}/scripts/acr-claw-icon.png
Terminal=false
Type=Application
Categories=Development;
StartupNotify=true
DESKTOPEOF

# Masaüstüne kısayol
DESKTOP_SHORTCUT="${ACR_HOME}/Desktop/ACR-Claw.desktop"
mkdir -p "${ACR_HOME}/Desktop"
cp "$DESKTOP_FILE" "$DESKTOP_SHORTCUT"
chmod +x "$DESKTOP_SHORTCUT"

# XFCE'de .desktop dosyasını güvenilir yapmak D-Bus oturumu gerektirir
# İlk login'de otomatik trust + temizlik yapacak autostart ekle
AUTOSTART_DIR="${ACR_HOME}/.config/autostart"
mkdir -p "$AUTOSTART_DIR"
cat > "${AUTOSTART_DIR}/acr-claw-trust.desktop" << TRUSTEOF
[Desktop Entry]
Type=Application
Name=ACR-Claw Trust Setup
Exec=bash -c 'sleep 3 && gio set ${ACR_HOME}/Desktop/ACR-Claw.desktop metadata::trusted true && rm -f ${AUTOSTART_DIR}/acr-claw-trust.desktop'
Hidden=false
X-GNOME-Autostart-enabled=true
TRUSTEOF

chown -R ${ACR_USER}:${ACR_USER} "$AUTOSTART_DIR" "${ACR_HOME}/.local" "${ACR_HOME}/Desktop"

ok "Config Manager + .desktop launcher kuruldu (ilk login'de otomatik güvenilir olacak)"


# =================================================================
# 9. PROJELERİ CLONE ET (config.json'dan)
# =================================================================
log "Projeler hazırlanıyor..."
PROJECT_DIR="${ACR_HOME}/projects"
mkdir -p "$PROJECT_DIR"

# Orchestrator projects.json oluştur
PROJECTS_ARRAY="[]"

if [ -n "$CONFIG_FILE" ]; then
    PROJECT_COUNT=$(jq '.projects | length' "$CONFIG_FILE")
    for i in $(seq 0 $((PROJECT_COUNT - 1))); do
        P_NAME=$(jq -r ".projects[$i].name" "$CONFIG_FILE")
        P_REPO=$(jq -r ".projects[$i].git_repo" "$CONFIG_FILE")
        P_REMOTE_NAME=$(jq -r ".projects[$i].git_remote_name // \"production\"" "$CONFIG_FILE")
        P_REMOTE_URL=$(jq -r ".projects[$i].git_remote_url // \"\"" "$CONFIG_FILE")
        P_API_KEY=$(jq -r ".projects[$i].api_key" "$CONFIG_FILE")
        P_DIR="${PROJECT_DIR}/${P_NAME}"

        log "  📦 [${P_NAME}] clone ediliyor..."

        if [ ! -d "$P_DIR" ]; then
            su - ${ACR_USER} -c "git clone '${P_REPO}' '${P_DIR}' 2>/dev/null" || {
                warn "  ${P_NAME} clone başarısız — RDP ile manuel clone edin"
                continue
            }
        fi

        # Git remote ekle
        if [ -n "$P_REMOTE_URL" ] && [ "$P_REMOTE_URL" != "null" ]; then
            su - ${ACR_USER} -c "cd '${P_DIR}' && git remote remove '${P_REMOTE_NAME}' 2>/dev/null; git remote add '${P_REMOTE_NAME}' '${P_REMOTE_URL}'"
            ok "  ${P_NAME} → remote '${P_REMOTE_NAME}' eklendi"
        fi

        # Orchestrator config'e ekle
        PROJECTS_ARRAY=$(echo "$PROJECTS_ARRAY" | jq ". + [{
            \"name\": \"${P_NAME}\",
            \"window_name\": \"${P_NAME}\",
            \"project_dir\": \"${P_DIR}\",
            \"api_key\": \"${P_API_KEY}\"
        }]")

        ok "  ${P_NAME} hazır"
    done
fi

# Orchestrator config yaz
PROMPT_TMPL="Önce todo listesini kontrol et — @.agent/workflows/todo-check.md dosyasını oku ve adımları takip et. Eğer ekte resimler varsa hepsini indir ve analiz et.\n\nİşe başlamadan önce proje kurallarını oku:\n- @GEMINI.md — proje kuralları\n- @.agent/workflows/deploy.md — deploy prosedürü\n\nKuralları okuduktan sonra görevi tamamla, deploy et ve sitenin düzgün çalıştığını doğrula.\n\nİş bitince yaptıklarını özet olarak API üzerinden todo'ya yorum yaz:\ncurl -X POST -H 'X-API-Key: {api_key}' -H 'Content-Type: application/json' -d '{\"body\": \"özet\"}' ${API_BASE}/todos/{todo_id}/comment"

jq -n \
    --arg machine "$(hostname)" \
    --arg api_base "$API_BASE" \
    --arg prompt "$PROMPT_TMPL" \
    --argjson projects "$PROJECTS_ARRAY" \
    '{machine: $machine, api_base: $api_base, prompt: $prompt, projects: $projects}' \
    > "${SCRIPT_DIR}/acr-claw-projects.json"

# İzinler
chown -R ${ACR_USER}:${ACR_USER} "$SCRIPT_DIR" "$PROJECT_DIR"

# Cron job
CRON_LINE="*/${CRON_INTERVAL} * * * * /home/acr/scripts/acr-claw.sh >> /home/acr/scripts/acr-claw.log 2>&1"
su - ${ACR_USER} -c "(crontab -l 2>/dev/null | grep -v 'acr-claw.sh'; echo '${CRON_LINE}') | crontab -"

ok "Orchestrator + ${PROJECT_COUNT:-0} proje + cron kuruldu"

# =================================================================
# ÖZET
# =================================================================
echo ""
echo -e "${GREEN}════════════════════════════════════════════════════════════${NC}"
echo -e "${GREEN}  ACR-Claw Worker Setup Tamamlandı!${NC}"
echo -e "${GREEN}════════════════════════════════════════════════════════════${NC}"
echo ""
echo -e "  ${CYAN}RDP (SSH tüneli ile):${NC} ssh -L 3389:localhost:3389 ${ACR_USER}@$(hostname -I | awk '{print $1}')  →  localhost:3389"
echo -e "  ${CYAN}Kullanıcı:${NC}         ${ACR_USER}"
echo -e "  ${YELLOW}Şifre (bir kez gösterilir, kaydedin):${NC} ${ACR_PASS}"
echo ""
echo -e "  ${CYAN}Orchestrator:${NC}      ${SCRIPT_DIR}/acr-claw.sh"
echo -e "  ${CYAN}Config:${NC}            ${SCRIPT_DIR}/acr-claw-projects.json"
echo -e "  ${CYAN}Log:${NC}              ${SCRIPT_DIR}/acr-claw.log"
echo -e "  ${CYAN}Cron:${NC}              Her ${CRON_INTERVAL} dk — todo kontrol"
echo ""
if [ -n "$WORKER_PUBKEY" ]; then
echo -e "  ${YELLOW}⚠️  SSH KEY — Git sunucusuna ekleyin:${NC}"
echo -e "  ${CYAN}${WORKER_PUBKEY}${NC}"
echo ""
echo -e "  ${YELLOW}Komut:${NC} ssh ${GIT_SERVER_ALIAS} \"echo '${WORKER_PUBKEY}' >> ~/.ssh/authorized_keys\""
echo ""
fi
echo -e "  ${YELLOW}Sonraki Adımlar:${NC}"
echo -e "  1. SSH key'i git sunucusuna ekle (yukarıdaki komut)"
echo -e "  2. RDP ile bağlan → Antigravity'yi aç"
echo -e "  3. Todo portalından görev ekle → Otomatik çalışır"
echo ""
echo -e "${GREEN}════════════════════════════════════════════════════════════${NC}"
