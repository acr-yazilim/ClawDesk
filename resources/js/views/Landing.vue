<template>
  <TanitimSayfa>
    <!-- Hero -->
    <section class="kap acilis">
      <div class="acilis__metin">
        <p class="ust-yazi giris-hareket" style="--g: 0">{{ t('landing.eyebrow') }}</p>
        <h1 class="acilis__baslik giris-hareket" style="--g: 1">{{ t('landing.heroTitleA') }}<br><span>{{ t('landing.heroTitleB') }}</span></h1>
        <p class="acilis__alt giris-hareket" style="--g: 2">{{ t('landing.heroSubtitle') }}</p>
        <div class="acilis__dugmeler giris-hareket" style="--g: 3">
          <router-link :to="authStore.isAuthenticated ? '/admin' : '/register'" class="dugme dugme--koyu">
            {{ authStore.isAuthenticated ? t('landing.ctaDashboard') : t('landing.ctaPrimary') }}
            <svg viewBox="0 0 16 16" fill="none" aria-hidden="true"><path d="M3 8h10m-4-4 4 4-4 4" stroke="currentColor" stroke-width="1.6" stroke-linecap="round" stroke-linejoin="round"/></svg>
          </router-link>
          <a href="#nasil" class="dugme dugme--acik">{{ t('landing.ctaSecondary') }}</a>
        </div>
        <p class="acilis__not giris-hareket" style="--g: 4">{{ t('landing.heroNote') }}</p>
      </div>
      <div class="acilis__akis giris-hareket" style="--g: 2">
        <GorevAkisi />
      </div>
    </section>

    <!-- Architecture -->
    <section id="nedir" class="bolum">
      <div class="kap">
        <div class="bolum__bas" v-goster>
          <p class="ust-yazi">{{ t('landing.whatEyebrow') }}</p>
          <h2 class="bolum__baslik">{{ t('landing.whatTitle') }}</h2>
          <p class="bolum__alt">{{ t('landing.whatSubtitle') }}</p>
        </div>
        <div class="parcalar">
          <template v-for="(p, i) in content.PARCALAR" :key="p.baslik">
            <div class="parca" v-goster :style="{ '--sira': i }">
              <p class="parca__ad">{{ p.ad }}</p>
              <h3 class="parca__baslik">{{ p.baslik }}</h3>
              <p class="parca__metin">{{ p.metin }}</p>
            </div>
            <div v-if="i < content.PARCALAR.length - 1" class="bag" aria-hidden="true">
              <span class="bag__nokta" :style="{ '--gecikme': `${i * 0.9}s` }"></span>
            </div>
          </template>
        </div>
      </div>
    </section>

    <!-- How it works -->
    <section id="nasil" class="bolum bolum--ara">
      <div class="kap">
        <div class="bolum__bas" v-goster>
          <p class="ust-yazi">{{ t('landing.howEyebrow') }}</p>
          <h2 class="bolum__baslik">{{ t('landing.howTitle') }}</h2>
        </div>
        <ol class="adimlar">
          <li v-for="(a, i) in adimlar" :key="a.baslik" class="adim" v-goster :style="{ '--sira': i }">
            <span class="adim__no">0{{ i + 1 }}</span>
            <h3 class="adim__baslik">{{ a.baslik }}</h3>
            <p class="adim__metin">{{ a.metin }}</p>
          </li>
        </ol>
      </div>
    </section>

    <!-- Agents -->
    <section id="ajanlar" class="bolum">
      <div class="kap">
        <div class="bolum__bas" v-goster>
          <p class="ust-yazi">{{ t('landing.agentsEyebrow') }}</p>
          <h2 class="bolum__baslik">{{ t('landing.agentsTitle') }}</h2>
          <p class="bolum__alt">{{ t('landing.agentsSubtitle') }}</p>
        </div>
        <ol class="ajanlar">
          <li v-for="(a, i) in content.AJANLAR" :key="a.kimlik" class="ajan" v-goster :style="{ '--sira': i }">
            <div class="ajan__ust">
              <span class="ajan__no">0{{ i + 1 }}</span>
              <span class="ajan__kimlik">{{ a.kimlik }}</span>
            </div>
            <h3 class="ajan__ad">{{ a.ad }}</h3>
            <p class="ajan__metin">{{ a.metin }}</p>
          </li>
        </ol>
      </div>
    </section>

    <!-- Use cases -->
    <section class="bolum bolum--ara">
      <div class="kap">
        <div class="bolum__bas" v-goster>
          <p class="ust-yazi">{{ t('landing.useEyebrow') }}</p>
          <h2 class="bolum__baslik">{{ t('landing.useTitle') }}</h2>
        </div>
        <div class="kullanimlar">
          <div v-for="(k, i) in content.KULLANIMLAR" :key="k.baslik" class="kullanim" v-goster :style="{ '--sira': i }">
            <h3 class="kullanim__baslik">{{ k.baslik }}</h3>
            <p class="kullanim__metin">{{ k.metin }}</p>
          </div>
        </div>
      </div>
    </section>

    <!-- Safety & Controls -->
    <section class="bolum">
      <div class="kap">
        <div class="bolum__bas" v-goster>
          <p class="ust-yazi">{{ t('landing.controlEyebrow') }}</p>
          <h2 class="bolum__baslik">{{ t('landing.controlTitle') }}</h2>
        </div>
        <div class="ozellikler">
          <div v-for="(o, i) in kontroller" :key="o.key" class="ozellik" v-goster :style="{ '--sira': i }">
            <span class="ozellik__ikon" aria-hidden="true" v-html="o.ikon"></span>
            <div>
              <h3 class="ozellik__baslik">{{ o.baslik }}</h3>
              <p class="ozellik__metin">{{ o.metin }}</p>
            </div>
          </div>
        </div>
      </div>
    </section>

    <!-- FAQ -->
    <section id="sss" class="bolum bolum--ara">
      <div class="kap sss">
        <div class="bolum__bas" v-goster>
          <p class="ust-yazi">{{ t('landing.faqEyebrow') }}</p>
          <h2 class="bolum__baslik">{{ t('landing.faqTitle') }}</h2>
        </div>
        <div class="sss__liste" v-goster>
          <details v-for="q in content.SSS" :key="q.soru" class="sss__madde">
            <summary class="sss__soru">{{ q.soru }}<span class="sss__isaret" aria-hidden="true"></span></summary>
            <p class="sss__cevap">{{ q.cevap }}</p>
          </details>
        </div>
      </div>
    </section>

    <!-- License -->
    <section id="license" class="bolum">
      <div class="kap">
        <div class="bolum__bas" v-goster>
          <p class="ust-yazi">{{ t('landing.licenseEyebrow') }}</p>
          <h2 class="bolum__baslik">{{ t('landing.licenseTitle') }}</h2>
          <p class="bolum__alt">{{ t('landing.licenseSubtitle') }}</p>
        </div>
        <div class="lisans-grid">
          <div class="fiyat__kart" v-goster>
            <span class="fiyat__ad">{{ t('landing.freeBadge') }}</span>
            <div class="fiyat__tutar">
              <span class="fiyat__sayi">{{ t('landing.freePrice') }}</span>
              <span class="fiyat__birim">{{ t('landing.freePeriod') }}</span>
            </div>
            <p class="fiyat__yillik">{{ t('landing.freeDesc') }}</p>
            <ul class="fiyat__liste">
              <li v-for="f in freeFeatures" :key="f">
                <svg viewBox="0 0 16 16" fill="none" aria-hidden="true"><path d="M3.5 8.5l3 3 6-6.5" stroke="currentColor" stroke-width="1.6" stroke-linecap="round" stroke-linejoin="round"/></svg>
                {{ f }}
              </li>
            </ul>
            <router-link :to="authStore.isAuthenticated ? '/admin' : '/register'" class="dugme dugme--koyu dugme--tam">
              {{ authStore.isAuthenticated ? t('landing.ctaDashboard') : t('landing.freeCta') }}
            </router-link>
          </div>

          <div class="fiyat__kart fiyat__kart--ticari" v-goster>
            <span class="fiyat__ad">{{ t('landing.commBadge') }}</span>
            <div class="fiyat__tutar">
              <span class="fiyat__sayi">{{ t('landing.commPrice') }}</span>
              <span class="fiyat__birim">{{ t('landing.commPeriod') }}</span>
            </div>
            <p class="fiyat__yillik">{{ t('landing.commDesc') }}</p>
            <ul class="fiyat__liste">
              <li v-for="f in commFeatures" :key="f">
                <svg viewBox="0 0 16 16" fill="none" aria-hidden="true"><path d="M3.5 8.5l3 3 6-6.5" stroke="currentColor" stroke-width="1.6" stroke-linecap="round" stroke-linejoin="round"/></svg>
                {{ f }}
              </li>
            </ul>
            <a href="https://www.paypal.com/paypalme/myzeqaydin/300USD" target="_blank" rel="noopener" class="dugme dugme--acik dugme--tam">{{ t('landing.commCta') }}</a>
          </div>
        </div>
      </div>
    </section>

    <!-- Desktop Runner Download -->
    <section id="download" class="bolum bolum--ara">
      <div class="kap indir">
        <div v-goster>
          <p class="ust-yazi">{{ t('landing.dlEyebrow') }}</p>
          <h2 class="bolum__baslik">{{ t('landing.dlTitle') }}</h2>
          <p class="bolum__alt">{{ t('landing.dlSubtitle') }}</p>
        </div>
        <div class="indir__liste" v-goster>
          <div v-for="p in platformlar" :key="p.kod" class="indir__satir">
            <div>
              <p class="indir__ad">{{ p.ad }}</p>
              <p class="indir__bilgi">{{ platformLine(p.bilgi, downloads[p.kod]) }}</p>
            </div>
            <button type="button" class="dugme dugme--acik dugme--kucuk" @click="handleDownload(p.kod)">
              {{ t('landing.dlBtn') }} <span class="indir__uzanti">{{ p.uzanti }}</span>
            </button>
          </div>
          <p v-if="downloadMsg" class="indir__mesaj" :class="{ 'indir__mesaj--hata': downloadError }" role="status">{{ downloadMsg }}</p>
        </div>
      </div>
    </section>
  </TanitimSayfa>
