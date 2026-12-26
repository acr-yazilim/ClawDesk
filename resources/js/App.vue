<template>
  <div :class="gomulu ? '' : tanitim ? 'min-h-screen flex flex-col' : 'panel'">
    <!-- Panel header (hidden inside embedded portals and marketing pages) -->
    <PanelUst v-if="!gomulu && !tanitim" @cikis="handleLogout" />

    <!-- Main content -->
    <main :class="gomulu ? 'px-3 py-3' : tanitim ? 'flex-grow flex flex-col' : 'w-full max-w-7xl mx-auto flex-grow px-4 sm:px-6 py-8'">
      <router-view v-slot="{ Component, route }">
        <transition name="fade" mode="out-in">
          <component :is="Component" :key="route.path" />
        </transition>
      </router-view>
    </main>

    <!-- Minimal OSS footer (panel) -->
    <footer v-if="!gomulu && !tanitim" class="border-t border-white/5 mt-auto">
      <div class="max-w-7xl mx-auto px-4 sm:px-6 py-6 flex flex-wrap items-center gap-x-6 gap-y-2 text-xs text-gray-500">
        <span>{{ t('footer.tagline') }}</span>
        <span class="sm:ml-auto text-gray-500">{{ t('footer.license') }}</span>
      </div>
    </footer>
  </div>
</template>

<script setup>
import { computed, onMounted, watch } from 'vue';
import PanelUst from './components/panel/PanelUst.vue';
import { useAuthStore } from './stores/authStore';
import { useRoute, useRouter } from 'vue-router';
import { useI18n } from './lib/i18n.js';

const authStore = useAuthStore();
const router = useRouter();
const route = useRoute();
const { t } = useI18n();

const gomulu = typeof window !== 'undefined' && window.location.pathname.startsWith('/embed/');
const TANITIM_YOLLARI = ['/', '/login', '/register'];
const tanitim = computed(() => TANITIM_YOLLARI.includes(route.path));

watch(tanitim, (acik) => {
  if (typeof document !== 'undefined') document.body.style.backgroundColor = acik ? '#FAFAF7' : (gomulu ? '' : '#0E0E0F');
}, { immediate: true });

const handleLogout = async () => {
  await authStore.logout();
  router.push('/');
};

onMounted(() => {
  if (gomulu) return;
  authStore.fetchUser();
});
</script>

<style>
.fade-enter-active, .fade-leave-active { transition: opacity .15s ease; }
.fade-enter-from, .fade-leave-to { opacity: 0; }
</style>
