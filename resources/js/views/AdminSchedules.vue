<template>
  <div class="max-w-4xl mx-auto space-y-6">
    <div class="flex flex-wrap items-start justify-between gap-3">
      <div>
        <h1 class="text-2xl font-bold text-white">{{ t('schedules.title') }}</h1>
        <p class="text-sm text-gray-400 mt-1">{{ t('schedules.subtitle') }}</p>
      </div>
      <button v-if="data && !form" @click="startNew" data-test="new-task"
        class="pn-dugme pn-dugme--ana">
        {{ t('proj.newTask') }}
      </button>
    </div>

    <div v-if="loading" class="text-center py-16 text-gray-500">Yükleniyor...</div>
    <div v-else-if="loadError" class="glass rounded-xl p-4 text-sm text-red-400">{{ loadError }}</div>

    <template v-else-if="data">
      <!-- Uyarılar -->
      <div v-if="!data.telegram.linked" data-test="telegram-warning" class="rounded-xl border border-amber-500/30 bg-amber-500/5 p-4 text-sm text-amber-200">
        Telegram'ınız bağlı değil; hatırlatma ve sonuçlar size ulaşmaz.
        <router-link to="/admin/settings" class="underline hover:text-white">Telegram'ı bağlayın</router-link>.
      </div>
      <div v-if="!data.subscription_active" class="rounded-xl border border-red-500/30 bg-red-500/5 p-4 text-sm text-red-300">
        Your account does not have active runner access on this instance.
      </div>

      <!-- Telegram'dan gelinen tur -->
      <section v-if="focusRun" data-test="focus-run" class="glass rounded-2xl p-5 space-y-3 border border-indigo-500/40">
        <h2 class="text-white font-semibold">Hatırlatma ({{ focusRun.scheduled_for_local }})</h2>
        <p class="text-sm text-gray-300">{{ taskTitle(focusRun.task_id) }}</p>
        <span class="badge" :class="toneClass(outcomeLabel(focusRun).tone)">{{ outcomeLabel(focusRun).text }}</span>
        <div v-if="canAct(focusRun)" class="flex flex-wrap gap-2">
          <button v-for="a in runActions" :key="a.action" @click="act(focusRun, a.action)" :disabled="busy" :class="a.cls">{{ a.label }}</button>
        </div>
      </section>

      <!-- Form -->
      <section v-if="form" data-test="task-form" class="glass rounded-2xl p-5 space-y-4">
        <h2 class="text-white font-semibold">{{ form.id ? 'Görevi düzenle' : 'Yeni görev' }}</h2>

        <div class="flex flex-wrap gap-4 text-sm text-gray-300">
          <label class="flex items-center gap-2"><input v-model="form.kind" type="radio" value="reminder" class="accent-indigo-500"> Hatırlatma</label>
          <label class="flex items-center gap-2"><input v-model="form.kind" type="radio" value="job" class="accent-indigo-500"> Runner işi</label>
        </div>

        <div class="grid sm:grid-cols-2 gap-3">
          <label class="block text-xs text-gray-400">Proje
            <select v-model="form.project_id" class="mt-1 bg-gray-950 border border-gray-700 rounded-lg px-3 py-2 text-white text-sm w-full focus:border-indigo-500 focus:outline-none">
              <option :value="null" disabled>Seçin</option>
              <option v-for="p in data.projects" :key="p.id" :value="p.id">{{ p.name }}</option>
            </select>
          </label>
          <label class="block text-xs text-gray-400">Başlık
            <input v-model="form.title" maxlength="200" placeholder="Ör. Haftalık YouTube yorum özeti"
              class="mt-1 bg-gray-950 border border-gray-700 rounded-lg px-3 py-2 text-white text-sm w-full focus:border-indigo-500 focus:outline-none">
          </label>
        </div>

        <label class="block text-xs text-gray-400">{{ form.kind === 'job' ? 'Runner\'a verilecek görev metni' : 'Hatırlatma metni' }}
          <textarea v-model="form.body" rows="4" maxlength="5000"
            class="mt-1 bg-gray-950 border border-gray-700 rounded-lg px-3 py-2 text-white text-sm w-full focus:border-indigo-500 focus:outline-none"></textarea>
        </label>
        <p v-if="form.kind === 'job'" class="text-xs text-gray-500">
          Metne <code>{donem_basi}</code> ve <code>{donem_sonu}</code> yazarsanız son başarılı turdan bu yana olan dönem yerleşir.
          Böylece bir tur kaçsa da arada kalan veri atlanmaz.
        </p>

        <!-- Zamanlama -->
        <div class="space-y-3">
          <div class="flex flex-wrap gap-4 text-sm text-gray-300">
            <label class="flex items-center gap-2"><input v-model="form.schedule" type="radio" value="recurring" class="accent-indigo-500"> Yinelenen</label>
            <label class="flex items-center gap-2"><input v-model="form.schedule" type="radio" value="once" class="accent-indigo-500"> Tek sefer</label>
          </div>

          <div v-if="form.schedule === 'once'">
            <input v-model="form.run_at" type="datetime-local"
              class="bg-gray-950 border border-gray-700 rounded-lg px-3 py-2 text-white text-sm focus:border-indigo-500 focus:outline-none">
          </div>

          <div v-else class="space-y-3">
            <div class="flex flex-wrap items-center gap-2 text-sm text-gray-300">
              <select v-model="form.freq" class="bg-gray-950 border border-gray-700 rounded-lg px-3 py-2 text-white text-sm focus:border-indigo-500 focus:outline-none">
                <option value="daily">Her gün</option>
                <option value="weekly">Her hafta</option>
                <option value="monthly">Her ay</option>
                <option value="custom">Özel (cron)</option>
              </select>
              <template v-if="form.freq === 'monthly'">
                <input v-model.number="form.monthDay" type="number" min="1" max="28"
                  class="bg-gray-950 border border-gray-700 rounded-lg px-2 py-2 text-white w-20 focus:border-indigo-500 focus:outline-none">
                <span>. gün</span>
              </template>
              <input v-if="form.freq !== 'custom'" v-model="form.time" type="time"
                class="bg-gray-950 border border-gray-700 rounded-lg px-3 py-2 text-white text-sm focus:border-indigo-500 focus:outline-none">
              <input v-else v-model="form.cron" placeholder="0 9 * * 1"
                class="bg-gray-950 border border-gray-700 rounded-lg px-3 py-2 text-white text-sm font-mono w-44 focus:border-indigo-500 focus:outline-none">
            </div>
            <div v-if="form.freq === 'weekly'" class="flex flex-wrap gap-2">
              <label v-for="d in WEEKDAYS" :key="d.value" class="flex items-center gap-1 text-sm text-gray-300">
                <input v-model="form.days" type="checkbox" :value="d.value" class="accent-indigo-500"> {{ d.short }}
              </label>
            </div>
          </div>
          <p class="text-xs text-gray-500">Saatler {{ data.limits.default_timezone }} saatidir. İki tetik arası en az {{ data.limits.min_interval_minutes }} dakika olmalı.</p>
        </div>

        <div v-if="form.kind === 'job'" class="flex flex-wrap items-center gap-4 text-sm text-gray-300">
          <label class="flex items-center gap-2">Öncelik
            <select v-model="form.priority" class="bg-gray-950 border border-gray-700 rounded-lg px-2 py-1 text-white text-sm focus:border-indigo-500 focus:outline-none">
              <option value="low">Düşük</option>
              <option value="medium">Orta</option>
              <option value="high">Yüksek</option>
              <option value="critical">Kritik</option>
            </select>
          </label>
          <label class="flex items-center gap-2"><input v-model="form.read_only" type="checkbox" class="accent-indigo-500"> Yalnız rapor (dosya değiştirmesin)</label>
        </div>
        <p v-if="form.kind === 'reminder'" class="text-xs text-gray-500">
          Telegram'da "Yaptım", "1 saat" ve "Yarın" düğmeleri gelir. "Yaptım" demezseniz ertesi gün aynı saatte yeniden gelir (en çok {{ data.limits.max_reminders }} kez).
        </p>

        <div class="flex flex-wrap gap-2">
          <button @click="save" :disabled="busy" data-test="save-task" class="pn-dugme pn-dugme--ana">Kaydet</button>
          <button @click="form = null" :disabled="busy" class="px-2 py-2 text-sm text-gray-400 hover:text-white cursor-pointer">Vazgeç</button>
        </div>
      </section>

      <p v-if="message" data-test="message" class="text-sm" :class="messageError ? 'text-red-400' : 'text-green-400'">{{ message }}</p>

      <!-- Liste -->
      <div v-if="!data.tasks.length && !form" class="glass rounded-2xl p-8 text-center text-sm text-gray-400">
        Henüz zamanlı göreviniz yok. "Yeni görev" ile başlayın.
      </div>

      <section v-for="t in data.tasks" :key="t.id" data-test="task-card" class="glass rounded-2xl p-5 space-y-3" :class="{ 'opacity-60': !t.active }">
        <div class="flex flex-wrap items-start justify-between gap-3">
          <div class="min-w-0">
            <div class="flex flex-wrap items-center gap-2">
              <span class="badge" :class="t.kind === 'job' ? toneClass('blue') : toneClass('amber')">{{ t.kind === 'job' ? 'Runner işi' : 'Hatırlatma' }}</span>
              <h2 class="text-white font-semibold break-words">{{ t.title }}</h2>
              <span v-if="!t.active" class="badge" :class="toneClass('gray')">Durduruldu</span>
            </div>
            <p class="text-xs text-gray-400 mt-1">
              {{ t.project?.name }} · {{ describeSchedule(t) }}
              <template v-if="t.next_run_local"> · Sıradaki: <span class="text-gray-200">{{ t.next_run_local }}</span></template>
            </p>
            <p class="text-xs mt-1">
              <span class="text-gray-500">Son tur:</span>
              <span class="ml-1" :class="textTone(outcomeLabel(t.last_run).tone)">{{ outcomeLabel(t.last_run).text }}</span>
              <template v-if="t.last_run"> <span class="text-gray-500">({{ t.last_run.scheduled_for_local }})</span></template>
              <template v-for="p in turZamani(t.last_run, t.timezone)" :key="p.metin">
                <span class="text-gray-600"> · </span><span data-test="tur-gecikme" :class="ZAMAN_TONU[p.ton]">{{ p.metin }}</span>
              </template>
            </p>
          </div>
          <div class="flex flex-wrap gap-2">
            <button @click="runNow(t)" :disabled="busy || !t.active" class="btn-sm">Şimdi çalıştır</button>
            <button @click="edit(t)" :disabled="busy" class="btn-sm">Düzenle</button>
            <button @click="toggle(t)" :disabled="busy" class="btn-sm">{{ t.active ? 'Durdur' : 'Başlat' }}</button>
            <button @click="toggleRuns(t)" :disabled="busy" class="btn-sm">{{ openRuns[t.id] ? 'Geçmişi gizle' : 'Geçmiş' }}</button>
            <button @click="remove(t)" :disabled="busy" class="btn-sm text-red-300">Sil</button>
          </div>
        </div>

        <ul v-if="openRuns[t.id]" class="divide-y divide-white/5 text-sm">
          <li v-if="!openRuns[t.id].length" class="py-2 text-gray-500">Henüz tur yok.</li>
          <li v-for="r in openRuns[t.id]" :key="r.id" class="py-2 flex flex-wrap items-center justify-between gap-2" :class="{ 'bg-indigo-500/10': focusRun && focusRun.id === r.id }">
            <div>
              <span class="text-gray-300">{{ r.scheduled_for_local }}</span>
              <span class="ml-2" :class="textTone(outcomeLabel(r).tone)">{{ outcomeLabel(r).text }}</span>
              <span v-if="r.sent_count > 1" class="ml-2 text-xs text-gray-500">{{ r.sent_count }} kez gönderildi</span>
              <span v-if="r.next_remind_local && canAct(r)" class="ml-2 text-xs text-gray-500">sıradaki: {{ r.next_remind_local }}</span>
              <router-link v-if="r.todo && t.project" :to="`/admin/projects/${t.project.id}`" class="ml-2 text-xs text-indigo-300 hover:text-white">#{{ r.todo.id }} ({{ r.todo.status }})</router-link>
            </div>
            <div v-if="canAct(r)" class="flex gap-1">
              <button v-for="a in runActions" :key="a.action" @click="act(r, a.action)" :disabled="busy" class="btn-sm">{{ a.label }}</button>
            </div>
          </li>
        </ul>
      </section>
    </template>
  </div>
