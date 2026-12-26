<template>
  <!-- Shared layout for public marketing, sign-in, and registration pages. -->
  <div class="tanitim">
    <header class="ust">
      <div class="kap ust__ic">
        <router-link to="/" class="logo" aria-label="ClawDesk home">
          <span class="logo__isaret" aria-hidden="true"></span>ClawDesk
        </router-link>
        <nav class="ust__menu" aria-label="Page sections">
          <router-link :to="{ path: '/', hash: '#nedir' }">{{ t('nav.whatIsIt') }}</router-link>
          <router-link :to="{ path: '/', hash: '#nasil' }">{{ t('nav.howItWorks') }}</router-link>
          <router-link :to="{ path: '/', hash: '#sss' }">{{ t('nav.faq') }}</router-link>
          <router-link :to="{ path: '/', hash: '#license' }">{{ t('nav.license') }}</router-link>
          <router-link :to="{ path: '/', hash: '#download' }">{{ t('nav.download') }}</router-link>
        </nav>
        <div class="ust__sag">
          <button type="button" class="dil-btn" :aria-label="t('common.langToggleLabel')" @click="toggleLocale">
            <span :class="{ 'dil-btn--secili': locale === 'en' }">EN</span>
            <span class="dil-btn__ayir">/</span>
            <span :class="{ 'dil-btn--secili': locale === 'tr' }">TR</span>
          </button>
          <router-link v-if="authStore.isAuthenticated" to="/admin" class="dugme dugme--koyu dugme--kucuk">{{ t('nav.openDashboard') }}</router-link>
          <template v-else>
            <router-link v-if="route.path !== '/login'" to="/login" class="ust__giris">{{ t('nav.signIn') }}</router-link>
            <router-link v-if="route.path !== '/register'" to="/register" class="dugme dugme--koyu dugme--kucuk">{{ t('nav.getStarted') }}</router-link>
          </template>
        </div>
      </div>
    </header>

    <slot />

    <footer class="alt">
      <div class="kap alt__ic">
        <span class="logo"><span class="logo__isaret" aria-hidden="true"></span>ClawDesk</span>
        <nav class="alt__baglar" aria-label="Resources">
          <router-link :to="{ path: '/', hash: '#nedir' }">{{ t('nav.whatIsIt') }}</router-link>
          <router-link :to="{ path: '/', hash: '#license' }">{{ t('footer.commercial') }}</router-link>
          <router-link :to="{ path: '/', hash: '#download' }">{{ t('nav.download') }}</router-link>
          <router-link :to="{ path: '/', hash: '#sss' }">{{ t('nav.faq') }}</router-link>
        </nav>
        <p class="alt__telif">© {{ yil }} ClawDesk · {{ t('footer.license') }}</p>
      </div>
    </footer>
  </div>
</template>

<script setup>
import { useRoute } from 'vue-router';
import { useAuthStore } from '../../stores/authStore';
import { useI18n } from '../../lib/i18n.js';

const authStore = useAuthStore();
const route = useRoute();
const { t, locale, toggleLocale } = useI18n();
const yil = new Date().getFullYear();
</script>

<style>
.tanitim {
  --t-zemin: #FAFAF7;
  --t-ara: #F3F2EE;
  --t-kart: #FFFFFF;
  --t-murekkep: #121212;
  --t-metin: #3A3A38;
  --t-soluk: #76746F;
  --t-cizgi: #E6E4DE;
  --t-cizgi-koyu: #CFCCC4;
  --t-vurgu: #0F766E;
  --t-vurgu-acik: rgba(15, 118, 110, 0.12);
  --t-hata: #B42318;
  --t-hata-zemin: #FDF0EE;
  --t-yazi: 'Geist', ui-sans-serif, system-ui, -apple-system, sans-serif;
  --t-mono: 'Geist Mono', ui-monospace, SFMono-Regular, Menlo, monospace;

  flex-grow: 1;
  display: flex;
  flex-direction: column;
  min-height: 100vh;
  background: var(--t-zemin);
  color: var(--t-metin);
  font-family: var(--t-yazi);
  -webkit-font-smoothing: antialiased;
  overflow-x: clip;
}
.tanitim ::selection { background: var(--t-vurgu-acik); }
.tanitim a, .tanitim button { -webkit-tap-highlight-color: transparent; }
.tanitim :focus-visible { outline: 2px solid var(--t-vurgu); outline-offset: 3px; border-radius: 8px; }

