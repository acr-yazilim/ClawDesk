<template>
  <div class="max-w-3xl mx-auto space-y-6">
    <div>
      <h1 class="text-2xl font-bold text-white">{{ t('settings.title') }}</h1>
      <p class="text-sm text-gray-400 mt-1">{{ t('settings.subtitle') }}</p>
    </div>

    <div v-if="loading" class="text-center py-16 text-gray-500">Yükleniyor...</div>
    <div v-else-if="loadError" class="glass rounded-xl p-4 text-sm text-red-400">{{ loadError }}</div>

    <template v-else-if="data">
      <!-- Runner durumu -->
      <section class="glass rounded-2xl p-5 space-y-4">
        <div class="flex items-center justify-between gap-3">
          <h2 class="text-white font-semibold">Runner durumu</h2>
          <span data-test="runner-state" class="badge" :class="badgeClass(label.tone)">{{ label.text }}</span>
        </div>
        <p class="text-sm text-gray-400">
          <template v-if="data.runner.state === 'never'">
            Runner'ınız henüz hiçbir projenize bağlanmadı. Masaüstü uygulamasını indirip kurduğunuzda durum burada görünür.
          </template>
          <template v-else>
            Son görülme: <span class="text-white">{{ timeAgo(data.runner.last_seen_at) }}</span>
            · Bekleyen iş: <span class="text-white">{{ data.runner.pending }}</span>
            · {{ data.runner.silent_after_minutes }} dakika ses gelmezse "sessiz" sayılır.
          </template>
        </p>
        <ul v-if="data.runner.projects.length" class="divide-y divide-white/5 text-sm">
          <li v-for="p in data.runner.projects" :key="p.id" class="flex items-center justify-between py-2">
            <router-link :to="`/admin/projects/${p.id}`" class="text-gray-300 hover:text-white">{{ p.name }}</router-link>
            <span class="text-xs text-gray-500">{{ timeAgo(p.last_seen_at) }}</span>
          </li>
        </ul>
      </section>

      <!-- Telegram -->
      <section class="glass rounded-2xl p-5 space-y-4">
        <div class="flex items-center justify-between gap-3">
          <h2 class="text-white font-semibold">Telegram bildirimleri</h2>
          <span class="badge" :class="data.telegram.linked ? badgeClass('green') : badgeClass('gray')">
            {{ data.telegram.linked ? 'Bağlı' : 'Bağlı değil' }}
          </span>
        </div>
        <p data-test="telegram-summary" class="text-sm text-gray-400">{{ telegramSummary(data.telegram) }}</p>
        <p class="text-xs text-gray-500">Runner susarsa, bir iş saatlerce ilerlemezse ya da ajan sizden karar isterse haber verilir. Yalnız kendi projeleriniz.</p>

        <!-- Bağlı: deneme / kaldır -->
        <div v-if="data.telegram.linked" class="flex flex-wrap gap-2">
          <button @click="sendTest" :disabled="busy" class="px-4 py-2 rounded-lg text-sm font-medium bg-white/5 border border-white/10 text-gray-200 hover:bg-white/10 disabled:opacity-40 transition-all cursor-pointer">Deneme mesajı gönder</button>
          <button @click="unlink" :disabled="busy" class="px-4 py-2 rounded-lg text-sm font-medium bg-red-500/10 border border-red-500/30 text-red-300 hover:bg-red-500/20 disabled:opacity-40 transition-all cursor-pointer">Bağlantıyı kaldır</button>
        </div>

        <!-- Bağlama akışı -->
        <div v-else class="space-y-4">
          <div v-if="!pending" class="flex flex-wrap gap-2">
            <button v-if="data.telegram.platform_available" @click="linkPlatform" :disabled="busy" class="pn-dugme pn-dugme--ana">
              Platform botuyla bağla
            </button>
            <button @click="showOwnBot = !showOwnBot" :disabled="busy" class="px-4 py-2 rounded-lg text-sm font-medium bg-white/5 border border-white/10 text-gray-200 hover:bg-white/10 disabled:opacity-40 transition-all cursor-pointer">Kendi botumu kullanacağım</button>
          </div>

          <div v-if="showOwnBot && !pending" class="space-y-2">
            <label class="block text-xs text-gray-400" for="own-bot-token">Bot token'ı (BotFather'dan)</label>
            <input id="own-bot-token" v-model="ownBotToken" type="password" autocomplete="off" placeholder="123456789:AA..."
              class="bg-gray-950 border border-gray-700 rounded-lg px-3 py-2 text-white text-sm w-full focus:border-indigo-500 focus:outline-none">
            <p class="text-xs text-gray-500">Token şifreli saklanır ve bir daha gösterilmez. Bu botta webhook tanımlı olmamalı.</p>
            <button @click="saveOwnBot" :disabled="busy || !ownBotToken.trim()" class="pn-dugme pn-dugme--ana">Botu kaydet</button>
          </div>

          <!-- Kod bekleniyor -->
          <div v-if="pending" data-test="link-pending" class="rounded-xl border border-indigo-500/30 bg-indigo-500/5 p-4 space-y-3 text-sm">
            <ol class="list-decimal list-inside space-y-1 text-gray-300">
              <li>Aşağıdaki bağlantıyı açın; Telegram'da <b>@{{ pending.bot_username }}</b> açılacak.</li>
              <li>"Başlat" (Start) düğmesine basın.</li>
              <li>{{ pending.mode === 'own' ? '"Doğrula"ya basın.' : 'Bot "bağlandı" diye yanıt verince "Kontrol et"e basın.' }}</li>
            </ol>
            <a :href="pending.deep_link" target="_blank" rel="noopener" class="pn-dugme pn-dugme--ana">Telegram'da aç</a>
            <div class="flex flex-wrap gap-2">
              <button v-if="pending.mode === 'own'" @click="verifyOwnBot" :disabled="busy" class="px-4 py-2 rounded-lg text-sm font-medium bg-white/5 border border-white/10 text-gray-200 hover:bg-white/10 disabled:opacity-40 transition-all cursor-pointer">Doğrula</button>
              <button v-else @click="load" :disabled="busy" class="px-4 py-2 rounded-lg text-sm font-medium bg-white/5 border border-white/10 text-gray-200 hover:bg-white/10 disabled:opacity-40 transition-all cursor-pointer">Kontrol et</button>
              <button @click="pending = null" :disabled="busy" class="px-2 py-2 text-sm text-gray-400 hover:text-white cursor-pointer">Vazgeç</button>
            </div>
            <p class="text-xs text-gray-500">Bağlantı 15 dakika geçerlidir.</p>
          </div>
        </div>

        <p v-if="message" data-test="telegram-message" class="text-xs" :class="messageError ? 'text-red-400' : 'text-green-400'">{{ message }}</p>
      </section>

      <!-- Bekçi -->
      <section class="glass rounded-2xl p-5 space-y-4">
        <h2 class="text-white font-semibold">Runner bekçisi</h2>
        <label class="flex items-center gap-2 text-sm text-gray-300">
          <input v-model="watchEnabled" type="checkbox" class="accent-indigo-500">
          Runner susarsa ya da bir iş takılırsa haber ver
        </label>
        <div class="flex items-center gap-2 text-sm text-gray-300">
          <label for="silent-minutes">Sessiz sayılma süresi</label>
          <input id="silent-minutes" v-model="silentMinutes" type="number" :min="data.runner_watch.min_minutes" :max="data.runner_watch.max_minutes" :disabled="!watchEnabled"
            class="bg-gray-950 border border-gray-700 rounded-lg px-2 py-1 text-white w-20 focus:border-indigo-500 focus:outline-none disabled:opacity-50">
          <span>dakika</span>
        </div>
        <button @click="saveWatch" :disabled="busy" class="pn-dugme pn-dugme--ana">Kaydet</button>
        <p v-if="watchSaved" class="text-xs text-green-400">Kaydedildi.</p>
      </section>
    </template>
  </div>
