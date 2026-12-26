<template>
  <div ref="kok" class="portal-view-wrapper">
    <div class="max-w-3xl mx-auto space-y-6" v-if="store.project">
    <!-- Header — gömülü kipte YOK: bağlamı dışarıdaki sayfa verir; Claw projesinin iç adı ve açıklaması müşteriye gitmez -->
    <div v-if="!gomulu" class="text-center py-4">
      <div class="w-12 h-12 rounded-xl bg-gradient-to-br from-indigo-500 to-purple-600 flex items-center justify-center text-white text-xl mx-auto mb-3">🤖</div>
      <h1 class="text-2xl font-bold text-white">{{ store.project.name }}</h1>
      <p v-if="store.portal" class="text-indigo-400 text-sm mt-1">👤 {{ store.portal.name }}</p>
      <p class="text-gray-500 text-sm mt-1">{{ store.project.description }}</p>
      <div class="mt-3">
        <button type="button" class="text-xs px-2.5 py-1 rounded-full border border-white/15 text-gray-300 hover:text-white cursor-pointer" @click="toggleLocale">
          {{ locale === 'en' ? 'EN / TR' : 'TR / EN' }}
        </button>
      </div>
    </div>

    <!-- Stats -->
    <div class="grid grid-cols-3 gap-3">
      <div class="text-center p-4 glass rounded-xl"><div class="text-2xl font-bold text-white">{{ store.stats.total }}</div><div class="text-xs text-gray-500">{{ t('portal.statTotal') }}</div></div>
      <div class="text-center p-4 glass rounded-xl"><div class="text-2xl font-bold text-orange-400">{{ store.stats.open }}</div><div class="text-xs text-gray-500">{{ t('portal.statOpen') }}</div></div>
      <div class="text-center p-4 glass rounded-xl"><div class="text-2xl font-bold text-green-400">{{ store.stats.done }}</div><div class="text-xs text-gray-500">{{ t('portal.statDone') }}</div></div>
    </div>

    <!-- Bu ayın Claw çalışma süresi (docs/IS-SURESI.md) -->
    <div v-if="ayKutusu" data-test="portal-ay-suresi" class="glass rounded-xl px-4 py-3 flex items-center justify-between gap-3" :title="SURE_NOTU">
      <span class="text-xs text-gray-400">⏱ {{ ayKutusu.baslik }}</span>
      <span class="text-white font-semibold text-sm whitespace-nowrap shrink-0">{{ ayKutusu.deger }}</span>
    </div>

    <!-- Telegram Bildirimleri — tek kullanımlık kodla bağlanır (sohbet kimliği elle yazılmaz) -->
    <div v-if="store.portal && store.telegram_bot_username" data-test="portal-telegram" class="glass rounded-2xl p-4 space-y-3">
      <div class="flex items-center justify-between gap-3">
        <h2 class="text-white font-medium flex items-center gap-2">
          <div class="w-6 h-6 rounded bg-blue-500/20 text-blue-400 flex items-center justify-center text-xs">✈️</div>
          Telegram Bildirimleri
        </h2>
        <span class="text-xs" :class="store.portal.telegram_linked ? 'text-green-400' : 'text-gray-500'">
          {{ store.portal.telegram_linked ? 'Bağlı ✓' : 'Bağlı değil' }}
        </span>
      </div>
      <template v-if="store.portal.telegram_linked">
        <p class="text-xs text-gray-400">Talepleriniz ilerledikçe ve sizden karar gerektiğinde Telegram'dan haber alırsınız.</p>
        <button @click="unlinkTelegram" :disabled="telegramBusy" class="text-xs text-gray-400 hover:text-red-300 cursor-pointer">Bağlantıyı kaldır</button>
      </template>
      <template v-else>
        <p class="text-xs text-gray-400">Talepleriniz ilerledikçe haber almak için Telegram'ı bağlayın.</p>
        <button v-if="!telegramLink" @click="linkTelegram" :disabled="telegramBusy"
          class="bg-indigo-500 hover:bg-indigo-600 text-white px-4 py-2 rounded-lg text-sm font-medium transition-colors disabled:opacity-50 cursor-pointer">
          Telegram'ı bağla
        </button>
        <div v-else class="space-y-2 text-sm">
          <p class="text-gray-300">Aşağıdaki bağlantıyı açıp Telegram'da <b>Başlat</b>'a basın, sonra "Kontrol et"e dokunun.</p>
          <div class="flex flex-wrap gap-2">
            <a :href="telegramLink" target="_blank" rel="noopener" class="bg-indigo-500 hover:bg-indigo-600 text-white px-4 py-2 rounded-lg text-sm font-medium">Telegram'da aç</a>
            <button @click="checkTelegram" :disabled="telegramBusy" class="px-4 py-2 rounded-lg text-sm bg-white/5 border border-white/10 text-gray-200 hover:bg-white/10 cursor-pointer">Kontrol et</button>
          </div>
          <p class="text-xs text-gray-500">Bağlantı 15 dakika geçerlidir.</p>
        </div>
      </template>
      <div v-if="telegramMessage" data-test="portal-telegram-message" class="text-xs" :class="telegramError ? 'text-red-400' : 'text-green-400'">{{ telegramMessage }}</div>
    </div>

    <!-- New Todo Form -->
    <div class="glass rounded-2xl p-6 space-y-4">
      <h2 class="text-lg font-semibold text-white">✍️ {{ t('portal.newRequest') }}</h2>

      <!-- Mobile App Notice removed for generic open-source edition -->
      <p data-test="portal-kisisel-uyari" class="text-xs text-gray-400">{{ t('portal.subtitle') }}</p>

      <textarea v-model="desc" rows="3" :placeholder="t('portal.reqDesc')"
        class="bg-gray-950 border border-gray-700 rounded-lg px-3 py-2.5 text-white text-sm w-full resize-none focus:border-indigo-500 focus:outline-none"></textarea>

      <!-- Image Drop Zone -->
      <div>
        <label class="block text-sm text-gray-400 mb-2">📎 {{ t('portal.dropLabel') }}</label>
        <div @click="$refs.fileInput.click()" @dragover.prevent="dragOver=true" @dragleave="dragOver=false" @drop.prevent="handleDrop"
          class="border-2 border-dashed rounded-xl p-6 text-center cursor-pointer transition-all"
          :class="dragOver ? 'border-indigo-500 bg-indigo-500/10' : 'border-gray-700 hover:border-indigo-500 hover:bg-indigo-500/5'">
          <div class="text-gray-500 text-sm">
            <span class="text-2xl block mb-2">📋</span>
            <template v-if="locale === 'en'">
              {{ t('portal.dropPaste') }} <strong class="text-gray-400">Ctrl+V</strong>, {{ t('portal.dropOrDrag') }} <strong class="text-gray-400 underline">{{ t('portal.dropBrowse') }}</strong>
            </template>
            <template v-else>
              <strong class="text-gray-400">Ctrl+V</strong> {{ t('portal.dropPaste') }} <strong class="text-gray-400">{{ t('portal.dropOrDrag') }}</strong> <strong class="text-gray-400 underline">{{ t('portal.dropBrowse') }}</strong>
            </template>
          </div>
        </div>
        <input ref="fileInput" type="file" multiple accept="image/*" class="hidden" @change="handleFileSelect">

        <!-- Previews -->
        <div v-if="imagePreviews.length" class="flex flex-wrap gap-3 mt-3">
          <div v-for="(img, i) in imagePreviews" :key="i" class="relative group">
            <img :src="img.preview" class="w-20 h-20 object-cover rounded-lg border border-white/10">
            <button @click="removeImage(i)" type="button"
              class="absolute -top-2 -right-2 w-5 h-5 bg-red-500 text-white rounded-full text-xs flex items-center justify-center opacity-0 group-hover:opacity-100 transition-opacity cursor-pointer">✕</button>
          </div>
        </div>
      </div>

      <div class="flex gap-3">
        <select v-model="priority" class="bg-gray-950 border border-gray-700 rounded-lg px-3 py-2.5 text-white text-sm focus:border-indigo-500 focus:outline-none">
          <option value="low">{{ t('proj.prioLow') }}</option>
          <option value="medium">{{ t('proj.prioMedium') }}</option>
          <option value="high">{{ t('proj.prioHigh') }}</option>
          <option value="critical">{{ t('proj.prioCritical') }}</option>
        </select>
        <button @click="submitTodo" :disabled="!desc.trim() || submitting"
          class="flex-1 py-2.5 rounded-lg font-semibold text-sm bg-gradient-to-r from-indigo-500 to-purple-600 text-white hover:from-indigo-600 hover:to-purple-700 disabled:opacity-40 transition-all cursor-pointer">
          {{ submitting ? t('portal.submitting') : t('portal.submit') }}
        </button>
      </div>
      <p v-if="submitError" data-test="portal-submit-error" class="text-sm text-red-400">{{ submitError }}</p>
    </div>

    <!-- Todo List -->
    <div class="space-y-3">
      <div v-for="todo in store.todos" :key="todo.id" class="glass rounded-xl p-5">
        <div class="flex items-center gap-2 mb-2 flex-wrap">
          <span class="badge" :class="`badge-${todo.status}`">{{ durumEtiketi(todo, locale) }}</span>
          <span class="badge" :class="`badge-${todo.priority}`">{{ priorityLabel(todo.priority) }}</span>
          <span class="text-[11px] text-gray-600 ml-auto">{{ timeAgo(todo.created_at) }}</span>
        </div>
        <h3 class="text-white font-medium">{{ todo.title }}</h3>
        <p v-if="todo.description" class="text-gray-500 text-sm mt-2 whitespace-pre-line">{{ todo.description }}</p>
        <p v-if="isSuresiEtiketi(todo.work_seconds)" data-test="portal-is-suresi" class="text-xs text-gray-400 mt-2" :title="SURE_NOTU">{{ isSuresiEtiketi(todo.work_seconds) }}</p>
        <p v-if="tahminEtiketi(todo.estimate)" data-test="portal-tahmin" class="text-xs text-indigo-300/80 mt-1">{{ tahminEtiketi(todo.estimate) }}</p>

        <!-- Karar Kutusu — ajan bir karar noktasına geldi, top sizde -->
        <div v-if="todo.status === 'decision' && todo.decision_question"
          class="mt-3 rounded-xl border border-amber-500/40 bg-amber-500/10 p-4 space-y-3">
          <div class="text-amber-200 text-sm font-semibold flex items-center gap-2">
            <template v-if="kararCevaplandi(todo)"><span>✅</span> Karar verildi · runner sırası gelince iş sürecek</template>
            <template v-else><span>🤔</span> Kararınız bekleniyor</template>
          </div>
          <p class="text-amber-100/90 text-sm whitespace-pre-line break-words">{{ todo.decision_question }}</p>

          <!-- Sorunun görselleri (sahne/set onayı); tıklayınca tam boy -->
          <div v-if="gorselAdresleri(kararKoku, todo).length" data-test="portal-karar-gorselleri" class="grid grid-cols-3 sm:grid-cols-4 gap-2">
            <a v-for="(src, i) in gorselAdresleri(kararKoku, todo)" :key="src" :href="src" target="_blank" rel="noopener">
              <img :src="src" :alt="`Karar görseli ${i + 1}`" loading="lazy"
                class="w-full aspect-[9/16] object-cover rounded-lg border border-amber-500/30 hover:border-amber-300 transition-all cursor-zoom-in">
            </a>
          </div>

          <!-- Cevap verilmiş: iş yeniden ajanda -->
          <div v-if="todo.decision_answer" class="rounded-lg bg-emerald-500/10 border border-emerald-500/30 p-3">
            <div class="text-emerald-300 text-sm font-medium">✅ Kararınız iletildi — ajan kaldığı yerden devam edecek</div>
            <div class="text-emerald-100/70 text-xs mt-1 whitespace-pre-line break-words">Cevabınız: {{ todo.decision_answer }}</div>
          </div>

          <!-- Proje sahibine yönelen soru (ör. yayın onayı): portaldan cevaplanmaz -->
          <div v-else-if="sahipKarari(todo) && kararCevaplandi(todo)" data-test="portal-sahip-karar-verildi" class="text-xs text-emerald-200/80">
            ✅ Proje sahibi karar verdi. İş sırası gelince kendiliğinden sürer.
          </div>
          <div v-else-if="sahipKarari(todo)" data-test="portal-sahip-karari" class="text-xs text-amber-100/80">
            🔒 Bu adımda proje sahibinin kararı bekleniyor. Karar verilince iş kendiliğinden sürer.
          </div>

          <!-- Cevap bekleniyor: yalnız kendi portalınızdan yanıtlanabilir -->
          <template v-else-if="store.portal">
            <div v-if="todo.decision_options?.length" class="flex flex-wrap gap-2">
              <button v-for="(opt, i) in todo.decision_options" :key="i" type="button"
                @click="sendDecision(todo, opt)" :disabled="decisionSending === todo.id"
                class="px-3 py-1.5 rounded-lg text-xs font-medium bg-amber-500/20 hover:bg-amber-500/30 text-amber-100 border border-amber-500/50 transition-colors disabled:opacity-40 cursor-pointer">
                {{ opt }}
              </button>
            </div>

            <textarea v-model="decisionDrafts[todo.id]" rows="2" placeholder="Ya da kendi cevabınızı yazın…"
              class="bg-gray-950 border border-amber-500/30 rounded-lg px-3 py-2 text-white text-sm w-full resize-none focus:border-amber-400 focus:outline-none"></textarea>

            <div class="flex items-center gap-2 flex-wrap">
              <button type="button" @click="sendDecision(todo, decisionDrafts[todo.id])"
                :disabled="!decisionDrafts[todo.id]?.trim() || decisionSending === todo.id"
                class="px-4 py-2 rounded-lg text-sm font-semibold bg-gradient-to-r from-amber-500 to-orange-600 text-white hover:from-amber-400 hover:to-orange-500 disabled:opacity-40 transition-all cursor-pointer">
                {{ decisionSending === todo.id ? 'Gönderiliyor…' : 'Kararı Gönder' }}
              </button>
              <span v-if="decisionErrors[todo.id]" class="text-xs text-red-400">{{ decisionErrors[todo.id] }}</span>
            </div>
          </template>

          <!-- Ana portalda (kişisel bağlantı olmadan) karar verilemez -->
          <div v-else class="text-xs text-amber-100/70">
            Bu karar, talebi açan kişinin portal bağlantısından veya yönetim panelinden yanıtlanır.
          </div>
        </div>

        <!-- Images -->
        <div v-if="isGorselAdresleri(kararKoku, todo).length" data-test="portal-is-gorselleri" class="flex flex-wrap gap-2 mt-3">
          <a v-for="src in isGorselAdresleri(kararKoku, todo)" :key="src" :href="src" target="_blank" rel="noopener">
            <img :src="src" class="w-24 h-24 object-cover rounded-lg border border-white/10 hover:border-indigo-500 transition-all cursor-zoom-in">
          </a>
        </div>

        <!-- Comments -->
        <div v-if="todo.comments?.length" class="mt-3 pt-3 border-t border-white/5 space-y-2">
          <div v-for="c in todo.comments" :key="c.id" class="text-sm">
            <span class="text-indigo-400 font-medium text-xs">{{ c.author }}</span>
            <span class="text-gray-600 text-xs mx-1">· {{ timeAgo(c.created_at) }}</span>
            <p class="text-gray-400 mt-0.5">{{ c.body }}</p>
          </div>
        </div>
      </div>

      <div v-if="!store.todos.length" class="text-center py-16 text-gray-600">
        <div class="text-4xl mb-3">📭</div><p>Henüz talep yok. İlk talebinizi yukarıdan ekleyin!</p>
      </div>
    </div>
  </div>

    <div v-else-if="store.loading" class="text-center py-20 text-gray-500">Yükleniyor...</div>
    <div v-else-if="store.invalidLink" class="max-w-md mx-auto text-center py-20">
      <div class="text-4xl mb-3">🔒</div>
      <h1 class="text-lg font-semibold text-white">Bu bağlantı geçerli değil</h1>
      <p class="text-sm text-gray-400 mt-2">Portal yalnız size özel bağlantıyla açılır. Bağlantınızı proje sahibinden isteyin.</p>
    </div>
  </div>