</template>

<script setup>
import { ref, reactive, onMounted } from 'vue'
import { useRoute } from 'vue-router'
import axios from 'axios'
import {
  WEEKDAYS, emptyForm, formFromTask, validateForm, toPayload,
  describeSchedule, outcomeLabel, canAct,
} from '../lib/schedules.js'
import { turZamani, ZAMAN_TONU } from '../lib/zamanli.js'
import { useI18n } from '../lib/i18n.js'

const { t } = useI18n()

const route = useRoute()
const data = ref(null)
const loading = ref(true)
const loadError = ref('')
const busy = ref(false)
const message = ref('')
const messageError = ref(false)
const form = ref(null)
const openRuns = reactive({})   // görev kimliği → tur listesi
const focusRun = ref(null)      // Telegram'daki "Panelde aç" bağlantısından gelen tur

const runActions = [
  { action: 'done', label: 'Yaptım', cls: 'btn-sm' },
  { action: 'hour', label: '1 saat ertele', cls: 'btn-sm' },
  { action: 'tomorrow', label: 'Yarına ertele', cls: 'btn-sm' },
]

const toneClass = (tone) => ({
  green: 'bg-emerald-500/15 text-emerald-300 border border-emerald-500/30',
  amber: 'bg-amber-500/15 text-amber-300 border border-amber-500/30',
  red: 'bg-red-500/15 text-red-300 border border-red-500/30',
  blue: 'bg-indigo-500/15 text-indigo-300 border border-indigo-500/30',
}[tone] || 'bg-white/5 text-gray-400 border border-white/10')