.tanitim .kap { width: 100%; max-width: 1120px; margin-left: auto; margin-right: auto; padding-left: 16px; padding-right: 16px; }
@media (min-width: 640px) { .tanitim .kap { padding-left: 32px; padding-right: 32px; } }

.tanitim .ust {
  position: sticky; top: 0; z-index: 40;
  background: rgba(250, 250, 247, 0.82);
  backdrop-filter: saturate(1.4) blur(12px); -webkit-backdrop-filter: saturate(1.4) blur(12px);
}
.tanitim .ust__ic { height: 64px; display: flex; align-items: center; gap: 20px; }
.tanitim .logo { display: inline-flex; align-items: center; gap: 9px; font-weight: 600; font-size: 16px; letter-spacing: -0.01em; color: var(--t-murekkep); }
.tanitim .logo__isaret { width: 18px; height: 18px; border-radius: 5px; background: var(--t-murekkep); position: relative; }
.tanitim .logo__isaret::after { content: ''; position: absolute; right: 4px; bottom: 4px; width: 5px; height: 5px; border-radius: 99px; background: var(--t-zemin); }
.tanitim .ust__menu { display: none; gap: 24px; margin-left: 12px; font-size: 14px; }
.tanitim .ust__menu a { color: var(--t-soluk); transition: color 0.2s ease; }
.tanitim .ust__menu a:hover { color: var(--t-murekkep); }
@media (min-width: 768px) { .tanitim .ust__menu { display: flex; } }
.tanitim .ust__sag { margin-left: auto; display: flex; align-items: center; gap: 12px; }
.tanitim .ust__giris { font-size: 14px; color: var(--t-metin); white-space: nowrap; }
.tanitim .ust__giris:hover { color: var(--t-murekkep); }

.tanitim .dil-btn {
  display: inline-flex; align-items: center; gap: 3px; height: 32px; padding: 0 10px; border-radius: 999px;
  font-family: var(--t-mono); font-size: 12px; color: var(--t-soluk);
  background: transparent; border: 1px solid var(--t-cizgi-koyu); cursor: pointer; flex: none;
  transition: border-color 0.2s ease, color 0.2s ease;
}
.tanitim .dil-btn:hover { border-color: var(--t-murekkep); color: var(--t-murekkep); }
.tanitim .dil-btn--secili { color: var(--t-murekkep); font-weight: 700; }
.tanitim .dil-btn__ayir { opacity: 0.45; }

