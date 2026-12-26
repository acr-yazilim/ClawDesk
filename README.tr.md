# ClawDesk

**Claude Code ve Codex için kendi sunucunda çalışan müşteri portalı ve yerel yapay zeka çalıştırıcısı.**

Müşterilerinize özel bir portal bağlantısı ya da kendi web sitelerine gömülen bir kutu verin. Gelen istekleri siz süzüp onaylayın, yerel masaüstü uygulamanız kendi bilgisayarınızda güvenlik kalkanının altında çalıştırsın. Karar gerektiğinde Telegram üzerinden tek dokunuşla cevap verin.

[English](README.md) | **Türkçe**

---

## Neden ClawDesk?

Piyasadaki çoğu ajan aracı hem kaynak kodunuzu kendi bulutuna yüklemenizi ister hem de ayrıca API token faturası çıkarır. ClawDesk tersini yapar:

- **Kodunuz bilgisayarınızdan çıkmaz.** Sunucu yalnız görevleri, müşteri portallarını, onayları ve süre kayıtlarını tutar. Kaynak kodunuzu görmez, hiçbir yapay zeka API çağrısı yapmaz.
- **Kendi CLI aboneliğinizi kullanırsınız.** Masaüstü uygulaması kendi bilgisayarınızdaki **Claude Code** veya **Codex CLI** aracını proje klasöründe çalıştırır.
- **Müşteri isteği güvenli şekilde süzülür.** Portaldan gelen her talep **güvenilmeyen veri** sayılır. Onay kapınızda bekler, yönetici notunuz (`admin_note`) onun üstünde tutulur ve **`claude-guard.py`** kalkanı altında çalışır.
- **Telegram üzerinden uzaktan kontrol.** Ajan emin olmadığı yerde durur ve size seçenekli düğmeler gönderir. Tek dokunuşla cevaplayınca kaldığı yerden sürer.
- **Gerçek müşteri işleri için hazır.** Salt-okur süre tahmini, aylık çalışma süresi kaydı, çoklu bilgisayar için iş kirası, paralel git worktree, kota dolunca sıradaki hesaba geçen kimlik havuzu, zamanlı görevler ve yerleşik MCP sunucusu dahildir.

---

## Mimari (3 Basit Parça)

```mermaid
flowchart LR
    Client["Müşteri Portalı / Widget"] --> Server["ClawDesk Sunucusu<br/>(Laravel 12 + Vue 3)"]
    Server <-->|"HTTPS İş Kirası API<br/>(Yalnız görev ve durum)"| Runner["Masaüstü Uygulaması<br/>(macOS / Ubuntu)<br/>claude-guard.py + CLI"]
    Server <-->|"Uyarı ve karar düğmeleri"| Telegram["Telegram Botu"]
    Runner --> Code["Yerel Proje Klasörü<br/>ve Git Worktree"]
```

1. **Web Panel ve Müşteri Portalı (Kendi sunucunuz):** Docker Compose ile kendi VPS, ofis sunucunuz ya da iç ağınıza kurarsınız.
2. **Masaüstü Uygulaması (Mac veya Linux bilgisayarınız):** Onaylı işleri sunucudan kiralar, proje klasöründe kendi Claude Code veya Codex CLI aracınızı `claude-guard.py` korumasıyla çalıştırır.
3. **Telegram (İsteğe bağlı):** Biten işler, sessiz kalan uygulama uyarıları ve etkileşimli karar düğmeleri telefonunuza gelir.

---

## Hızlı Kurulum (Docker Compose — ~3 dakika)

```bash
git clone https://github.com/acr-yazilim/ClawDesk.git
cd ClawDesk
cp .env.example .env
# .env içinde DB_PASSWORD ve DB_ROOT_PASSWORD alanlarını güncelleyin
docker compose up -d --build
```

Açılan `http://localhost:8080` adresinde **Başla** düğmesine basıp ilk hesabı açın. İlk kayıt olan hesap otomatik olarak yönetici olur. Sonrasında yeni kayıtları kapatmak isterseniz `.env` dosyasında `ALLOW_REGISTRATION=false` yapıp `app` konteynerini yeniden başlatabilirsiniz.

---

## Masaüstü Uygulamasını Kurma

```bash
mkdir -p ~/scripts
cp scripts/mac.sh scripts/linux.sh scripts/claude-guard.py \
   scripts/stream-format.py scripts/config-manager.py ~/scripts/
chmod +x ~/scripts/mac.sh ~/scripts/linux.sh ~/scripts/config-manager.py

# Sunucu adresini verip Config Manager arayüzünü açın
ACR_CLAW_API_BASE="http://localhost:8080/api/dev" python3 ~/scripts/config-manager.py

# Tek tur deneme (macOS)
bash ~/scripts/mac.sh
```

Ayrıntılar için `docs/` altındaki rehberlere bakabilirsiniz.

---

## Lisans ve Ticari Kullanım

ClawDesk çift lisanslıdır:

- **Ücretsiz (AGPLv3):** Bireysel geliştiriciler, açık kaynak projeler ve **10 kişiden az ekipler** için tamamen ücretsizdir. Ayrıntılar: [LICENSE](LICENSE).
- **Ticari Lisans (yıllık $300):** **10 ve üzeri kişilik ekipler**, AGPLv3 kaynak açma yükümlülüğü olmadan kapalı kaynak kullanım veya SaaS yeniden satışı için gereklidir. Ayrıntılar: [COMMERCIAL-LICENSE.md](COMMERCIAL-LICENSE.md).

Destek olmak, kahve ısmarlamak ya da ticari lisans almak için **PayPal** kullanabilirsiniz:

- **PayPal.Me (Destek / Kahve):** [paypal.me/myzeqaydin](https://www.paypal.com/paypalme/myzeqaydin) (`myzeqaydin@gmail.com`)
- **Ticari Lisans (yıllık $300, 10+ ekip):** [PayPal.Me ile $300 öde](https://www.paypal.com/paypalme/myzeqaydin/300USD) (ödeme notuna şirket adınızı ve e-posta adresinizi yazın). Fatura için önce [myzeqaydin@gmail.com](mailto:myzeqaydin@gmail.com?subject=ClawDesk%20Commercial%20License) adresine yazabilirsiniz.
