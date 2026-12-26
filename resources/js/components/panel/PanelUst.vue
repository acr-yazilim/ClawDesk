<template>
  <header class="pu">
    <div class="pu__ic">
      <div class="pu__satir">
        <router-link :to="authStore.isAuthenticated ? '/admin' : '/'" class="pu__logo" aria-label="ClawDesk">
          <span class="pu__isaret" aria-hidden="true"></span>ClawDesk
        </router-link>

        <nav v-if="authStore.isAuthenticated" class="pu__menu pu__menu--genis" aria-label="Panel">
          <router-link v-for="b in baglar" :key="b.to" :to="b.to" class="pu__bag" :class="{ 'pu__bag--secili': b.secili }"
                       :aria-current="b.secili ? 'page' : undefined">{{ t(b.key) }}</router-link>
        </nav>

        <div class="pu__sag">
          <button type="button" class="pu__dil" :aria-label="t('common.langToggleLabel')" @click="toggleLocale">
            <span :class="{ 'pu__dil--secili': locale === 'en' }">EN</span>
            <span class="pu__dil-ayir">/</span>
            <span :class="{ 'pu__dil--secili': locale === 'tr' }">TR</span>
          </button>

          <template v-if="authStore.isAuthenticated">
            <span v-if="authStore.isSelfHosted" class="pn-rozet pn-rozet--vurgu">{{ t('nav.selfHosted') }}</span>
            <span class="pu__ad">{{ authStore.user?.name }}</span>
            <button type="button" class="pn-dugme pn-dugme--hayalet pn-dugme--kucuk" @click="$emit('cikis')">{{ t('nav.signOut') }}</button>
          </template>
          <template v-else>
            <router-link to="/login" class="pn-dugme pn-dugme--hayalet pn-dugme--kucuk">{{ t('nav.signIn') }}</router-link>
            <router-link to="/register" class="pn-dugme pn-dugme--ana pn-dugme--kucuk">{{ t('nav.getStarted') }}</router-link>
          </template>
        </div>
      </div>

      <!-- Horizontal scroll nav on narrow screens -->
      <nav v-if="authStore.isAuthenticated" class="pu__menu pu__menu--dar" aria-label="Panel">
        <router-link v-for="b in baglar" :key="b.to" :to="b.to" class="pu__bag" :class="{ 'pu__bag--secili': b.secili }"
                     :aria-current="b.secili ? 'page' : undefined">{{ t(b.key) }}</router-link>
      </nav>
    </div>
  </header>
</template>

<script setup>
import { computed } from 'vue';
import { useRoute } from 'vue-router';
import { useAuthStore } from '../../stores/authStore';
import { panelBaglari } from '../../lib/panelMenu.js';
import { useI18n } from '../../lib/i18n.js';

defineEmits(['cikis']);
const authStore = useAuthStore();
const route = useRoute();
const { t, locale, toggleLocale } = useI18n();
const baglar = computed(() => panelBaglari(route.path, authStore.features));
</script>

<style scoped>
.pu {
  position: sticky; top: 0; z-index: 50;
  background: rgba(14, 14, 15, 0.82);
  backdrop-filter: saturate(1.3) blur(12px); -webkit-backdrop-filter: saturate(1.3) blur(12px);
  border-bottom: 1px solid var(--pn-cizgi);
}
.pu__ic { max-width: 80rem; margin: 0 auto; padding: 0 16px; }
@media (min-width: 640px) { .pu__ic { padding: 0 24px; } }
.pu__satir { height: 56px; display: flex; align-items: center; gap: 20px; }
.pu__logo { display: inline-flex; align-items: center; gap: 9px; font-weight: 600; font-size: 15px; letter-spacing: -0.01em; color: var(--pn-metin); flex: none; }
.pu__isaret { width: 18px; height: 18px; border-radius: 5px; background: var(--pn-metin); position: relative; }
.pu__isaret::after { content: ''; position: absolute; right: 4px; bottom: 4px; width: 5px; height: 5px; border-radius: 99px; background: var(--pn-zemin); }

.pu__menu { display: flex; gap: 4px; }
.pu__menu--genis { display: none; }
@media (min-width: 768px) { .pu__menu--genis { display: flex; } .pu__menu--dar { display: none; } }
.pu__menu--dar { overflow-x: auto; scrollbar-width: none; padding-bottom: 8px; margin: 0 -4px; }
.pu__menu--dar::-webkit-scrollbar { display: none; }
.pu__bag {
  position: relative; display: inline-flex; align-items: center; height: 32px; padding: 0 10px; border-radius: 8px;
  font-size: 14px; color: var(--pn-ikincil); white-space: nowrap; transition: color 0.15s ease, background-color 0.15s ease;
}
.pu__bag:hover { color: var(--pn-metin); background: var(--pn-yuzey-2); }
.pu__bag--secili { color: var(--pn-metin); background: var(--pn-yuzey-2); }

.pu__sag { margin-left: auto; display: flex; align-items: center; gap: 10px; min-width: 0; }
.pu__ad { display: none; font-size: 13px; color: var(--pn-soluk); max-width: 180px; overflow: hidden; text-overflow: ellipsis; white-space: nowrap; }
@media (min-width: 900px) { .pu__ad { display: inline; } }
.pu__dil {
  display: inline-flex; align-items: center; gap: 3px; height: 28px; padding: 0 8px; border-radius: 7px;
  font-size: 12px; font-weight: 500; color: var(--pn-soluk); border: 1px solid var(--pn-cizgi);
  background: transparent; cursor: pointer; flex: none; transition: border-color 0.15s ease, color 0.15s ease;
}
.pu__dil:hover { border-color: var(--pn-soluk); color: var(--pn-metin); }
.pu__dil--secili { color: var(--pn-metin); font-weight: 700; }
.pu__dil-ayir { opacity: 0.4; }
</style>
