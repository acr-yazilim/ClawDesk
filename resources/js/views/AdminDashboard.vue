<template>
  <div class="space-y-8">
    <div class="pn-bas">
      <div>
        <h1 class="pn-baslik">{{ t('dash.title') }}</h1>
        <p class="pn-alt">{{ t('dash.count', { count: store.projectsPagination.total }) }}</p>
      </div>
      <div class="flex flex-wrap items-center gap-3">
        <div v-if="authStore.isAdmin" class="pn-sekmeler" role="group" aria-label="Scope">
          <button type="button" class="pn-sekme" :class="{ 'pn-sekme--secili': store.projectScope === 'mine' }" @click="setScope('mine')">{{ t('dash.scopeMine') }}</button>
          <button type="button" class="pn-sekme" :class="{ 'pn-sekme--secili': store.projectScope === 'all' }" @click="setScope('all')">{{ t('dash.scopeAll') }}</button>
        </div>
        <button type="button" class="pn-dugme pn-dugme--ana" @click="showModal = true">
          <svg viewBox="0 0 16 16" fill="none" aria-hidden="true"><path d="M8 3v10M3 8h10" stroke="currentColor" stroke-width="1.6" stroke-linecap="round"/></svg>
          {{ t('dash.newProject') }}
        </button>
      </div>
    </div>

    <div v-if="store.loadingProjects && !store.projects.length" class="pn-bos">{{ t('common.loading') }}</div>

    <div v-else-if="!store.projects.length" class="pn-kart pn-bos">
      <p class="pn-bolum-baslik">{{ t('dash.emptyTitle') }}</p>
      <p class="mt-1">{{ t('dash.emptyBody') }}</p>
    </div>

    <div v-else class="grid grid-cols-1 md:grid-cols-2 lg:grid-cols-3 gap-4">
      <router-link v-for="p in store.projects" :key="p.id" :to="`/admin/projects/${p.id}`"
        class="pn-kart pn-kart--etkilesim p-5 flex flex-col gap-5">
        <div class="flex items-start justify-between gap-3">
          <div class="min-w-0">
            <h3 class="text-base font-semibold text-white truncate">{{ p.name }}</h3>
            <p v-if="p.owner && authStore.user && p.owner.id !== authStore.user.id" class="text-xs text-amber-400 mt-1">{{ t('dash.owner', { name: p.owner.name }) }}</p>
            <p class="text-sm text-gray-500 mt-1 line-clamp-2">{{ p.description || t('dash.noDesc') }}</p>
          </div>
          <div class="flex items-center gap-1.5 flex-none">
            <button type="button" @click.prevent="toggleAgent(p)" class="pn-rozet cursor-pointer"
              :class="p.orchestrator_enabled ? 'pn-rozet--vurgu' : 'pn-rozet--uyari'"
              :title="p.orchestrator_enabled ? t('dash.intakeOnTitle') : t('dash.intakeOffTitle')"
              :aria-label="p.orchestrator_enabled ? t('dash.intakeOn') : t('dash.intakeOff')">
              <span class="w-1.5 h-1.5 rounded-full bg-current" aria-hidden="true"></span>{{ p.orchestrator_enabled ? t('dash.intakeOn') : t('dash.intakeOff') }}
            </button>
            <button type="button" @click.prevent="deleteProject(p)" class="pn-dugme pn-dugme--hayalet pn-dugme--ikon hover:!text-red-400" :title="t('dash.deleteTitle')" :aria-label="t('dash.deleteTitle')">
              <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.6" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M4 7h16M10 11v6M14 11v6M5 7l1 12a2 2 0 002 2h8a2 2 0 002-2l1-12M9 7V4h6v3"/></svg>
            </button>
          </div>
        </div>

        <div class="grid grid-cols-3 gap-2">
          <div class="pn-sayi"><div class="pn-sayi__deger">{{ p.todos_count }}</div><div class="pn-sayi__ad">{{ t('dash.tasks') }}</div></div>
          <div class="pn-sayi"><div class="pn-sayi__deger" :class="{ 'text-amber-400': p.open_todos_count > 0 }">{{ p.open_todos_count }}</div><div class="pn-sayi__ad">{{ t('dash.open') }}</div></div>
          <div class="pn-sayi"><div class="pn-sayi__deger">{{ p.portals_count }}</div><div class="pn-sayi__ad">{{ t('dash.portals') }}</div></div>
        </div>

        <div v-if="p.api_key" class="pt-4 border-t border-white/5 flex flex-wrap gap-2">
          <button type="button" class="pn-dugme pn-dugme--ikincil pn-dugme--kucuk" @click="(e) => copyText(p.api_key, e)">
            <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.6" aria-hidden="true"><rect x="8" y="8" width="12" height="12" rx="2"/><path d="M16 8V6a2 2 0 00-2-2H6a2 2 0 00-2 2v8a2 2 0 002 2h2"/></svg>
            {{ t('dash.apiKey') }}
          </button>
          <button type="button" class="pn-dugme pn-dugme--ikincil pn-dugme--kucuk" @click="(e) => copyText(p.client_key, e)">
            <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.6" aria-hidden="true"><rect x="8" y="8" width="12" height="12" rx="2"/><path d="M16 8V6a2 2 0 00-2-2H6a2 2 0 00-2 2v8a2 2 0 002 2h2"/></svg>
            {{ t('dash.clientKey') }}
          </button>
        </div>
      </router-link>
    </div>

    <div v-if="store.projectsPagination.last_page > 1" class="flex items-center justify-center gap-3 pt-2">
      <button type="button" @click="goTo(page - 1)" :disabled="page <= 1 || store.loadingProjects" class="pn-dugme pn-dugme--ikincil pn-dugme--kucuk">← {{ t('common.prev') }}</button>
      <span class="text-sm text-gray-400">{{ t('common.pageOf', { page, total: store.projectsPagination.last_page }) }}</span>
      <button type="button" @click="goTo(page + 1)" :disabled="page >= store.projectsPagination.last_page || store.loadingProjects" class="pn-dugme pn-dugme--ikincil pn-dugme--kucuk">{{ t('common.next') }} →</button>
    </div>

    <div v-if="showModal" class="pn-perde" @click="showModal = false">
      <div class="pn-pencere" role="dialog" aria-modal="true" aria-labelledby="yeni-proje-baslik" @click.stop>
        <h3 id="yeni-proje-baslik" class="pn-bolum-baslik text-lg">{{ t('dash.createTitle') }}</h3>
        <form class="mt-5" @submit.prevent="handleCreateProject">
          <label for="yeni-proje-adi" class="pn-etiket">{{ t('dash.projectName') }}</label>
          <input id="yeni-proje-adi" v-model="newProjectName" type="text" required autofocus class="pn-girdi" :placeholder="t('dash.projectPlaceholder')" />
          <div class="flex justify-end gap-2 mt-6">
            <button type="button" class="pn-dugme pn-dugme--hayalet" @click="showModal = false">{{ t('common.cancel') }}</button>
            <button type="submit" class="pn-dugme pn-dugme--ana" :disabled="creating">{{ creating ? t('common.creating') : t('common.create') }}</button>
          </div>
        </form>
      </div>
    </div>
  </div>