</template>

<script setup>
import { ref, computed, onMounted } from 'vue'
import axios from 'axios'
import { stateLabel, timeAgo, clampMinutes, telegramSummary } from '../lib/runnerStatus.js'
import { useI18n } from '../lib/i18n.js'

const { t } = useI18n()

const data = ref(null)
const loading = ref(true)
const loadError = ref('')
const busy = ref(false)
const message = ref('')
const messageError = ref(false)
const pending = ref(null)        // { mode, bot_username, deep_link }
const showOwnBot = ref(false)
const ownBotToken = ref('')
const watchEnabled = ref(true)
const silentMinutes = ref(15)
const watchSaved = ref(false)

const label = computed(() => stateLabel(data.value?.runner?.state))

const badgeClass = (tone) => ({
  green: 'bg-emerald-500/15 text-emerald-300 border border-emerald-500/30',
  amber: 'bg-amber-500/15 text-amber-300 border border-amber-500/30',
  gray: 'bg-white/5 text-gray-400 border border-white/10',
}[tone] || 'bg-white/5 text-gray-400 border border-white/10')

const apply = (payload) => {
  data.value = payload
  watchEnabled.value = payload.runner_watch.enabled
  silentMinutes.value = payload.runner_watch.silent_minutes
  if (payload.telegram.linked) pending.value = null
}