const textTone = (tone) => ({
  green: 'text-emerald-300', amber: 'text-amber-300', red: 'text-red-300', blue: 'text-indigo-300',
}[tone] || 'text-gray-400')

const say = (text, isError = false) => { message.value = text; messageError.value = isError }
const errorText = (e, fallback) => {
  const errors = e?.response?.data?.errors
  if (errors) return Object.values(errors).flat()[0] || fallback
  return e?.response?.data?.message || fallback
}
const taskTitle = (taskId) => data.value?.tasks.find((t) => t.id === taskId)?.title || ''

const load = async () => {
  try {
    const { data: payload } = await axios.get('/api/admin/schedules')
    data.value = payload
    loadError.value = ''
  } catch (e) {
    loadError.value = e?.response?.status === 404
      ? 'Zamanlı görevler henüz açık değil.'
      : errorText(e, 'Görevler yüklenemedi.')
  } finally {
    loading.value = false
  }
}

const run = async (fn) => {
  busy.value = true
  try { await fn() } finally { busy.value = false }
}

const startNew = () => {
  form.value = emptyForm(data.value.projects.length === 1 ? data.value.projects[0].id : null)
  say('')
}

const edit = (t) => { form.value = formFromTask(t); say('') }

const save = () => run(async () => {
  const err = validateForm(form.value)
  if (err) { say(err, true); return }
  try {
    const payload = toPayload(form.value)
    if (form.value.id) {
      await axios.put(`/api/admin/schedules/${form.value.id}`, payload)
    } else {
      await axios.post('/api/admin/schedules', payload)
    }
    form.value = null
    await load()
    say('Kaydedildi.')
  } catch (e) { say(errorText(e, 'Kaydedilemedi.'), true) }
})

