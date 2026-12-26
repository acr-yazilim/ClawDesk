<template>
  <TanitimSayfa>
    <section class="hesap">
      <p class="ust-yazi belir" style="--g: 0">{{ t('auth.registerEyebrow') }}</p>
      <h1 class="hesap__baslik belir" style="--g: 1">{{ t('auth.registerTitle') }}</h1>
      <p class="hesap__alt belir" style="--g: 2">{{ t('auth.registerSubtitle') }}</p>

      <div class="hesap__kart belir" style="--g: 3">
        <form class="hesap__form" novalidate @submit.prevent="handleRegister">
          <p v-if="error" class="uyari" role="alert">{{ error }}</p>

          <div class="alan">
            <label for="name" class="alan__etiket">{{ t('auth.name') }}</label>
            <input id="name" v-model.trim="name" class="alan__girdi" type="text" autocomplete="name" required autofocus>
          </div>

          <div class="alan">
            <label for="email" class="alan__etiket">{{ t('auth.email') }}</label>
            <input id="email" v-model.trim="email" class="alan__girdi" type="email" autocomplete="email"
                   inputmode="email" autocapitalize="off" spellcheck="false" required :placeholder="t('auth.emailPlaceholder')">
          </div>

          <div class="alan">
            <label for="password" class="alan__etiket">{{ t('auth.password') }}</label>
            <div class="alan__kutu">
              <input id="password" v-model="password" class="alan__girdi alan__girdi--goz"
                     :type="sifreAcik ? 'text' : 'password'" autocomplete="new-password" required
                     aria-describedby="sifre-ipucu">
              <button type="button" class="alan__goz" :aria-pressed="sifreAcik"
                      :aria-label="sifreAcik ? t('auth.hidePassword') : t('auth.showPassword')" @click="sifreAcik = !sifreAcik">
                {{ sifreAcik ? t('common.hide') : t('common.show') }}
              </button>
            </div>
            <p id="sifre-ipucu" class="alan__ipucu">{{ t('auth.passwordHint', { min: SIFRE_EN_AZ }) }}</p>
          </div>

          <div class="alan">
            <label for="password_confirmation" class="alan__etiket">{{ t('auth.passwordConfirm') }}</label>
            <input id="password_confirmation" v-model="passwordConfirmation" class="alan__girdi"
                   :type="sifreAcik ? 'text' : 'password'" autocomplete="new-password" required>
          </div>

          <button type="submit" class="dugme dugme--koyu dugme--tam" :disabled="isLoading">
            {{ isLoading ? t('auth.registering') : t('auth.registerBtn') }}
          </button>
        </form>
      </div>

      <p class="hesap__dip belir" style="--g: 4">
        {{ t('auth.hasAccount') }} <router-link to="/login">{{ t('auth.signInLink') }}</router-link>
      </p>
    </section>
  </TanitimSayfa>
</template>

<script setup>
import { ref } from 'vue';
import { useRouter } from 'vue-router';
import { useAuthStore } from '../stores/authStore';
import { SIFRE_EN_AZ, kayitHatasi, kayitOnDenetim } from '../lib/hesapFormu.js';
import { useI18n } from '../lib/i18n.js';
import TanitimSayfa from '../components/tanitim/TanitimSayfa.vue';

const router = useRouter();
const authStore = useAuthStore();
const { t, locale } = useI18n();

const name = ref('');
const email = ref('');
const password = ref('');
const passwordConfirmation = ref('');
const sifreAcik = ref(false);
const error = ref('');
const isLoading = ref(false);

const handleRegister = async () => {
  if (isLoading.value) return;
  if (!name.value || !email.value) {
    error.value = t('auth.errEmptyRegister');
    return;
  }
  const problem = kayitOnDenetim({
    sifre: password.value,
    tekrar: passwordConfirmation.value,
  }, locale.value);
  if (problem) {
    error.value = problem;
    return;
  }

  isLoading.value = true;
  error.value = '';

  try {
    await authStore.register(name.value, email.value, password.value, passwordConfirmation.value);
    router.push('/admin');
  } catch (err) {
    error.value = kayitHatasi(err, locale.value);
  } finally {
    isLoading.value = false;
  }
};
</script>
