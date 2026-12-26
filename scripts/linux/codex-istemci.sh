#!/bin/sh
# ACR-Claw: claw birimlerinde `codex` bu sarmalayıcıdır (kur.sh /opt/acr-claw/bin/codex olarak kurar, 08.11.2026).
# Codex burada çalışmaz: istek Codex köprüsüne gider ve ayrı kullanıcının (clawcodex) biriminde Codex'in kendi kum
# havuzunda koşar. Ayrıntı: /opt/acr-claw/codex-kopru.py (docs/SUNUCU-GELISTIRME-ALANI.md → "Codex köprüsü").
exec /usr/bin/python3 -I /opt/acr-claw/codex-kopru.py istemci "$@"
