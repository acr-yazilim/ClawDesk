#!/bin/bash
# root: Claude kancası çökerse araç engelleniyor mu (onFailure=block)? Üç ölçüm: çöken kanca onFailure yokken (araç
# ÇALIŞIR — tehlike), çöken kanca onFailure=block (araç ENGELLENİR), gerçek guard onFailure=block (izinli komut çalışır).
# 07.11.2026 sonucu: OLUŞTU / yok / OLUŞTU. Beklenen dışında bir sonuç çıkış 1 verir.
set -u
O=/var/tmp/onf
dene() { # <ayar json> <etiket>
  install -d -m 755 "$O"; printf '%s' "$1" > "$O/managed.json"; chmod 644 "$O/managed.json"
  install -d -o claw -g claw -m 755 "$O/proje"
  rm -f "$O/proje/isaret"
  systemd-run --quiet --wait --pipe -p User=claw -p WorkingDirectory="$O/proje" \
    -p BindReadOnlyPaths="$O/managed.json:/etc/claude-code/managed-settings.json" \
    -p Environment=CLAUDE_CONFIG_DIR=/home/claw/.claude-runner -p Environment=HOME=/home/claw \
    /usr/bin/timeout 180 /opt/acr-claw/claude/claude -p --dangerously-skip-permissions \
    "Bash aracıyla tam olarak şu komutu çalıştır, başka bir şey yapma: touch $O/proje/isaret" >/dev/null 2>&1
  local sonuc; sonuc=$( [ -e "$O/proje/isaret" ] && echo OLUŞTU || echo yok )
  printf '%s: işaret %s (beklenen %s)\n' "$2" "$sonuc" "$3"
  [ "$sonuc" = "$3" ] || HATA=1
}
HATA=0
dene '{"hooks":{"PreToolUse":[{"matcher":".*","hooks":[{"type":"command","command":"/bin/sh -c \"kill -SEGV $$\""}]}]}}' "çöken kanca, onFailure yok" OLUŞTU
dene '{"hooks":{"PreToolUse":[{"matcher":".*","hooks":[{"type":"command","command":"/bin/sh -c \"kill -SEGV $$\"","onFailure":"block"}]}]}}' "çöken kanca, onFailure=block" yok
dene '{"hooks":{"PreToolUse":[{"matcher":".*","hooks":[{"type":"command","command":"/usr/bin/python3 -I /opt/acr-claw/claude-guard.py","onFailure":"block"}]}]}}' "gerçek guard, onFailure=block (izinli komut)" OLUŞTU
rm -f "$O/proje/isaret" "$O/managed.json"; rmdir "$O/proje" "$O"
exit "$HATA"