</template>

<script setup>
import { computed, ref, onMounted, onUnmounted } from 'vue';
import axios from 'axios';
import { useAuthStore } from '../stores/authStore';
import { downloadsFrom, platformLine } from '../lib/downloads.js';
import GorevAkisi from '../components/tanitim/GorevAkisi.vue';
import TanitimSayfa from '../components/tanitim/TanitimSayfa.vue';
import { getLandingContent } from '../lib/tanitimIcerik.js';
import { useI18n } from '../lib/i18n.js';

const authStore = useAuthStore();
const { t, locale } = useI18n();

const content = computed(() => getLandingContent(locale.value));
const downloadMsg = ref('');
const downloadError = ref(false);
const downloads = ref({});

const adimlar = computed(() => [
  { baslik: t('landing.step1Title'), metin: t('landing.step1Body') },
  { baslik: t('landing.step2Title'), metin: t('landing.step2Body') },
  { baslik: t('landing.step3Title'), metin: t('landing.step3Body') },
]);

const IKON = (yol) => `<svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.5" stroke-linecap="round" stroke-linejoin="round">${yol}</svg>`;
const KONTROL_IKONU = {
  approval: IKON('<path d="M9 12l2 2 4-4"/><path d="M12 3l7 3v6c0 4.5-3 7.5-7 9-4-1.5-7-4.5-7-9V6z"/>'),
  decisions: IKON('<path d="M21 12a8 8 0 01-11.7 7.1L4 20l1-4.6A8 8 0 1121 12z"/><path d="M9.5 9.5a2.5 2.5 0 014.6 1.4c0 1.6-2.1 2.1-2.1 3.1"/><path d="M12 17h.01"/>'),
  guard: IKON('<rect x="5" y="11" width="14" height="10" rx="2"/><path d="M8 11V7a4 4 0 018 0v4"/>'),
  time: IKON('<circle cx="12" cy="13" r="8"/><path d="M12 9v4l2.5 2.5"/><path d="M9 2h6"/>'),
};
const kontroller = computed(() => content.value.KONTROLLER.map((k) => ({ ...k, ikon: KONTROL_IKONU[k.key] ?? '' })));