const say = (text, isError = false) => { message.value = text; messageError.value = isError }
const errorText = (e, fallback) => e?.response?.data?.message || fallback

const load = async () => {
  try {
    const { data: payload } = await axios.get('/api/admin/me/notifications')
    apply(payload)
    loadError.value = ''
    if (pending.value && !payload.telegram.linked && pending.value.mode === 'platform') {
      say('Henüz bağlanmadı. Telegram\'da "Başlat"a bastığınızdan emin olun.', true)
    } else if (payload.telegram.linked) {
      say('')
    }
  } catch (e) {
    loadError.value = errorText(e, 'Ayarlar yüklenemedi.')
  } finally {
    loading.value = false
  }
}

const run = async (fn) => {
  busy.value = true
  try { await fn() } finally { busy.value = false }
}

const linkPlatform = () => run(async () => {
  try {
    const { data: r } = await axios.post('/api/admin/me/telegram/link')
    pending.value = r
    say('')
  } catch (e) { say(errorText(e, 'Bağlantı oluşturulamadı.'), true) }
})

const saveOwnBot = () => run(async () => {
  try {
    const { data: r } = await axios.post('/api/admin/me/telegram/own-bot', { bot_token: ownBotToken.value.trim() })
    ownBotToken.value = ''
    showOwnBot.value = false
    pending.value = r
    say('')
  } catch (e) { say(errorText(e, 'Bot kaydedilemedi.'), true) }
})

const verifyOwnBot = () => run(async () => {
  try {
    const { data: payload } = await axios.post('/api/admin/me/telegram/own-bot/verify')
    apply(payload)
    say('Telegram bağlandı.')
  } catch (e) { say(errorText(e, 'Doğrulanamadı.'), true) }
})

const unlink = () => run(async () => {
  if (!confirm('Telegram bağlantısı kaldırılsın mı? Uyarılar artık gönderilmez.')) return
  try {
    const { data: payload } = await axios.delete('/api/admin/me/telegram')
    apply(payload)
    say('Bağlantı kaldırıldı.')
  } catch (e) { say(errorText(e, 'Kaldırılamadı.'), true) }
})

const sendTest = () => run(async () => {
  try {
    await axios.post('/api/admin/me/telegram/test')
    say('Deneme mesajı gönderildi.')
  } catch (e) { say(errorText(e, 'Gönderilemedi.'), true) }
})

const saveWatch = () => run(async () => {
  try {
    const minutes = clampMinutes(silentMinutes.value, data.value.runner_watch.min_minutes, data.value.runner_watch.max_minutes)
    const { data: payload } = await axios.put('/api/admin/me/notifications', {
      runner_watch_enabled: watchEnabled.value,
      runner_silent_minutes: minutes,
    })
    apply(payload)
    watchSaved.value = true
    setTimeout(() => { watchSaved.value = false }, 2000)
  } catch (e) { say(errorText(e, 'Kaydedilemedi.'), true) }
})

onMounted(load)
</script>
