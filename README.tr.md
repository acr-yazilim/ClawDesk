<div align="center">

# ClawDesk

**Claude Code ve Codex için kendi sunucunda çalışan müşteri portalı ve yerel yapay zeka çalıştırıcısı.**

Müşterilerinize özel bir portal bağlantısı ya da kendi web sitelerine gömülen bir kutu verin. Gelen istekleri siz süzüp onaylayın, yerel masaüstü uygulamanız kendi bilgisayarınızda güvenlik kalkanının altında çalıştırsın. Karar gerektiğinde Telegram üzerinden tek dokunuşla cevap verin.

[![CI](https://github.com/acr-yazilim/ClawDesk/actions/workflows/ci.yml/badge.svg)](https://github.com/acr-yazilim/ClawDesk/actions/workflows/ci.yml)
[![Lisans: AGPLv3 / Ticari](https://img.shields.io/badge/lisans-AGPLv3%20%2F%20Ticari-0f766e.svg)](COMMERCIAL-LICENSE.md)
[![Docker Hazır](https://img.shields.io/badge/docker-compose%20ready-2496ed.svg)](#hizli-kurulum-docker-compose--3-dakika)
[![Hazır Bulut](https://img.shields.io/badge/bulut-claw.aydinacar.net-111827.svg)](https://claw.aydinacar.net)
[![Kahve Ismarla](https://img.shields.io/badge/kahve%20ismarla-kahve.aydinacar.net-fcd34d.svg?labelColor=0b0f14)](https://kahve.aydinacar.net/?k=clawdesk)

[English](README.md) | **Türkçe**

<br />

<img src="docs/screenshots/demo.gif" alt="ClawDesk uçtan uca demo: Müşteri Portalı, Yönetici Onayı, Yerel Çalıştırıcı ve Telegram Bildirimi" width="100%" />

</div>

---

## Kendi Sunucunda mı, Hazır Bulut mu?

Docker, MariaDB, SSL ve Telegram webhook ayarlarıyla uğraşmak istemiyorsanız hazır bulut sürümünü hemen kullanabilirsiniz:

| Seçenek | Kimin için | Kurulum | Bağlantı |
|---|---|---|---|
| **Kendi Sunucunda (Ücretsiz)** | Bireyler ve **10 kişiden az** ekipler (AGPLv3) | `docker compose up -d --build` (~3 dk) | [Hızlı Kurulum ↓](#hizli-kurulum-docker-compose--3-dakika) |
| **Hazır Bulut** | Sunucu bakımıyla uğraşmak istemeyen ajans ve ekipler | Saniyeler içinde hazır, yalnız uygulamayı bağlayın | **[claw.aydinacar.net →](https://claw.aydinacar.net)** |
| **Ticari Lisans** | **10 ve üzeri** kişilik ekipler ya da kapalı kaynak/SaaS satışı | Yıllık **$300** (kurum başına) | [COMMERCIAL-LICENSE.md](COMMERCIAL-LICENSE.md) |

---

## Ekran Görüntüleri

<img src="docs/screenshots/landing.png" alt="ClawDesk Giriş Ekranı ve 6 Ajanlı Akış" width="100%" />

<br />

<img src="docs/screenshots/dashboard.png" alt="ClawDesk Projeler Paneli" width="100%" />

<br />

<img src="docs/screenshots/project.png" alt="ClawDesk Proje Görevleri ve Müşteri Portalları" width="100%" />

<br />

<img src="docs/screenshots/portal.png" alt="ClawDesk Müşteri Talep Portalı" width="100%" />

---

## Neden ClawDesk?

- **Kodunuz bilgisayarınızdan çıkmaz.** Sunucu yalnız görevleri, müşteri portallarını, onayları ve süre kayıtlarını tutar. Kaynak kodunuzu görmez, yapay zeka API çağrısı yapmaz.
- **Kendi CLI aboneliğinizi kullanırsınız.** Masaüstü uygulaması kendi bilgisayarınızdaki **Claude Code** veya **Codex CLI** aracını proje klasöründe çalıştırır.
- **Müşteri isteği güvenli şekilde süzülür.** Portaldan gelen her talep **güvenilmeyen veri** sayılır. Onay kapınızda bekler, yönetici notunuz (`admin_note`) onun üstünde tutulur ve **`claude-guard.py`** kalkanı altında çalışır.
- **Telegram üzerinden uzaktan kontrol.** Ajan emin olmadığı yerde durur ve size seçenekli düğmeler gönderir. Tek dokunuşla cevaplayınca kaldığı yerden sürer.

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

> Kurulumla uğraşmak istemiyorsanız **[claw.aydinacar.net](https://claw.aydinacar.net)** üzerinden hesap açıp doğrudan masaüstü uygulamanızı bağlayabilirsiniz.

---

## Masaüstü Uygulamasını Kurma

> **En hızlı yol:** Depoyu baştan klonlamak yerine **[GitHub Releases](https://github.com/acr-yazilim/ClawDesk/releases/latest)** sayfasından hazır macOS / Linux paketlerini (`clawdesk-runner-macos-v1.0.0.tar.gz`, `clawdesk-runner-linux-v1.0.0.tar.gz` ve `SHA256SUMS.txt`) doğrudan indirebilirsiniz.

```bash
mkdir -p ~/scripts
cp scripts/mac.sh scripts/linux.sh scripts/claude-guard.py \
   scripts/stream-format.py scripts/config-manager.py ~/scripts/
chmod +x ~/scripts/mac.sh ~/scripts/linux.sh ~/scripts/config-manager.py

# Kendi sunucunuza (veya https://claw.aydinacar.net/api/dev adresine) bağlayın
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

Destek olmak, kahve ısmarlamak ya da ticari lisans almak için aşağıdaki bağlantıları kullanabilirsiniz:

- **Kahve Ismarla (Türkiye Kart / PayPal ve Destekçi Kartı):** [kahve.aydinacar.net/?k=clawdesk](https://kahve.aydinacar.net/?k=clawdesk) (Türkiye'de 200 / 600 / 1.000 TL, 2.000 TL Sponsor logo duvarı; İngilizce/PayPal için [coffee.aydinacar.net](https://coffee.aydinacar.net/?k=clawdesk))
- **PayPal.Me (Doğrudan):** [paypal.me/myzeqaydin](https://www.paypal.com/paypalme/myzeqaydin) (`myzeqaydin@gmail.com`)
- **Ticari Lisans (yıllık $300, 10+ ekip):** [PayPal.Me ile $300 öde](https://www.paypal.com/paypalme/myzeqaydin/300USD) (ödeme notuna şirket adınızı ve e-posta adresinizi yazın). Fatura için önce [myzeqaydin@gmail.com](mailto:myzeqaydin@gmail.com?subject=ClawDesk%20Commercial%20License) adresine yazabilirsiniz.

## Sponsorlar

ClawDesk geliştirmesine destek verip logonuzu hem burada hem [kahve.aydinacar.net](https://kahve.aydinacar.net/?k=clawdesk#sponsor) üzerinde gösterebilirsiniz:

[![Sponsorlar](https://kahve.aydinacar.net/sponsors.svg)](https://kahve.aydinacar.net/?k=clawdesk#sponsor)
