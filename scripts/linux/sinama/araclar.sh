#!/bin/bash
# Runner biriminin İÇİNDE araç denetimi (kos.sh araclar.sh ile koşar). Sır değerleri yazılmaz; yalnız sonuç.
# Ücret: Gemini ve ElevenLabs'ta yalnız hesap/model okuma (üretim yok).
g=0; k=0
ok() { g=$((g+1)); echo "GEÇTİ  $1"; }
ko() { k=$((k+1)); echo "KALDI  $1"; }
izin() { if eval "$2" >/dev/null 2>&1; then ok "$1"; else ko "$1 (olmadı)"; fi; }

for v in GEMINI_API_KEY ELEVENLABS_API_KEY REKLAM_WHISPER_PYTHON; do
    [ -n "${!v:-}" ] && ok "ortamda $v var" || ko "ortamda $v yok"
done
[ "${REKLAM_WHISPER_MAKINE:-}" = yerel ] && ok "Whisper yerel kipte" || ko "REKLAM_WHISPER_MAKINE yerel değil"
izin "Gemini anahtarı geçerli (model listesi)" \
  "[ \"\$(curl -s -o /dev/null -w '%{http_code}' -H \"x-goog-api-key: \$GEMINI_API_KEY\" https://generativelanguage.googleapis.com/v1beta/models)\" = 200 ]"
izin "ElevenLabs anahtarı geçerli ve IP izinli (ses listesi)" \
  "[ \"\$(curl -s -o /dev/null -w '%{http_code}' -H \"xi-api-key: \$ELEVENLABS_API_KEY\" https://api.elevenlabs.io/v1/voices)\" = 200 ]"
izin "Whisper modeli yüklenir (önbellekten, ağsız)" \
  "HF_HUB_OFFLINE=1 timeout 180 \"\$REKLAM_WHISPER_PYTHON\" -c 'from faster_whisper import WhisperModel; WhisperModel(\"large-v3-turbo\", device=\"cpu\", compute_type=\"int8\")'"
izin "ffmpeg var" "ffmpeg -hide_banner -version"
izin "Node ve motor bağımlılıkları" "cd /srv/projeler/claw/reklam && node -e \"require('playwright-core')\""
izin "Python kitaplıkları (numpy, scipy, Pillow, OpenCV)" "python3 -c 'import numpy, scipy, PIL, cv2'"
izin "proje .env okunabilir (runner'ın kendi klonu)" "test -r /srv/projeler/claw/reklam/.env"
red_ok=0; [ -r /etc/acr-claw/ortam.env ] && red_ok=1
[ "$red_ok" = 0 ] && ok "ortam dosyası runner'dan okunamaz (yalnız root)" || ko "ortam dosyası runner'dan okunabiliyor"
echo "SONUÇ: $g geçti, $k kaldı"
exit "$k"