</template>

<script setup>
import { ref, computed, onMounted, onBeforeUnmount, watch } from 'vue'
import { usePortalStore } from '../stores/portalStore'
import { useI18n } from '../lib/i18n.js'
import { isSuresiEtiketi, ayToplami, tahminEtiketi, SURE_NOTU } from '../lib/workTime.js'
import { sahipKarari, gorselAdresleri, isGorselAdresleri, portalKoku } from '../lib/kararGorsel.js'
import { durumEtiketi, kararCevaplandi } from '../lib/todoDurum.js'

const props = defineProps({ clientKey: String, portalToken: String, gomulu: { type: Boolean, default: false } })
const store = usePortalStore()
const { t, locale, toggleLocale } = useI18n()
// Bu ayın Claw çalışma süresi kutusu (sunucu alanı yoksa gösterilmez)
const ayKutusu = computed(() => ayToplami(store.work, locale.value))

const desc = ref('')
const priority = ref('medium')
const submitting = ref(false)
const dragOver = ref(false)
const imagePreviews = ref([]) // { preview: dataURL, file?: File, base64?: string }

// Telegram (kodla bağlama)
const telegramLink = ref('')
const telegramBusy = ref(false)
const telegramMessage = ref('')
const telegramError = ref(false)

// Karar görsellerinin kökü (portalın kendi ucu; bozuk anahtar/belirteçte null → görsel gösterilmez)
const kararKoku = computed(() => portalKoku(props.clientKey, props.portalToken))
const load = () => store.fetchPortal(props.clientKey, props.portalToken)
onMounted(load)

