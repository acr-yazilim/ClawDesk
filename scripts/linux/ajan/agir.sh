#!/bin/sh
# Ağır render kilidi (08.11.2026): makinede aynı anda tek ağır iş koşsun (Remotion, Whisper, uzun ffmpeg kodlaması).
# Ajan işinin içinde: `agir <komut> [argüman…]`. Kilit boşalana kadar bekler, sonra komutu çalıştırır; çıkış kodu komutundur.
# Kilit dosyası /run/acr-claw altında (runner ve ajan birimlerinin ortak, yalnız claw'a açık klasörü).
[ $# -gt 0 ] || { echo "kullanım: agir <komut> [argüman…]" >&2; exit 2; }
exec flock "${ACR_AGIR_KILIT:-/run/acr-claw/agir.lock}" "$@"
