#!/bin/bash
# Mac'teki Claude oturumunun sunucudaki runner'a iş vermesi ve sonucu izlemesi için (07.11.2026).
#
# Helper CLI to enqueue, inspect, comment on, and close ACR-Claw tasks from your terminal.
#
# Anahtar: proje klasöründen yukarı doğru ilk `.env` dosyasındaki ACR_CLAW_URL ve ACR_CLAW_KEY. Anahtar ekrana yazılmaz.
# Kullanım:
#   claw-gorev.sh yaz "<başlık>" <açıklama dosyası | ->  [--oncelik low|medium|high|critical]   → iş numarası
#   claw-gorev.sh durum <id>        statü, karar sorusu ve son yorumlar
#   claw-gorev.sh liste             açık, süren, incelemede ve karar bekleyen işler
#   claw-gorev.sh kapat <id>        denetlenip birleştirilen işi kapatır (done)
#   claw-gorev.sh yorum <id> <metin dosyası | ->
set -euo pipefail

env_bul() {
    local d="$PWD"
    while [ "$d" != / ]; do
        if [ -f "$d/.env" ] && grep -q '^ACR_CLAW_KEY=' "$d/.env"; then printf '%s' "$d/.env"; return 0; fi
        d="$(dirname "$d")"
    done
    return 1
}
ENV_DOSYA="$(env_bul)" || { echo "HATA: bu klasörde ya da üstünde ACR_CLAW_KEY içeren .env yok." >&2; exit 2; }
deger() { grep -m1 "^$1=" "$ENV_DOSYA" | cut -d= -f2- | sed -e 's/^["'\'']//' -e 's/["'\'']$//'; }
URL="$(deger ACR_CLAW_URL)"; URL="${URL:-http://localhost:8080/api/dev}"
KEY="$(deger ACR_CLAW_KEY)"
[ -n "$KEY" ] || { echo "HATA: ACR_CLAW_KEY boş." >&2; exit 2; }

istek() { # <yöntem> <yol> [json gövde]
    local yanit kod
    yanit=$(curl -s --connect-timeout 10 --max-time 30 -w $'\n%{http_code}' -X "$1" -H "X-API-Key: $KEY" \
        -H "Accept: application/json" -H "Content-Type: application/json" ${3:+-d "$3"} "$URL$2") || {
        echo "HATA: Claw'a ulaşılamadı." >&2; return 3; }
    kod="${yanit##*$'\n'}"; yanit="${yanit%$'\n'*}"
    case "$kod" in 2*) printf '%s' "$yanit" ;; *) echo "HATA: HTTP $kod: $(printf '%s' "$yanit" | head -c 300)" >&2; return 3 ;; esac
}
metin() { if [ "$1" = - ]; then cat; else cat -- "$1"; fi; }
PY_YAZ=$(cat <<'PY'
import json, sys
d = json.load(sys.stdin); t = d.get("todo", d)
print("iş #%s kuyrukta: %s" % (t["id"], t["title"]))
PY
)
PY_DURUM=$(cat <<'PY'
import json, sys
d = json.load(sys.stdin); t = d.get("todo", d)
print("#%s [%s] %s" % (t["id"], t["status"], t["title"]))
if t.get("decision_question") and not t.get("decision_answer"):
    print("KARAR BEKLİYOR: %s | seçenekler: %s" % (t["decision_question"], t.get("decision_options")))
for c in (d.get("comments") or [])[-5:]:
    print("— %s\n%s" % ((c.get("created_at") or "")[:16], (c.get("body") or "").strip()))
PY
)
PY_LISTE=$(cat <<'PY'
import json, sys
d = json.load(sys.stdin); rows = d.get("todos", []) if isinstance(d, dict) else d
for t in rows or []:
    print("#%s [%s] %s" % (t["id"], t["status"], t["title"]))
PY
)
json() { python3 -I -c 'import json,sys; print(json.dumps(sys.argv[1]))' "$1"; }

komut="${1:-}"; shift || true
case "$komut" in
    yaz)
        baslik="${1:?başlık gerekli}"; kaynak="${2:?açıklama dosyası ya da - gerekli}"; oncelik=medium
        [ "${3:-}" = --oncelik ] && oncelik="${4:?öncelik gerekli}"
        aciklama="$(metin "$kaynak")"
        govde=$(python3 -I -c 'import json,sys; print(json.dumps({"title":sys.argv[1],"description":sys.argv[2],"priority":sys.argv[3]}))' \
            "$baslik" "$aciklama" "$oncelik")
        istek POST /todos "$govde" | python3 -I -c "$PY_YAZ"
        ;;
    durum)
        id="${1:?iş numarası gerekli}"
        istek GET "/todos/$id" | python3 -I -c "$PY_DURUM"
        ;;
    liste)
        for s in open in_progress decision review; do
            istek GET "/todos?status=$s" | python3 -I -c "$PY_LISTE" || true
        done
        ;;
    kapat)
        id="${1:?iş numarası gerekli}"
        istek POST "/todos/$id/status" '{"status":"done"}' >/dev/null && echo "#$id kapatıldı (done)"
        ;;
    yorum)
        id="${1:?iş numarası gerekli}"; kaynak="${2:?metin dosyası ya da - gerekli}"
        istek POST "/todos/$id/comment" "{\"body\":$(json "$(metin "$kaynak")")}" >/dev/null && echo "#$id yorum eklendi"
        ;;
    *)
        sed -n '2,14p' "$0"; exit 2 ;;
esac
