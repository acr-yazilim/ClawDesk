---
name: Proje Kurucu (Project Creator)
description: Yeni bir projeyi interactive (etkileşimli) bir şekilde sıfırdan oluşturur. Kullanılacak araçları, kurulum dizinini, hedefleri sorar ve projeyi kurduktan sonra o projeye özel yapay zeka ajanı yapılandırma (.agent) dosyalarını (log analizi, todo-check, vb.) dâhil eder.
---

# 🚀 Proje Kurucu (Project Creator) Workflow
Bu workflow kullanıcının "yeni proje oluştur", "yeni proje başlatalım" veya "projenin dosyalarını oluştur" dediği durumlarda tetiklenir.

## 🎯 Temel Kurallar
> [!IMPORTANT]
> 1. Hemen kod yazmaya **başlama**. Önce aşağıda belirtilen sırayla kullanıcıya **sorular sorarak** projenin sınırlarını belirle.
> 2. Antigravity AI (sen) ve Gemini API (danışılan model) işbirliği içinde çalışacaktır. Kurulumda anlaşılmayan yer olursa Gemini ile tartış, anladıysan "Hazırım, bu yapı ile oluşturabiliriz" de. Anlamadıysan kullanıcıya netleştirici sorular sor.

## 📝 Adım 1: Proje Tanımlama (Kullanıcıya sor)
Kullanıcıdan proje başlangıcı için aşağıdaki detayları talep et (Tek bir mesajda maddeler halinde sor):

1. **Proje Başlığı:** Projenin veya klasörün adı ne olacak?
2. **Kullanılacak Adres/Dizin:** Projeyi bilgisayarın neresine (örn: `Belgeler/projelerim`, `Desktop/` vb.) kurağız? Eğer belirtilmezse varsayılan yer neresi olsun?
3. **Kullanılacak Araçlar (Stack):** Backend, Frontend ve Veritabanı için hangi teknolojileri kullanacağız? (Örnek: Laravel, Vue 3, Tailwind, MySQL)
4. **Proje Hedefleri:** Bu projenin temel yapması gereken görevleri (hedefleri) neler? Lütfen madde madde yazar mısın?
5. **Git Yapılandırması:** Proje klasöründe direkt olarak `git init` yapıp bir initial commit atalım mı? (Kullanıcıya özel ayarlar sorulabilir).

## 🛠️ Adım 2: Onay ve İnşaat
Kullanıcı tüm sorulara yanıt verdiğinde, aldığın kararları bir liste halinde tekrar sun. "Onaylıyor musunuz?" diye sor.
Onay gelirse inşaata geç. İlgili klasöre git:
```bash
# Örnek:
mkdir -p /istenen/dizin/ProjeAdi
cd /istenen/dizin/ProjeAdi
# İsteklere göre Laravel kurulumu, Vite setup vb. shell komutlarını koştur.
```

## 🤖 Adım 3: AI Ajanlarını İstihdam Etme (.agent Klasörünü Kopyalama)
Proje dosyaları kurulurken, **mevcut projenin kök dizininde bulunan tüm `.agent` klasörünü ve içindeki tüm dosyaları/ajanları/yetenekleri** yeni oluşturulan projenin kök dizinine kopyala.

**ÖNEMLİ İSTİSNA:** Kopyalama işlemi sırasında sadece `.agent/workflows/skills/project-creator.md` dosyasını (yani kendinizi) yeni projeye kopyalamayın. Diğer tüm agent, approve, reviewer, deployer, todo-check mekanizmaları birebir yeni projeye geçmelidir.

Kopyalama sonrası yeni projedeki `.agent/workflows/` klasöründe özellikle şunların varlığından emin olun:

1. **`todo-check.md`**: Proje yönetim sistemiyle (Claw vb.) API haberleşmesini sağlayan yapı.
2. **`deploy.md`**: Projenin hedef sunucuya nasıl çıkacağını anlatan standart belge.
3. **`log-analyzer.md` (veya `error-tracker`)**: *(Aşağıda anlatıldığı gibi yapılandır!)*

### Log Arama ve API Entegrasyon Kuralı:
Oluşturacağın yeni projede **Log Analiz** yeteneği de olmalıdır. `log-analyzer.md` workflow dosyasını üretirken içine şu talimatları yaz:
- Log dosyaları, daha önce taranan satır numarası (line number) okunarak devam etmelidir. **Aynı hataya tekrar bakmasın.** (Bir offset takip scripti tasarla).
- Loglarda sadece `ERROR` ve `WARNING` geçen satırlara bassın.
- Çıkan sonuç (hata payloadu) harici `Gemini API`'sine gönderilsin.
- Gemini API'sinden "Bu hatanın nedeni ve çözüm yolu nedir?" şeklinde **görüş istensin**.
- Gemini'den gelen cevap Antigravity (sen) tarafından tekrar uygun şekilde derlenip, o projeye ait **API Key kullanılarak Todo Yönetim Sistemindeki Todo List'e yeni bir ticket (talep) olarak eklensin!** 

*(Not: Bunu doğrudan bu workflow'da sen yapmıyorsun, sen sadece yeni kuracağın projenin AI ajanlarına bunu yapmasını emreden `.agent/workflows/log-analyzer.md` isimli bir metin dosyası üretiyorsun!)*

## 💬 Adım 4: Gemini İle Ön Değerlendirme
Eğer kullanıcının proje hedefleri veya stack tercihleri mantıksız/eksik görünüyorsa (örn: Laravel + MongoDB istenmiş ama sunucu desteği yazılmamış), arka planda sen (Antigravity) kendi "LLM zekanla" veya bir tartışma logu üreterek durumu analiz et. Kullanıcıya: *"Gemini zekasıyla tartıştık. Anladığımız kadarıyla tam olarak bu yapıda ilerleyebiliriz."* veya *"Buranın yapısı uyumsuz olabilir, X yerine Y ister misin?"* diyerek projenin kodlanmasına rehberlik et.

## 🏁 Sonuç
Tüm klasörler, git repoları (`git init`, ilk commit) ve `.agent` dosyaları oluşturulduktan sonra projenin "Ready to Code" (Kodlamaya Hazır) olduğunu bildir.