// Gömülü kipte yükseklik dışarıdaki sayfaya bildirilir (iframe kendini uzatsın). Yalnız sayı gider, sır yok; alıcı
// kaynağı (origin + source) kendisi doğrular. İçeriğin yüksekliği ölçülür: gövdenin min-height'i ölçüyü büyütmesin.
const kok = ref(null)
let gozcu = null
onMounted(() => {
    if (!props.gomulu || window.parent === window || typeof ResizeObserver === 'undefined') return
    gozcu = new ResizeObserver(() => {
        const yukseklik = Math.ceil(kok.value?.getBoundingClientRect().height || 0) + 24
        window.parent.postMessage({ tur: 'claw-portal-yukseklik', yukseklik }, '*')
    })
    if (kok.value) gozcu.observe(kok.value)
})
onBeforeUnmount(() => gozcu?.disconnect())
watch(() => [props.clientKey, props.portalToken], load)


// Image handling
const addImagePreview = (dataURL, file = null) => {
    imagePreviews.value.push({ preview: dataURL, file, base64: file ? null : dataURL })
}
const removeImage = (i) => imagePreviews.value.splice(i, 1)

const handleFileSelect = (e) => {
    for (const f of e.target.files) {
        if (!f.type.startsWith('image/')) continue
        const reader = new FileReader()
        reader.onload = (ev) => addImagePreview(ev.target.result, f)
        reader.readAsDataURL(f)
    }
}

