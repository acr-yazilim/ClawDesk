#!/bin/bash
# Mac'teki Claude oturumunun geliştirme VM'indeki Claude'u ALT AJAN gibi çalıştırması (07.11.2026).
#
# Oturum kodu yerelde yazmaz: işi tarif eder, bu araçla VM'e verir, akışı izler, sonucu denetler ve canlıya alır. İş VM'de
# bağlantıdan bağımsız sürer; Mac uyusa ya da bağlantı kopsa `izle <iş>` kaldığı yerden devam eder.
#
# Kullanım:
#   uzak-ajan.sh baslat <proje> <tarif dosyası | -> [--agir]   → iş numarası (aynı çağrı yeniden denenirse aynı iş döner)
#   uzak-ajan.sh izle <iş>                               iş bitene kadar akışı okunur biçimde yazar; sonunda raporu basar
#   uzak-ajan.sh devam <iş> <mesaj dosyası | -> [--agir] aynı Claude oturumunu sürdürür (cevap, düzeltme) → yeni iş numarası
#   uzak-ajan.sh getir <iş> <göreli yol> <yerel dosya>   işin klasöründeki dosyayı (video, ses) Mac'e çeker
#                                                        (<iş> yerine proje adı: ana klondan; eski işlerin çıktıları)
#   uzak-ajan.sh sonuc <iş> | durum <iş> | liste | durdur <iş>
# Paralel: aynı anda en çok 2 iş, bunlardan en çok 1 ağır render (Remotion, Whisper). Dolu olunca iş SIRADA bekler, izle
# bekleme nedenini yazar. --agir: iş ağır render yapacak (tarifte "remotion/render/whisper" geçerse kendiliğinden ağır).
# Çıkış: 0 bitti · 1 hata ya da ret · 4 ajan soru sordu (son mesaj "SORU:" ile başlar) · 2 kullanım · 3 bağlantı.
#
# Bağlantı: ~/.config/acr-claw/ajan-kopru (anahtar), ~/.config/acr-claw/ajan-known_hosts (VM'in sabit ana makine anahtarı),
# atlama barindirma1. Testte AJAN_UZAK_KOMUT ile değiştirilir.
set -uo pipefail
AYAR="${AJAN_AYAR_DIZINI:-$HOME/.config/acr-claw}"

uzak() { # <komut satırı>; stdin iletilir
    if [ -n "${AJAN_UZAK_KOMUT:-}" ]; then
        SSH_ORIGINAL_COMMAND="$1" $AJAN_UZAK_KOMUT
        return
    fi
    ssh -i "$AYAR/ajan-kopru" -o IdentitiesOnly=yes -o UserKnownHostsFile="$AYAR/ajan-known_hosts" \
        -o StrictHostKeyChecking=yes -o BatchMode=yes -o ConnectTimeout=15 -o ServerAliveInterval=15 \
        -J barindirma1 ajankopru@192.168.152.10 "$1"
}
uzak_tekrar() { # bağlantı hatasında 3 kez dener (istek kimliği aynı kaldığı için çift iş açılmaz)
    local girdi="$1" komut="$2" n=0 out rc
    while :; do
        out=$(printf '%s' "$girdi" | uzak "$komut" 2>&1); rc=$?
        [ "$rc" -ne 255 ] && { printf '%s' "$out"; return "$rc"; }
        n=$((n + 1)); [ "$n" -ge 3 ] && { echo "HATA: VM'e bağlanılamadı: $out" >&2; return 3; }
        sleep 3
    done
}
metin() { if [ "${1:--}" = - ]; then cat; else cat -- "$1"; fi; }
agir_bayragi() { # [--agir] → "agir" ya da boş; başka argüman kullanım hatası
    case "${1:-}" in
        "") ;; --agir) printf ' agir' ;;
        *) echo "HATA: bilinmeyen seçenek: $1" >&2; exit 2 ;;
    esac
}
kimlik() { python3 -I -c 'import uuid; print(uuid.uuid4())'; }

