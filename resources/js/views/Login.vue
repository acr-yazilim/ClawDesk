<template>
  <TanitimSayfa>
    <section class="hesap">
      <p class="ust-yazi belir" style="--g: 0">{{ t('auth.loginEyebrow') }}</p>
      <h1 class="hesap__baslik belir" style="--g: 1">{{ t('auth.loginTitle') }}</h1>
      <p class="hesap__alt belir" style="--g: 2">{{ t('auth.loginSubtitle') }}</p>

      <div class="hesap__kart belir" style="--g: 3">
        <form class="hesap__form" novalidate @submit.prevent="handleLogin($event)">
          <p v-if="error" class="uyari" role="alert">{{ error }}</p>

          <div class="alan">
            <label for="email" class="alan__etiket">{{ t('auth.email') }}</label>
            <input id="email" v-model.trim="email" class="alan__girdi" name="email" type="email"
                   autocomplete="email" inputmode="email" autocapitalize="off" spellcheck="false"
                   required autofocus :placeholder="t('auth.emailPlaceholder')">
          </div>

          <div class="alan">
            <label for="password" class="alan__etiket">{{ t('auth.password') }}</label>
            <div class="alan__kutu">
              <input id="password" v-model="password" class="alan__girdi alan__girdi--goz" name="password"
                     :type="sifreAcik ? 'text' : 'password'" autocomplete="current-password" required>
              <button type="button" class="alan__goz" :aria-pressed="sifreAcik"
                      :aria-label="sifreAcik ? t('auth.hidePassword') : t('auth.showPassword')" @click="sifreAcik = !sifreAcik">
                {{ sifreAcik ? t('common.hide') : t('common.show') }}
              </button>
            </div>
          </div>

          <button type="submit" class="dugme dugme--koyu dugme--tam" :disabled="isLoading">
            {{ isLoading ? t('auth.signingIn') : t('auth.signInBtn') }}
          </button>
        </form>
      </div>

      <p class="hesap__dip belir" style="--g: 4">
        {{ t('auth.noAccount') }} <router-link to="/register">{{ t('auth.createAccountLink') }}</router-link>
      </p>
    </section>
  </TanitimSayfa>
</template>

<script setup>
import { ref } from 'vue';
import { useRouter } from 'vue-router';
import { useAuthStore } from '../stores/authStore';
import { girisHatasi } from '../lib/hesapFormu.js';
import { useI18n } from '../lib/i18n.js';
import TanitimSayfa from '../components/tanitim/TanitimSayfa.vue';

const router = useRouter();
const authStore = useAuthStore();
const { t, locale } = useI18n();

const email = ref('');
const password = ref('');
const sifreAcik = ref(false);
const error = ref('');
const isLoading = ref(false);

const handleLogin = async (olay) => {
  if (isLoading.value) return;
  const form = olay?.target;
  if (!email.value && form?.email?.value) email.value = form.email.value.trim();
  if (!password.value && form?.password?.value) password.value = form.password.value;
  if (!email.value || !password.value) {
    error.value = t('auth.errEmptyLogin');
    return;
  }
  isLoading.value = true;
  error.value = '';

  try {
    await authStore.login(email.value, password.value);
    router.push('/admin');
  } catch (err) {
    error.value = girisHatasi(err, locale.value);
  } finally {
    isLoading.value = false;
  }
};
</script>