const handleDrop = (e) => {
    dragOver.value = false
    for (const f of e.dataTransfer.files) {
        if (!f.type.startsWith('image/')) continue
        const reader = new FileReader()
        reader.onload = (ev) => addImagePreview(ev.target.result, f)
        reader.readAsDataURL(f)
    }
}

// Clipboard paste
if (typeof document !== 'undefined') {
    document.addEventListener('paste', (e) => {
        for (const item of (e.clipboardData?.items || [])) {
            if (item.type.startsWith('image/')) {
                e.preventDefault()
                const blob = item.getAsFile()
                const reader = new FileReader()
                reader.onload = (ev) => addImagePreview(ev.target.result)
                reader.readAsDataURL(blob)
            }
        }
    })
}

// Bağlantının süresi doldu ya da kapatıldı (404): kısa erişim (pak_) süreyle sınırlıdır (docs/PORTAL-WIDGET.md "Kısa erişim").
// Yazılan metin silinmez; gömülü kipte dışarıdaki sayfaya haber verilir (yalnız tür gider, sır yok), o sayfa kutuyu yenileyebilir.
const SURESI_DOLDU = 'Bu kutunun süresi doldu ya da kapatıldı. Yazdığınız metin duruyor: sayfayı yenileyip tekrar gönderin.'
const suresiDolduMu = (e) => e?.response?.status === 404
const suresiDolduBildir = () => {
    if (props.gomulu && window.parent !== window) window.parent.postMessage({ tur: 'claw-portal-suresi-doldu' }, '*')
}
const submitError = ref('')