const freeFeatures = computed(() => [
  t('landing.freeF1'), t('landing.freeF2'), t('landing.freeF3'), t('landing.freeF4'), t('landing.freeF5'),
]);
const commFeatures = computed(() => [
  t('landing.commF1'), t('landing.commF2'), t('landing.commF3'), t('landing.commF4'), t('landing.commF5'),
]);

const platformlar = computed(() => [
  { kod: 'mac', ad: 'macOS', bilgi: t('landing.dlMacInfo'), uzanti: '.dmg' },
  { kod: 'ubuntu', ad: 'Ubuntu Linux', bilgi: t('landing.dlLinuxInfo'), uzanti: '.tar.gz' },
]);

const hareketsiz = typeof window === 'undefined'
  || !('IntersectionObserver' in window)
  || window.matchMedia?.('(prefers-reduced-motion: reduce)').matches === true;
let gozcu = null;
const vGoster = {
  mounted(el) {
    if (hareketsiz) return;
    el.classList.add('goster');
    gozcu ??= new IntersectionObserver((girdiler) => {
      for (const g of girdiler) {
        if (g.isIntersecting) {
          g.target.classList.add('goster--gorundu');
          gozcu.unobserve(g.target);
        }
      }
    }, { rootMargin: '0px 0px -40px 0px', threshold: 0 });
    gozcu.observe(el);
  },
  unmounted(el) { gozcu?.unobserve(el); },
};