const toggle = (t) => run(async () => {
  try {
    await axios.put(`/api/admin/schedules/${t.id}`, { ...toPayload(formFromTask(t)), active: !t.active })
    await load()
    say(t.active ? 'Görev durduruldu.' : 'Görev başlatıldı.')
  } catch (e) { say(errorText(e, 'Değiştirilemedi.'), true) }
})

const runNow = (t) => run(async () => {
  try {
    await axios.post(`/api/admin/schedules/${t.id}/run-now`)
    await load()
    say('Görev bir dakika içinde çalışacak.')
  } catch (e) { say(errorText(e, 'Çalıştırılamadı.'), true) }
})

const remove = (t) => run(async () => {
  if (!confirm(`"${t.title}" silinsin mi? Geçmişi de silinir.`)) return
  try {
    await axios.delete(`/api/admin/schedules/${t.id}`)
    delete openRuns[t.id]
    await load()
    say('Görev silindi.')
  } catch (e) { say(errorText(e, 'Silinemedi.'), true) }
})

const fetchRuns = async (taskId) => {
  const { data: r } = await axios.get(`/api/admin/schedules/${taskId}/runs`)
  openRuns[taskId] = r.runs
}

const toggleRuns = (t) => run(async () => {
  if (openRuns[t.id]) { delete openRuns[t.id]; return }
  try { await fetchRuns(t.id) } catch (e) { say(errorText(e, 'Geçmiş yüklenemedi.'), true) }
})

const act = (r, action) => run(async () => {
  try {
    const { data: res } = await axios.post(`/api/admin/schedule-runs/${r.id}/action`, { action })
    say(res.message)
    if (focusRun.value && focusRun.value.id === r.id) focusRun.value = res.run
    if (openRuns[r.task_id]) await fetchRuns(r.task_id)
    await load()
  } catch (e) { say(errorText(e, 'Yapılamadı.'), true) }
})

const openFocusRun = async () => {
  const id = Number(route.query.run)
  if (!id) return
  try {
    const { data: r } = await axios.get(`/api/admin/schedule-runs/${id}`)
    focusRun.value = r.run
    await fetchRuns(r.run.task_id)
  } catch { say('Hatırlatma bulunamadı.', true) }
}

onMounted(async () => {
  await load()
  if (data.value) await openFocusRun()
})
</script>

<style scoped>
.btn-sm {
  padding: 0.375rem 0.75rem;
  border-radius: 0.5rem;
  font-size: 0.75rem;
  font-weight: 500;
  background: rgba(255, 255, 255, 0.05);
  border: 1px solid rgba(255, 255, 255, 0.1);
  color: #e5e7eb;
  cursor: pointer;
  transition: background 0.15s;
}
.btn-sm:hover { background: rgba(255, 255, 255, 0.1); }
.btn-sm:disabled { opacity: 0.4; cursor: default; }
</style>