const submitTodo = async () => {
    if (!desc.value.trim()) return
    submitting.value = true
    submitError.value = ''
    try {
        const fd = new FormData()
        fd.append('description', desc.value)
        fd.append('priority', priority.value)

        const pastedBase64 = imagePreviews.value.filter(i => i.base64).map(i => i.base64)
        const files = imagePreviews.value.filter(i => i.file)

        if (pastedBase64.length) fd.append('pasted_images', JSON.stringify(pastedBase64))
        files.forEach(f => fd.append('images[]', f.file))

        await store.createTodo(props.clientKey, props.portalToken, fd)
        desc.value = ''
        imagePreviews.value = []
    } catch (e) {
        if (suresiDolduMu(e)) {
            submitError.value = SURESI_DOLDU
            suresiDolduBildir()
        } else {
            submitError.value = e?.response?.data?.message || 'Talebiniz gönderilemedi, lütfen tekrar deneyin.'
        }
    } finally { submitting.value = false }
}

const telegramSay = (text, isError = false) => {
    telegramMessage.value = text
    telegramError.value = isError
}

const linkTelegram = async () => {
    telegramBusy.value = true
    telegramSay('')
    try {
        const r = await store.linkTelegram(props.clientKey, props.portalToken)
        telegramLink.value = r.deep_link
    } catch (e) {
        telegramSay(e.response?.data?.message || 'Bağlantı oluşturulamadı.', true)
    } finally { telegramBusy.value = false }
}

