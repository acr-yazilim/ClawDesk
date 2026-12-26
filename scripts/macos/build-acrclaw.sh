#!/bin/bash
# =============================================================================
# AcrClaw başlatıcısını evrensel ikili olarak derler (arm64 + x86_64; 23.10.2026).
#
# Kullanım:  scripts/macos/build-acrclaw.sh <çıktı yolu> <AcrClaw.app/Contents/Info.plist>
#   Kaynak: bu klasördeki AcrClaw.swift. En düşük macOS, Info.plist'teki LSMinimumSystemVersion'dan okunur
#   (tek kaynak: Finder'ın gösterdiği sınır ile ikilinin gerçek sınırı ayrılamaz).
#   Paket betiği (scripts/build-downloads.sh) bunu commit'ten çıkarılan kopyayla çağırır.
# Test:  bash scripts/tests/test-acrclaw-launcher.sh
# =============================================================================
set -euo pipefail

HERE="$(cd "$(dirname "${BASH_SOURCE[0]}")" && pwd)"
OUT="${1:?Kullanım: build-acrclaw.sh <çıktı yolu> <Info.plist>}"
PLIST="${2:?Kullanım: build-acrclaw.sh <çıktı yolu> <Info.plist>}"

MIN_MACOS="$(plutil -extract LSMinimumSystemVersion raw "$PLIST")"
[[ "$MIN_MACOS" =~ ^[0-9]+\.[0-9]+$ ]] || { echo "✗ Info.plist LSMinimumSystemVersion geçersiz: '$MIN_MACOS'" >&2; exit 1; }

WORK="$(mktemp -d)"
trap 'rm -rf "$WORK"' EXIT
for arch in arm64 x86_64; do
    xcrun swiftc -O -target "$arch-apple-macos$MIN_MACOS" -o "$WORK/AcrClaw-$arch" "$HERE/AcrClaw.swift"
done
mkdir -p "$(dirname "$OUT")"
lipo -create -output "$OUT" "$WORK/AcrClaw-arm64" "$WORK/AcrClaw-x86_64"
chmod 755 "$OUT"
echo "  AcrClaw derlendi: $(lipo -archs "$OUT") · macOS $MIN_MACOS+"