.tanitim .dugme {
  display: inline-flex; align-items: center; justify-content: center; gap: 8px;
  height: 48px; padding: 0 22px; border-radius: 999px;
  font-size: 15px; font-weight: 500; white-space: nowrap;
  transition: background-color 0.2s ease, color 0.2s ease, border-color 0.2s ease, transform 0.2s ease, opacity 0.2s ease;
}
.tanitim .dugme svg { width: 16px; height: 16px; transition: transform 0.2s ease; }
.tanitim .dugme:hover svg { transform: translateX(2px); }
.tanitim .dugme:active { transform: scale(0.98); }
.tanitim .dugme:disabled { opacity: 0.45; cursor: not-allowed; transform: none; }
.tanitim .dugme--koyu { background: var(--t-murekkep); color: #fff; }
.tanitim .dugme--koyu:hover:not(:disabled) { background: #2A2A28; }
.tanitim .dugme--acik { background: transparent; color: var(--t-murekkep); border: 1px solid var(--t-cizgi-koyu); }
.tanitim .dugme--acik:hover { border-color: var(--t-murekkep); }
.tanitim .dugme--kucuk { height: 36px; padding: 0 16px; font-size: 14px; }
.tanitim .dugme--tam { width: 100%; }

.tanitim .ust-yazi { font-family: var(--t-mono); font-size: 12px; letter-spacing: 0.04em; text-transform: uppercase; color: var(--t-vurgu); }

.tanitim .alt { margin-top: auto; border-top: 1px solid var(--t-cizgi); padding: 40px 0 48px; }
.tanitim .alt__ic { display: flex; flex-wrap: wrap; align-items: center; gap: 16px 32px; }
.tanitim .alt__baglar { display: flex; flex-wrap: wrap; gap: 8px 20px; font-size: 13px; }
.tanitim .alt__baglar a { color: var(--t-soluk); }
.tanitim .alt__baglar a:hover { color: var(--t-murekkep); }
.tanitim .alt__telif { width: 100%; font-size: 13px; color: var(--t-soluk); }
@media (min-width: 900px) { .tanitim .alt__telif { width: auto; margin-left: auto; } }

.tanitim .hesap { width: 100%; max-width: 440px; margin: 0 auto; padding: 56px 16px 88px; }
@media (min-width: 640px) { .tanitim .hesap { padding-top: 88px; } }
.tanitim .hesap__baslik { margin-top: 12px; font-size: clamp(30px, 6vw, 40px); line-height: 1.08; letter-spacing: -0.03em; font-weight: 600; color: var(--t-murekkep); }
.tanitim .hesap__alt { margin-top: 12px; font-size: 16px; line-height: 1.6; }
.tanitim .hesap__kart { margin-top: 32px; background: var(--t-kart); border: 1px solid var(--t-cizgi); border-radius: 20px; padding: 24px; box-shadow: 0 24px 48px -32px rgba(17, 17, 17, 0.2); }
@media (min-width: 640px) { .tanitim .hesap__kart { padding: 28px; } }
.tanitim .hesap__form { display: grid; gap: 18px; }
.tanitim .hesap__dip { margin-top: 24px; text-align: center; font-size: 14px; color: var(--t-soluk); }
.tanitim .hesap__dip a { color: var(--t-murekkep); font-weight: 500; text-decoration: underline; text-underline-offset: 3px; text-decoration-color: var(--t-cizgi-koyu); }
.tanitim .hesap__dip a:hover { text-decoration-color: var(--t-murekkep); }

.tanitim .alan { display: grid; gap: 6px; }
.tanitim .alan__etiket { font-size: 14px; font-weight: 500; color: var(--t-murekkep); }
.tanitim .alan__kutu { position: relative; }
.tanitim .alan__girdi {
  width: 100%; height: 48px; padding: 0 14px; border-radius: 12px;
  background: var(--t-zemin); border: 1px solid var(--t-cizgi-koyu); color: var(--t-murekkep);
  font: inherit; font-size: 16px;
  transition: border-color 0.2s ease, box-shadow 0.2s ease, background-color 0.2s ease;
}
.tanitim .alan__girdi::placeholder { color: #A8A6A0; }
.tanitim .alan__girdi:hover { border-color: #B9B6AD; }
.tanitim .alan__girdi:focus { outline: none; background: var(--t-kart); border-color: var(--t-murekkep); box-shadow: 0 0 0 4px rgba(18, 18, 18, 0.06); }
.tanitim .alan__girdi--goz { padding-right: 76px; }
.tanitim .alan__goz {
  position: absolute; right: 6px; top: 6px; height: 36px; padding: 0 12px; border-radius: 8px;
  font-family: var(--t-mono); font-size: 12px; color: var(--t-soluk);
}
.tanitim .alan__goz:hover { color: var(--t-murekkep); background: var(--t-ara); }
.tanitim .alan__ipucu { font-size: 13px; color: var(--t-soluk); }

.tanitim .uyari { padding: 12px 14px; border-radius: 12px; font-size: 14px; line-height: 1.5; background: var(--t-hata-zemin); color: var(--t-hata); }

.tanitim .belir { animation: tanitim-belir 0.6s cubic-bezier(0.2, 0.7, 0.2, 1) both; animation-delay: calc(var(--g, 0) * 70ms); }
@keyframes tanitim-belir { from { opacity: 0; transform: translateY(10px); } to { opacity: 1; transform: none; } }

@media (prefers-reduced-motion: reduce) {
  .tanitim .dugme, .tanitim .dugme svg { transition: none; }
  .tanitim .belir { animation: none; }
}
</style>
