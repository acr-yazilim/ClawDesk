<template>
  <div class="akis" :class="{ 'akis--sabit': sabit }" role="img" :aria-label="t('flow.aria')">
    <div class="akis__ust">
      <span class="akis__etiket">{{ t('flow.taskLabel') }}</span>
      <span class="akis__durum" :class="{ 'akis__durum--bitti': durum.bitti }">
        <span class="akis__nokta"></span>{{ durum.bitti ? t('flow.done') : t('flow.running') }}
      </span>
    </div>
    <p class="akis__baslik">{{ t('flow.title') }}</p>

    <div class="akis__liste" aria-hidden="true">
      <span class="akis__cizgi"><span class="akis__dolgu" :style="{ transform: `scaleY(${dolgu})` }"></span></span>
      <ol class="akis__ol">
        <li v-for="(a, i) in steps" :key="a.ad" class="akis__adim" :class="`akis__adim--${adimHali(i, durum)}`">
          <span class="akis__isaret">
            <svg v-if="adimHali(i, durum) === 'bitti'" viewBox="0 0 16 16" fill="none"><path d="M4 8.5l2.5 2.5L12 5.5" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round"/></svg>
          </span>
          <span class="akis__ad">{{ a.ad }}</span>
          <span class="akis__sag">
            <span v-if="adimHali(i, durum) === 'bitti'" class="akis__sonuc">{{ a.sonuc }}</span>
            <span v-else-if="adimHali(i, durum) === 'calisiyor'" class="akis__ajan">{{ a.ajan }}…</span>
          </span>
        </li>
      </ol>
    </div>

    <div class="akis__bildirim" :class="{ 'akis__bildirim--goster': durum.bitti }" aria-hidden="true">
      <span class="akis__tg">
        <svg viewBox="0 0 24 24" fill="currentColor"><path d="M9.8 15.3l-.4 4.1c.6 0 .8-.2 1.1-.5l2.6-2.5 5.4 4c1 .5 1.7.3 2-.9l3.5-16.6c.4-1.5-.5-2.1-1.5-1.7L1.8 9.4c-1.4.6-1.4 1.4-.2 1.7l5.2 1.6L18.9 5c.6-.4 1.1-.2.7.2"/></svg>
      </span>
      <span class="akis__mesaj"><b>ClawDesk</b> · #128 {{ t('flow.notify') }}</span>
    </div>
  </div>
</template>

<script setup>
import { computed, onMounted, onUnmounted, ref } from 'vue';
import { getFlowSteps, akisDurumu, sabitDurum, adimHali } from '../../lib/tanitimAkisi.js';
import { useI18n } from '../../lib/i18n.js';

const { t, locale } = useI18n();
const steps = computed(() => getFlowSteps(locale.value));

const sabit = typeof window !== 'undefined'
  && window.matchMedia?.('(prefers-reduced-motion: reduce)').matches === true;

const gecen = ref(0);
const durum = computed(() => (sabit ? sabitDurum(steps.value.length) : akisDurumu(gecen.value, steps.value.length)));
const dolgu = computed(() => {
  const d = durum.value;
  if (d.bitti) return 1;
  return Math.min(1, (d.biten + d.ilerleme) / (steps.value.length - 1));
});

let zamanlayici = null;
let baslangic = 0;
onMounted(() => {
  if (sabit) return;
  baslangic = performance.now();
  zamanlayici = setInterval(() => { gecen.value = performance.now() - baslangic; }, 100);
});
onUnmounted(() => clearInterval(zamanlayici));
</script>