const loadDownloads = async () => {
  try {
    const res = await axios.get('/api/downloads');
    downloads.value = downloadsFrom(res.data);
  } catch {
    downloads.value = {};
  }
};

const handleDownload = async (platform) => {
  downloadMsg.value = '';
  downloadError.value = false;

  if (!authStore.isAuthenticated) {
    downloadMsg.value = t('landing.dlSignInRequired');
    downloadError.value = true;
    return;
  }

  try {
    const res = await axios.get(`/api/downloads/${platform}`);
    if (res.data.url) {
      window.open(res.data.url, '_blank');
    }
  } catch (err) {
    downloadError.value = true;
    if (err.response?.status === 404) {
      downloadMsg.value = t('landing.dlNotHosted');
    } else {
      downloadMsg.value = t('landing.dlError');
    }
  }
};

onMounted(loadDownloads);
onUnmounted(() => {
  gozcu?.disconnect();
  gozcu = null;
});
</script>

<style scoped>
.acilis {
  display: grid; gap: 48px; align-items: center;
  padding-top: 56px; padding-bottom: 88px;
}
@media (min-width: 1024px) {
  .acilis { grid-template-columns: 1.05fr 0.95fr; gap: 72px; padding-top: 96px; padding-bottom: 128px; }
}
.acilis__baslik {
  margin-top: 18px;
  font-size: clamp(38px, 6.5vw, 64px); line-height: 1.04; letter-spacing: -0.035em; font-weight: 600;
  color: var(--t-murekkep);
}
.acilis__baslik span { color: var(--t-soluk); }
.acilis__alt { margin-top: 24px; max-width: 32em; font-size: 18px; line-height: 1.6; }
.acilis__dugmeler { margin-top: 32px; display: flex; flex-wrap: wrap; gap: 12px; }
.acilis__not { margin-top: 24px; font-size: 13px; color: var(--t-soluk); display: flex; align-items: center; gap: 8px; }
.acilis__not::before { content: ''; width: 6px; height: 6px; border-radius: 99px; background: var(--t-vurgu); flex: none; }
.acilis__akis { width: 100%; max-width: 460px; justify-self: center; }
@media (min-width: 1024px) { .acilis__akis { justify-self: end; } }

