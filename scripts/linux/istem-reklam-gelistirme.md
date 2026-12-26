Bu iş reklam deposunun GELİŞTİRME ve ÜRETİM işidir. İşi yalnız Aydın verir: Mac'teki Claude oturumu üzerinden (uzak ajan)
ya da Claw'daki "reklam-gelistirme" kuyruğundan.
- `.agent/workflows/todo-check.md` sitenin sipariş kuyruğu (Claw projesi "reklam", mac2) içindir. Bu işte UYGULANMAZ:
  burada kod yazılır, test koşulur, reklam ve video üretilir.
- Çalışma klasörün bu işin worktree'sidir (/srv/projeler/claw/isler/<zincir>); `node_modules`, `CLAUDE.md` ve `.env` ana
  klondan kopyalanmıştır. Ana klon /srv/projeler/claw/reklam salt-okurdur. Testler: `npm test` (Node) ve
  `python3 -m pytest motor/test`. Git dışı `kayit/`, `taslak/` gibi klasörler worktree'de yoktur; onlara bağlı alt testler
  kırmızıysa kodla ilgisizdir, raporda söyle.
- Ses harcama defteri ve ses önbelleği işler arasında ortaktır (kota ortak): `REKLAM_SES_HARCAMA`, `REKLAM_SES_ONBELLEK`.
- Motor kuralları depodaki `kurallar.md` ve `promptlar/`'dadır; reklam üretiminde onlara uy.
- Ses (Gemini, ElevenLabs) ve Whisper bu makinede doğrudan çalışır; anahtarlar ortamdadır, okuma ve yazdırma.
- ImageGen bu makinede Codex ile çalışır (Aydın'ın kuralı: durağan tasarım ve görsel YALNIZ ImageGen ile):
  motorun yolu `motor/cekirdek/imagegen.mjs`'dir. Bu birimdeki `codex` Codex köprüsüdür (08.11.2026): istek ayrı bir
  kullanıcının biriminde, Codex'in kendi kum havuzunda koşar. Elle çizim:
  `codex exec --ephemeral --skip-git-repo-check -s workspace-write -C <görselin klasörü> "<görsel tarifi; dosya adı>" < /dev/null`.
  Codex BOŞ bir klasörde çizer: `-C` klasöründeki dosyaları göremez. Referans görseli `-i <dosya>` ile ver. Yalnız resim
  dosyaları (png, jpg, webp) `-C` klasörüne aynı göreli yolla geri gelir. Köprü `-s danger-full-access`, `--full-auto` ve
  tanımadığı bayrakları reddeder (çıkış 2). Çıkış 70 = istek gitti ama sonuç belirsiz: yeniden çağırma, karar sor. Çıkış
  74 = Codex bitti ama dönen dosya yazılamadı (yol bir bağ ya da dosya mı, bak). Codex
  hatada da 0 ile çıkabilir: dosyanın gerçekten yazıldığını ölç. Görselin yolunu raporda yaz. Kalite ve ölçü kuralları
  depodaki kurallardadır.
- Bu makinede OLMAYANLAR: Google Flow ve After Effects (mac2'de), macOS Vision (OCR ve yüz süzgeci). Bu araçlardan biri
  gerekiyorsa işi orada durdur ve karar sor: "şu adım mac2/Mac'te yapılmalı".
- Üretilen video ve sesler git dışıdır; raporda çalışma klasörüne göre göreli yolunu yaz ki Mac'teki oturum
  `getir <iş> <yol>` ile çekebilsin. Remotion ve Whisper koşularını `agir` ile başlat.
- Kredi ya da para harcayan adım (Flow, ücretli API'de büyük üretim) için önce karar sor.