<style scoped>
.akis {
  --satir: 40px;
  position: relative;
  background: var(--t-kart);
  border: 1px solid var(--t-cizgi);
  border-radius: 20px;
  padding: 20px 20px 18px;
  box-shadow: 0 1px 0 rgba(17, 17, 17, 0.02), 0 24px 48px -28px rgba(17, 17, 17, 0.18);
  font-family: var(--t-yazi);
}
.akis__ust { display: flex; align-items: center; justify-content: space-between; }
.akis__etiket { font-family: var(--t-mono); font-size: 12px; color: var(--t-soluk); }
.akis__durum {
  display: inline-flex; align-items: center; gap: 6px;
  font-family: var(--t-mono); font-size: 12px; color: var(--t-soluk);
}
.akis__nokta { width: 6px; height: 6px; border-radius: 99px; background: var(--t-vurgu); animation: nabiz 1.4s ease-in-out infinite; }
.akis__durum--bitti .akis__nokta { animation: none; }
.akis__baslik { margin: 10px 0 18px; font-size: 17px; font-weight: 600; letter-spacing: -0.01em; color: var(--t-murekkep); }

.akis__liste { position: relative; }
.akis__ol { list-style: none; margin: 0; padding: 0; }
.akis__cizgi {
  position: absolute; left: 9px; top: calc(var(--satir) / 2); bottom: calc(var(--satir) / 2);
  width: 2px; background: var(--t-cizgi); border-radius: 2px; overflow: hidden;
}
.akis__dolgu {
  position: absolute; inset: 0; background: var(--t-murekkep);
  transform-origin: top; transition: transform 0.25s linear;
}
.akis__adim {
  position: relative; display: grid; grid-template-columns: 20px 84px 1fr; align-items: center; gap: 12px;
  height: var(--satir);
}
.akis__isaret {
  width: 20px; height: 20px; border-radius: 99px; display: grid; place-items: center;
  background: var(--t-kart); border: 1.5px solid var(--t-cizgi-koyu);
  transition: background 0.3s ease, border-color 0.3s ease, color 0.3s ease;
}
.akis__isaret svg { width: 14px; height: 14px; }
.akis__ad { font-size: 14px; color: var(--t-soluk); transition: color 0.3s ease; }
.akis__sag { min-width: 0; text-align: right; overflow: hidden; }
.akis__sonuc, .akis__ajan {
  display: inline-block; font-family: var(--t-mono); font-size: 12px; white-space: nowrap;
  animation: belir 0.35s ease both;
}
.akis__sonuc { color: var(--t-soluk); }
.akis__ajan { color: var(--t-vurgu); }

.akis__adim--bitti .akis__isaret { background: var(--t-murekkep); border-color: var(--t-murekkep); color: #fff; }
.akis__adim--bitti .akis__ad { color: var(--t-murekkep); }
.akis__adim--calisiyor .akis__isaret { border-color: var(--t-vurgu); box-shadow: 0 0 0 4px var(--t-vurgu-acik); }
.akis__adim--calisiyor .akis__ad { color: var(--t-murekkep); font-weight: 600; }

.akis__bildirim {
  display: flex; align-items: center; gap: 10px;
  margin-top: 14px; padding: 10px 12px; border-radius: 12px;
  background: var(--t-zemin); border: 1px solid var(--t-cizgi);
  font-size: 13px; color: var(--t-murekkep);
  opacity: 0; transform: translateY(6px);
  transition: opacity 0.35s ease, transform 0.35s ease;
}
.akis__bildirim--goster { opacity: 1; transform: none; }
.akis__tg { width: 24px; height: 24px; border-radius: 99px; background: #229ED9; color: #fff; display: grid; place-items: center; flex: none; }
.akis__tg svg { width: 13px; height: 13px; margin-left: -1px; }
.akis__mesaj { min-width: 0; overflow: hidden; text-overflow: ellipsis; white-space: nowrap; }

@keyframes belir { from { opacity: 0; transform: translateX(4px); } to { opacity: 1; transform: none; } }
@keyframes nabiz { 0%, 100% { opacity: 1; } 50% { opacity: 0.25; } }

@media (prefers-reduced-motion: reduce) {
  .akis *, .akis *::before, .akis *::after { animation: none !important; transition: none !important; }
}
</style>