.giris-hareket { animation: yukari 0.7s cubic-bezier(0.2, 0.7, 0.2, 1) both; animation-delay: calc(var(--g, 0) * 80ms); }
@keyframes yukari { from { opacity: 0; transform: translateY(12px); } to { opacity: 1; transform: none; } }

.bolum { padding: 96px 0; border-top: 1px solid var(--t-cizgi); scroll-margin-top: 64px; }
.bolum--ara { background: var(--t-ara); }
@media (max-width: 639px) { .bolum { padding: 72px 0; } }
.bolum__bas { max-width: 640px; }
.bolum__baslik {
  margin-top: 12px; font-size: clamp(28px, 4vw, 40px); line-height: 1.1; letter-spacing: -0.025em; font-weight: 600;
  color: var(--t-murekkep);
}
.bolum__alt { margin-top: 16px; font-size: 16px; line-height: 1.6; max-width: 38em; }

.adimlar { list-style: none; padding: 0; margin: 56px 0 0; display: grid; gap: 40px; }
@media (min-width: 768px) { .adimlar { grid-template-columns: repeat(3, 1fr); gap: 32px; } }
.adim { position: relative; padding-top: 24px; }
.adim::before { content: ''; position: absolute; top: 0; left: 0; right: 0; height: 1px; background: var(--t-murekkep); transform-origin: left; transform: scaleX(1); }
.adim__no { font-family: var(--t-mono); font-size: 13px; color: var(--t-soluk); }
.adim__baslik { margin-top: 20px; font-size: 20px; font-weight: 600; letter-spacing: -0.015em; color: var(--t-murekkep); }
.adim__metin { margin-top: 10px; font-size: 15px; line-height: 1.6; }

.ozellikler { margin-top: 56px; display: grid; gap: 1px; background: var(--t-cizgi); border: 1px solid var(--t-cizgi); border-radius: 20px; overflow: hidden; }
@media (min-width: 768px) { .ozellikler { grid-template-columns: repeat(2, 1fr); } }
.ozellik { display: flex; gap: 16px; padding: 28px; background: var(--t-kart); }
.ozellik__ikon { flex: none; width: 40px; height: 40px; border-radius: 12px; display: grid; place-items: center; background: var(--t-zemin); border: 1px solid var(--t-cizgi); color: var(--t-murekkep); }
.ozellik__ikon :deep(svg) { width: 20px; height: 20px; }
.ozellik__baslik { font-size: 17px; font-weight: 600; letter-spacing: -0.01em; color: var(--t-murekkep); }
.ozellik__metin { margin-top: 6px; font-size: 15px; line-height: 1.6; }