</template>

<script setup>
import { ref, onMounted } from 'vue'
import { useProjectStore } from '../stores/projectStore'
import { useAuthStore } from '../stores/authStore'
import { useI18n } from '../lib/i18n.js'

const store = useProjectStore()
const authStore = useAuthStore()
const { t } = useI18n()

const copyText = (text, e) => {
  e.preventDefault()
  e.stopPropagation()
  navigator.clipboard?.writeText(text)
}
const showModal = ref(false)
const newProjectName = ref('')
const creating = ref(false)
const page = ref(1)

const goTo = async (p) => {
  if (p < 1 || p > store.projectsPagination.last_page || store.loadingProjects) return
  page.value = p
  await store.fetchProjects(p)
}

const setScope = async (scope) => {
  if (store.projectScope === scope || store.loadingProjects) return
  store.setProjectScope(scope)
  page.value = 1
  await store.fetchProjects(1)
}

const handleCreateProject = async () => {
  if (!newProjectName.value) return
  creating.value = true
  try {
    await store.createProject(newProjectName.value)
    showModal.value = false
    newProjectName.value = ''
    page.value = 1
    await store.fetchProjects(1)
  } catch (e) {
    console.error(e)
    alert(e.response?.data?.message || t('dash.createFailed'))
  } finally {
    creating.value = false
  }
}

const toggleAgent = async (p) => {
  if (p.orchestrator_enabled && !confirm(t('dash.stopRunnerConfirm', { name: p.name }))) return
  try {
    const r = await fetch(`/api/admin/projects/${p.id}/orchestrator`, {
      method: 'POST', credentials: 'include',
      headers: { 'Content-Type': 'application/json', 'X-XSRF-TOKEN': decodeURIComponent(document.cookie.match(/XSRF-TOKEN=([^;]+)/)?.[1] || '') },
    })
    if (r.ok) {
      const data = await r.json()
      p.orchestrator_enabled = data.orchestrator_enabled
    }
  } catch {}
}

const deleteProject = async (p) => {
  const ownerNote = p.owner && authStore.user && p.owner.id !== authStore.user.id ? ` (${t('dash.owner', { name: p.owner.name })})` : ''
  if (confirm(t('dash.deleteConfirm', { name: p.name, owner: ownerNote }))) {
    try {
      await store.deleteProject(p.id)
      const target = (store.projects.length === 0 && page.value > 1) ? page.value - 1 : page.value
      await store.fetchProjects(target)
      page.value = target
    } catch (e) {
      console.error(e)
      alert(t('dash.deleteFailed'))
    }
  }
}

onMounted(() => store.fetchProjects(page.value))
</script>
