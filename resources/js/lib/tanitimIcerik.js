// Landing page content in English (default) and Turkish (zero circumflexes).
// Every claim here maps directly to a feature present in this repository.

const CONTENT = Object.freeze({
    en: {
        PARCALAR: Object.freeze([
            {
                ad: 'Self-hosted server',
                baslik: 'Web Panel & Portal',
                metin: 'Stores tasks, client portals, approvals, and tracked time. Never sees your source code or calls any AI API.',
            },
            {
                ad: 'Your computer',
                baslik: 'Desktop Runner',
                metin: 'Leases approved tasks and runs your local Claude Code or Codex CLI inside each project folder.',
            },
            {
                ad: 'Telegram',
                baslik: 'Alerts & Decisions',
                metin: 'Delivers finished tasks, stuck alerts, and interactive question buttons. Reply with one tap.',
            },
        ]),
        AJANLAR: Object.freeze([
            { kimlik: 'designer', ad: 'Planner', metin: 'Reads the task and writes a concrete plan: files, data model, and UI changes.' },
            { kimlik: 'reviewer', ad: 'Reviewer', metin: 'Checks the plan for missing edge cases, risks, and gaps.' },
            { kimlik: 'approver', ad: 'Approver', metin: 'Approves the plan or sends it back for revision. You can keep this step manual.' },
            { kimlik: 'developer', ad: 'Developer', metin: 'Implements the approved plan, edits code, and runs the tests.' },
            { kimlik: 'deployer', ad: 'Deployer', metin: 'Ships the change. If deployment fails, it returns the task to Developer.' },
            { kimlik: 'tester', ad: 'Tester', metin: 'Verifies the release. Opens a new bug task whenever something breaks.' },
        ]),
        KULLANIMLAR: Object.freeze([
            {
                baslik: 'Web agencies & freelancers',
                metin: 'Embed a support widget on client sites. Review requests, add owner notes, and let your local runner ship approved fixes.',
            },
            {
                baslik: 'Indie hackers & solo devs',
                metin: 'Turn overnight bug reports into queued tasks. Approve from Telegram in the morning while your Mac runs the fixes.',
            },
            {
                baslik: 'On-premise teams (5–15+)',
                metin: 'Run everything on your own network. Multiple developer machines lease tasks without colliding or duplicating work.',
            },
        ]),
        KONTROLLER: Object.freeze([
            {
                key: 'approval',
                baslik: 'Approval modes',
                metin: 'Choose automatic, AI approval, or manual owner approval per project. Untrusted portal tasks never bypass your gate.',
            },
            {
                key: 'decisions',
                baslik: 'Interactive decisions',
                metin: 'When an agent is unsure, it pauses and sends a multiple-choice question to Telegram. Answer once and it resumes.',
            },
            {
                key: 'guard',
                baslik: 'Code-level guard hook',
                metin: 'claude-guard.py blocks destructive commands, secret files, and writes outside the project or registered worktrees.',
            },
            {
                key: 'time',
                baslik: 'Estimates & time tracking',
                metin: 'Optional read-only estimate turn before coding begins, plus exact monthly work-time records for every task.',
            },
        ]),
        SSS: Object.freeze([
            {
                soru: 'Where does my source code go?',
                cevap: 'Nowhere. Your code stays on your computer inside your project directory, processed by your own Claude Code or Codex CLI subscription. The server only coordinates task metadata and status.',
            },
            {
                soru: 'How are untrusted client requests kept safe?',
                cevap: 'Client portal submissions are treated as untrusted data. They wait behind your approval gate, sit below your trusted admin_note instructions, and execute under the claude-guard.py PreToolUse hook.',
            },
            {
                soru: 'What happens if my computer is asleep?',
                cevap: 'Approved tasks wait safely in the queue and resume as soon as the runner starts again. If a runner stays silent past your threshold, Telegram notifies you.',
            },
            {
                soru: 'What can clients see in their portal?',
                cevap: 'Only their own requests and statuses via a private link or embedded widget. Other tasks and your internal admin_note guidance stay completely hidden.',
            },
            {
                soru: 'Can multiple computers run tasks at the same time?',
                cevap: 'Yes. Atomic task leases ensure only one runner executes a given task, and parallel workers isolate branches with git worktrees.',
            },
        ]),
    },
    tr: {
        PARCALAR: Object.freeze([
            {
                ad: 'Kendi sunucunuz',
                baslik: 'Web Panel ve Portal',
                metin: 'Görevleri, müşteri portallarını, onayları ve süre kayıtlarını tutar. Kaynak kodunuzu görmez ve yapay zeka API çağrısı yapmaz.',
            },
            {
                ad: 'Bilgisayarınız',
                baslik: 'Masaüstü Uygulaması',
                metin: 'Onaylı işleri sunucudan kiralar ve proje klasörünüzde kendi Claude Code veya Codex CLI aracınızı çalıştırır.',
            },
            {
                ad: 'Telegram',
                baslik: 'Uyarı ve Karar',
                metin: 'Biten işler, takılan işler ve ajanın karar soruları buraya düşer. Tek dokunuşla cevaplarsınız.',
            },
        ]),
        AJANLAR: Object.freeze([
            { kimlik: 'designer', ad: 'Planlayıcı', metin: 'Görevi okur ve uygulama planı yazar: dosyalar, veri modeli ve ekran değişiklikleri.' },
            { kimlik: 'reviewer', ad: 'İnceleyici', metin: 'Planı inceler; eksikleri, kenar durumları ve riskleri listeler.' },
            { kimlik: 'approver', ad: 'Onaylayıcı', metin: 'Planı onaylar ya da düzeltilsin diye geri gönderir. Bu adımı elle tutabilirsiniz.' },
            { kimlik: 'developer', ad: 'Geliştirici', metin: 'Onaylı planı uygular, kodu yazar ve testleri çalıştırır.' },
            { kimlik: 'deployer', ad: 'Yayıncı', metin: 'Değişikliği yayına alır. Hata olursa işi geliştiriciye geri verir.' },
            { kimlik: 'tester', ad: 'Testçi', metin: 'Yayını dener. Sorun bulursa yeni bir görev açar.' },
        ]),
        KULLANIMLAR: Object.freeze([
            {
                baslik: 'Ajanslar ve freelancer geliştiriciler',
                metin: 'Müşteri sitesine destek kutusu gömün. Talepleri inceleyip notunuzu ekleyin, onaylı işleri yerel çalıştırıcı bitirsin.',
            },
            {
                baslik: 'Tek başına ürün geliştirenler',
                metin: 'Gece gelen hata bildirimlerini sırada toplayın. Sabah Telegram üzerinden onaylayın, bilgisayarınız çözsün.',
            },
            {
                baslik: 'İç ağda çalışan ekipler (5–15+)',
                metin: 'Her şeyi kendi ağınızda tutun. Birden çok geliştirici makinesi işleri çakışmadan çekip yürütür.',
            },
        ]),
        KONTROLLER: Object.freeze([
            {
                key: 'approval',
                baslik: 'Onay modu',
                metin: 'Proje başına otomatik, yapay zeka ya da elle yönetici onayı seçin. Müşteri talebi kapıyı geçemez.',
            },
            {
                key: 'decisions',
                baslik: 'Karar soruları',
                metin: 'Ajan emin olmadığı yerde durur ve Telegram üzerinden seçenekli soru sorar. Cevap verince kaldığı yerden sürer.',
            },
            {
                key: 'guard',
                baslik: 'Güvenlik kapısı',
                metin: 'claude-guard.py yıkıcı komutları, gizli dosyaları ve proje klasörü dışına yazmayı kod düzeyinde engeller.',
            },
            {
                key: 'time',
                baslik: 'Tahmin ve süre kaydı',
                metin: 'Kodlamadan önce salt-okur süre tahmini alın ve her görevin gerçek aylık süresini otomatik kaydedin.',
            },
        ]),
        SSS: Object.freeze([
            {
                soru: 'Kaynak kodum nereye gider?',
                cevap: 'Hiçbir yere gitmez. Kod bilgisayarınızda, kendi proje klasörünüzde durur ve kendi Claude Code veya Codex aboneliğinizle işlenir. Sunucu yalnız görev metnini ve durumunu tutar.',
            },
            {
                soru: 'Müşteri istekleri nasıl güvenli hale gelir?',
                cevap: 'Portaldan gelen metin güvenilmeyen veri sayılır. Onay kapısında bekler, yönetici notunuz (admin_note) onun üstünde tutulur ve claude-guard.py koruması altında çalışır.',
            },
            {
                soru: 'Bilgisayarım kapalıysa ne olur?',
                cevap: 'Onaylı görevler sırada bekler; uygulama açılınca kaldığı yerden devam eder. Uzun süre sessiz kalırsa Telegram uyarısı gelir.',
            },
            {
                soru: 'Müşterim neleri görür?',
                cevap: 'Kişisel bağlantısıyla ya da gömülü kutuda yalnız kendi taleplerini ve durumlarını görür. Diğer görevler ve yönetici notları gizlidir.',
            },
            {
                soru: 'Birden çok bilgisayar aynı anda çalışabilir mi?',
                cevap: 'Evet. İş kirası sayesinde aynı görevi yalnız bir makine alır, paralel işçiler git worktree ile ayrı klasörlerde çalışır.',
            },
        ]),
    },
})

export function getLandingContent(code = 'en') {
    return CONTENT[code] || CONTENT.en
}

// Default exports keep backward compatibility for pure unit tests.
export const PARCALAR = CONTENT.en.PARCALAR
export const AJANLAR = CONTENT.en.AJANLAR
export const KULLANIMLAR = CONTENT.en.KULLANIMLAR
export const KONTROLLER = CONTENT.en.KONTROLLER
export const SSS = CONTENT.en.SSS