PY_IZLE=$(cat <<'PY'
import json, math, re, sys
kopru = None
try:   # bir önceki turun durumu: sıra nedeni yalnız değişince yazılır
    onceki = json.load(open(sys.argv[1]))
    onceki = onceki if isinstance(onceki, dict) else {}
except (OSError, ValueError):
    onceki = {}
DENETIM = re.compile(r"[\x00-\x08\x0b-\x1f\x7f-\x9f]")
def temiz(x):   # terminal denetim dizileri (ESC vb.) ekrana gitmesin
    return DENETIM.sub("?", str(x))
def sayi(x):
    return x if isinstance(x, (int, float)) and math.isfinite(x) else 0
for s in sys.stdin:
    s = s.rstrip("\n")
    if len(s) > 2_000_000:
        continue
    try:
        o = json.loads(s)
    except (ValueError, RecursionError):
        continue
    if not isinstance(o, dict):
        continue
    if "_kopru" in o and isinstance(o["_kopru"], dict):
        kopru = {"durum": temiz(o["_kopru"].get("durum")), "bayt": int(sayi(o["_kopru"].get("bayt"))),
                 "neden": temiz(o["_kopru"].get("neden") or "")[:300]}
        if kopru["durum"] == "sirada" and kopru["neden"] and kopru["neden"] != onceki.get("neden"):
            print("  (" + kopru["neden"] + ")")
        continue
    try:   # akış güvenilmez veridir: beklenmeyen biçim satırı atlatır, izlemeyi düşürmez
        t = o.get("type")
        if t == "assistant":
            for p in (o.get("message") or {}).get("content") or []:
                if not isinstance(p, dict):
                    continue
                if p.get("type") == "text" and str(p.get("text", "")).strip():
                    print("ajan: " + temiz(str(p["text"]).strip()))
                elif p.get("type") == "tool_use":
                    g = p.get("input") if isinstance(p.get("input"), dict) else {}
                    ozet = g.get("command") or g.get("file_path") or g.get("pattern") or g.get("description") or ""
                    print("  araç %s: %s" % (temiz(p.get("name")), temiz(str(ozet).replace("\n", " ")[:160])))
        elif t == "_kesik":
            print("  (çok uzun bir satır atlandı: %d bayt)" % int(sayi(o.get("atlanan_bayt"))))
        elif t == "result":
            print("— sonuç: %s, %s sn, %s USD" % ("hata" if o.get("is_error") else "tamam",
                  round(sayi(o.get("duration_ms")) / 1000), temiz(o.get("total_cost_usd"))))
    except (AttributeError, TypeError, ValueError, OverflowError, RecursionError):
        continue
open(sys.argv[1], "w").write(json.dumps(kopru or {}))
PY
)

komut="${1:-}"; shift || true
case "$komut" in
    baslat)
        proje="${1:?proje adı gerekli}"; ek="$(agir_bayragi "${3:-}")" || exit 2; tarif="$(metin "${2:--}")"
        uzak_tekrar "$tarif" "baslat $proje $(kimlik)$ek"; rc=$?; echo; exit "$rc" ;;
    devam)
        is="${1:?iş numarası gerekli}"; ek="$(agir_bayragi "${3:-}")" || exit 2; mesaj="$(metin "${2:--}")"
        uzak_tekrar "$mesaj" "devam $is $(kimlik)$ek"; rc=$?; echo; exit "$rc" ;;
    izle)
        is="${1:?iş numarası gerekli}"; satir=0; bilgi="$(mktemp)"; trap 'rm -f "$bilgi"' EXIT
        while :; do
            parca=$(uzak_tekrar "" "izle $is $satir") || exit $?
            printf '%s\n' "$parca" | python3 -I -c "$PY_IZLE" "$bilgi" || { echo "HATA: akış okunamadı" >&2; exit 3; }
            read -r durum satir < <(python3 -I -c 'import json,sys; d=json.load(open(sys.argv[1])); print(d.get("durum") or "-", d.get("bayt", 0))' "$bilgi" 2>/dev/null || echo "- 0")
            case "$durum" in
                bitti|hata|durduruldu|ret)
                    sonuc=$(uzak_tekrar "" "sonuc $is")
                    printf '%s' "$sonuc" | python3 -I -c '
import json, re, sys
t = lambda x: re.sub(r"[\x00-\x08\x0b-\x1f\x7f-\x9f]", "?", str(x))
d = json.load(sys.stdin)
d = d if isinstance(d, dict) else {}
print("\n=== iş %s: %s ===" % (sys.argv[1], t(d.get("durum"))))
if d.get("neden"): print("neden:", t(d["neden"]))
print(t(d.get("son_mesaj") or "(rapor yok)"))' "$is"
                    m=$(printf '%s' "$sonuc" | python3 -I -c 'import json,sys; print((json.load(sys.stdin).get("son_mesaj") or "").lstrip()[:5])')
                    [ "$durum" = bitti ] && [ "$m" = "SORU:" ] && exit 4
                    [ "$durum" = bitti ] && exit 0
                    exit 1 ;;
            esac
            case "$satir" in ''|*[!0-9]*) satir=0 ;; esac
        done ;;
    sonuc|durum|durdur)
        is="${1:?iş numarası gerekli}"; uzak_tekrar "" "$komut $is"; rc=$?; echo; exit "$rc" ;;
    getir)
        hedef="${1:?iş numarası ya da proje gerekli}"; goreli="${2:?göreli yol gerekli}"; yerel="${3:?yerel dosya gerekli}"
        kod=$(python3 -I -c 'import sys, urllib.parse; print(urllib.parse.quote(sys.argv[1]))' "$goreli")
        uzak "getir $hedef $kod" < /dev/null > "$yerel.indiriliyor" || { rc=$?; rm -f "$yerel.indiriliyor"; exit "$rc"; }
        mv -f "$yerel.indiriliyor" "$yerel"; echo "indirildi: $yerel ($(wc -c < "$yerel" | tr -d ' ') bayt)" ;;
    liste)
        uzak_tekrar "" liste; rc=$?; echo; exit "$rc" ;;
    *)
        sed -n '2,19p' "$0"; exit 2 ;;
esac