.parcalar { margin-top: 56px; display: grid; gap: 0; grid-template-columns: 1fr; }
@media (min-width: 900px) { .parcalar { grid-template-columns: 1fr 56px 1fr 56px 1fr; align-items: stretch; } }
.parca { background: var(--t-kart); border: 1px solid var(--t-cizgi); border-radius: 20px; padding: 24px; }
.parca__ad { font-family: var(--t-mono); font-size: 12px; color: var(--t-vurgu); }
.parca__baslik { margin-top: 10px; font-size: 19px; font-weight: 600; letter-spacing: -0.015em; color: var(--t-murekkep); }
.parca__metin { margin-top: 8px; font-size: 15px; line-height: 1.6; }
.bag { position: relative; height: 40px; }
.bag::before { content: ''; position: absolute; left: 50%; top: 0; bottom: 0; width: 1px; background: var(--t-cizgi-koyu); }
.bag__nokta { position: absolute; left: 50%; top: 0; width: 7px; height: 7px; margin-left: -3px; border-radius: 99px; background: var(--t-vurgu); animation: bag-dikey 1.8s ease-in-out infinite; animation-delay: var(--gecikme, 0s); }
@media (min-width: 900px) {
  .bag { height: auto; }
  .bag::before { left: 0; right: 0; top: 50%; bottom: auto; width: auto; height: 1px; }
  .bag__nokta { left: 0; top: 50%; margin-left: 0; margin-top: -3px; animation-name: bag-yatay; }
}
@keyframes bag-dikey { 0% { top: 0; opacity: 0; } 15% { opacity: 1; } 85% { opacity: 1; } 100% { top: calc(100% - 7px); opacity: 0; } }
@keyframes bag-yatay { 0% { left: 0; opacity: 0; } 15% { opacity: 1; } 85% { opacity: 1; } 100% { left: calc(100% - 7px); opacity: 0; } }

.ajanlar { list-style: none; padding: 0; margin: 56px 0 0; display: grid; gap: 16px; }
@media (min-width: 640px) { .ajanlar { grid-template-columns: repeat(2, 1fr); } }
@media (min-width: 1024px) { .ajanlar { grid-template-columns: repeat(3, 1fr); } }
.ajan { padding: 22px; border-radius: 18px; background: var(--t-kart); border: 1px solid var(--t-cizgi); }
.ajan__ust { display: flex; align-items: center; justify-content: space-between; }
.ajan__no { font-family: var(--t-mono); font-size: 12px; color: var(--t-soluk); }
.ajan__kimlik { font-family: var(--t-mono); font-size: 12px; color: var(--t-soluk); padding: 2px 8px; border-radius: 6px; background: var(--t-zemin); border: 1px solid var(--t-cizgi); }
.ajan__ad { margin-top: 16px; font-size: 18px; font-weight: 600; letter-spacing: -0.015em; color: var(--t-murekkep); }
.ajan__metin { margin-top: 6px; font-size: 15px; line-height: 1.6; }

.kullanimlar { margin-top: 56px; display: grid; gap: 32px; }
@media (min-width: 768px) { .kullanimlar { grid-template-columns: repeat(3, 1fr); } }
.kullanim { padding-left: 18px; border-left: 2px solid var(--t-vurgu); }
.kullanim__baslik { font-size: 18px; font-weight: 600; letter-spacing: -0.015em; color: var(--t-murekkep); }
.kullanim__metin { margin-top: 8px; font-size: 15px; line-height: 1.6; }

.sss { display: grid; gap: 40px; }
@media (min-width: 900px) { .sss { grid-template-columns: 1fr 1.4fr; gap: 80px; align-items: start; } }
.sss__liste { border-top: 1px solid var(--t-cizgi-koyu); }
.sss__madde { border-bottom: 1px solid var(--t-cizgi-koyu); }
.sss__soru {
  list-style: none; cursor: pointer; display: flex; align-items: center; justify-content: space-between; gap: 16px;
  padding: 20px 0; font-size: 17px; font-weight: 500; color: var(--t-murekkep);
}
.sss__soru::-webkit-details-marker { display: none; }
.sss__isaret { position: relative; flex: none; width: 14px; height: 14px; }
.sss__isaret::before, .sss__isaret::after { content: ''; position: absolute; left: 0; right: 0; top: 50%; height: 1.5px; margin-top: -0.75px; background: var(--t-murekkep); transition: transform 0.25s ease; }
.sss__isaret::after { transform: rotate(90deg); }
.sss__madde[open] .sss__isaret::after { transform: rotate(0deg); }
.sss__cevap { padding: 0 32px 22px 0; font-size: 15px; line-height: 1.65; animation: sss-ac 0.3s ease both; }
@keyframes sss-ac { from { opacity: 0; transform: translateY(-4px); } to { opacity: 1; transform: none; } }