const checkTelegram = async () => {
    telegramBusy.value = true
    try {
        await load()
        if (store.portal?.telegram_linked) {
            telegramLink.value = ''
            telegramSay('Telegram bağlandı ✓')
        } else {
            telegramSay('Henüz bağlanmadı. Telegram\'da "Başlat"a bastığınızdan emin olun.', true)
        }
    } finally { telegramBusy.value = false }
}

const unlinkTelegram = async () => {
    telegramBusy.value = true
    try {
        await store.unlinkTelegram(props.clientKey, props.portalToken)
        telegramSay('Bağlantı kaldırıldı.')
    } catch (e) {
        telegramSay('Kaldırılamadı.', true)
    } finally { telegramBusy.value = false }
}

// Karar mekanizması — ajan karar noktasına gelince todo 'decision'a düşer
const decisionDrafts = ref({})
const decisionErrors = ref({})
const decisionSending = ref(null)

const sendDecision = async (todo, answer) => {
    const text = (answer || '').trim()
    if (!text || decisionSending.value) return
    decisionSending.value = todo.id
    decisionErrors.value = { ...decisionErrors.value, [todo.id]: '' }
    try {
        // Gördüğü sorunun sürümü gider: soru bu arada yenilendiyse eski cevap yazılmaz (409)
        await store.answerDecision(props.clientKey, props.portalToken, todo.id, text, todo.decision_version)
        decisionDrafts.value = { ...decisionDrafts.value, [todo.id]: '' }
    } catch (e) {
        if (suresiDolduMu(e)) suresiDolduBildir()
        decisionErrors.value = {
            ...decisionErrors.value,
            [todo.id]: suresiDolduMu(e) ? SURESI_DOLDU : (e.response?.data?.message || 'Kararınız gönderilemedi, lütfen tekrar deneyin.'),
        }
    } finally {
        decisionSending.value = null
    }
}

const priorityLabel = (p) => ({
  low: t('proj.prioLow'), medium: t('proj.prioMedium'), high: t('proj.prioHigh'), critical: t('proj.prioCritical'),
}[p] || p)
const timeAgo = (d) => {
    if (!d) return ''
    const diff = Math.floor((Date.now() - new Date(d)) / 1000)
    if (diff < 60) return 'az önce'
    if (diff < 3600) return `${Math.floor(diff / 60)} dk önce`
    if (diff < 86400) return `${Math.floor(diff / 3600)} saat önce`
    return `${Math.floor(diff / 86400)} gün önce`
}
</script>