.lisans-grid { margin-top: 48px; display: grid; gap: 24px; }
@media (min-width: 820px) { .lisans-grid { grid-template-columns: repeat(2, 1fr); } }
.fiyat__kart { background: var(--t-kart); border: 1px solid var(--t-cizgi); border-radius: 24px; padding: 28px; box-shadow: 0 24px 48px -32px rgba(17, 17, 17, 0.16); display: flex; flex-direction: column; }
.fiyat__kart--ticari { border-color: var(--t-vurgu); }
.fiyat__ad { font-family: var(--t-mono); font-size: 12px; text-transform: uppercase; letter-spacing: 0.04em; color: var(--t-soluk); }
.fiyat__tutar { margin-top: 16px; display: flex; align-items: baseline; gap: 8px; }
.fiyat__sayi { font-size: 52px; line-height: 1; font-weight: 600; letter-spacing: -0.04em; color: var(--t-murekkep); font-variant-numeric: tabular-nums; }
.fiyat__birim { font-size: 16px; color: var(--t-soluk); }
.fiyat__yillik { margin-top: 12px; font-size: 14px; line-height: 1.5; color: var(--t-soluk); }
.fiyat__liste { list-style: none; padding: 22px 0; margin: 22px 0; border-top: 1px solid var(--t-cizgi); border-bottom: 1px solid var(--t-cizgi); display: grid; gap: 12px; flex-grow: 1; }
.fiyat__liste li { display: flex; align-items: center; gap: 10px; font-size: 15px; color: var(--t-murekkep); }
.fiyat__liste svg { width: 16px; height: 16px; color: var(--t-vurgu); flex: none; }

.indir { display: grid; gap: 40px; align-items: center; }
@media (min-width: 900px) { .indir { grid-template-columns: 1fr 420px; gap: 80px; } }
.indir__liste { background: var(--t-kart); border: 1px solid var(--t-cizgi); border-radius: 20px; padding: 8px 20px; }
.indir__satir { display: flex; align-items: center; justify-content: space-between; gap: 16px; padding: 16px 0; }
.indir__satir + .indir__satir { border-top: 1px solid var(--t-cizgi); }
.indir__ad { font-size: 16px; font-weight: 600; color: var(--t-murekkep); }
.indir__bilgi { margin-top: 2px; font-family: var(--t-mono); font-size: 12px; color: var(--t-soluk); }
.indir__uzanti { font-family: var(--t-mono); font-size: 12px; color: var(--t-soluk); }
.indir__mesaj { margin: 4px 0 12px; padding: 10px 12px; border-radius: 12px; font-size: 14px; background: var(--t-vurgu-acik); color: var(--t-vurgu); }
.indir__mesaj--hata { background: #FDF0EE; color: #B42318; }

.goster { opacity: 0; transform: translateY(16px); transition: opacity 0.6s ease, transform 0.6s cubic-bezier(0.2, 0.7, 0.2, 1); transition-delay: calc(var(--sira, 0) * 90ms); }
.goster--gorundu { opacity: 1; transform: none; }
.adim.goster::before { transform: scaleX(0); transition: transform 0.9s cubic-bezier(0.2, 0.7, 0.2, 1); transition-delay: calc(var(--sira, 0) * 90ms + 150ms); }
.adim.goster--gorundu::before { transform: scaleX(1); }

@media (prefers-reduced-motion: reduce) {
  .giris-hareket { animation: none; }
  .bag__nokta { display: none; }
  .sss__cevap { animation: none; }
  .sss__isaret::before, .sss__isaret::after { transition: none; }
}
</style>
