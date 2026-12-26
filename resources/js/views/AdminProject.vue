<template>
  <div class="admin-project-wrapper">
    <div class="space-y-8" v-if="store.currentProject && !store.loadingProject">
    <!-- Header -->
    <div class="pn-kart p-5 sm:p-6">
      <div class="flex flex-col sm:flex-row items-start sm:items-center justify-between gap-4">
        <div>
          <router-link to="/admin" class="pn-ust-yazi hover:text-gray-300 mb-2 inline-block">{{ t('proj.back') }}</router-link>
          
          <div class="flex items-center gap-2">
            <h1 v-if="!editingProjectName" class="pn-baslik flex items-center gap-2">
              {{ store.currentProject.name }}
              <button @click="startEditProjectName" class="pn-dugme pn-dugme--hayalet pn-dugme--ikon" title="Adı düzenle" aria-label="Proje adını düzenle">
                <svg class="w-4 h-4" fill="none" stroke="currentColor" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M15.232 5.232l3.536 3.536m-2.036-5.036a2.5 2.5 0 113.536 3.536L6.5 21.036H3v-3.572L16.732 3.732z"/></svg>
              </button>
            </h1>
            <input v-else v-model="editProjectName" @keyup.enter="saveProjectName" @blur="saveProjectName" type="text" class="bg-gray-950 border border-gray-700 rounded-lg px-3 py-1 text-xl font-bold text-white w-full max-w-sm focus:outline-none focus:border-indigo-500" autofocus>
          </div>
          
          <p class="pn-alt">{{ store.currentProject.description }}</p>
        </div>
        <div class="flex gap-2 flex-wrap">
          <button type="button" class="pn-dugme pn-dugme--ikincil pn-dugme--kucuk" :title="t('dash.apiKey')" @click="copyText(store.currentProject.api_key)"><svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.6" aria-hidden="true"><rect x="8" y="8" width="12" height="12" rx="2"/><path d="M16 8V6a2 2 0 00-2-2H6a2 2 0 00-2 2v8a2 2 0 002 2h2"/></svg>{{ t('dash.apiKey') }}</button>
          <button type="button" class="pn-dugme pn-dugme--ikincil pn-dugme--kucuk" :title="t('dash.clientKey')" @click="copyText(store.currentProject.client_key)"><svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.6" aria-hidden="true"><rect x="8" y="8" width="12" height="12" rx="2"/><path d="M16 8V6a2 2 0 00-2-2H6a2 2 0 00-2 2v8a2 2 0 002 2h2"/></svg>{{ t('dash.clientKey') }}</button>
        </div>
      </div>
      <!-- Stats -->
      <div class="grid grid-cols-3 sm:grid-cols-6 gap-2 mt-6">
        <div v-for="(val, key) in store.stats" :key="key" class="pn-sayi">
          <div class="pn-sayi__deger" :class="{ 'text-blue-400': key==='in_progress' && val, 'text-amber-400': key==='review' && val, 'text-green-400': key==='done' && val, 'text-gray-500': key==='closed' }">{{ val }}</div>
          <div class="pn-sayi__ad">{{ labels[key] }}</div>
        </div>
      </div>
      <!-- Bu ayın Claw çalışma süresi (docs/IS-SURESI.md) -->
      <div v-if="ayKutusu" data-test="panel-ay-suresi" class="mt-2 rounded-xl bg-gray-900 px-4 py-3 flex items-center justify-between gap-3" :title="SURE_NOTU">
        <span class="text-xs text-gray-400">{{ ayKutusu.baslik }}</span>
        <span class="text-white font-semibold text-sm whitespace-nowrap shrink-0">{{ ayKutusu.deger }}</span>
      </div>
    </div>

    <div class="grid grid-cols-1 lg:grid-cols-3 gap-6">
      <!-- Todos -->
      <div class="lg:col-span-2 space-y-4">
        <div class="flex items-center justify-between flex-wrap gap-2">
          <div class="flex items-center gap-3">
            <h2 class="pn-bolum-baslik">{{ t('proj.tabTasks') }}</h2>
            <!-- Toplu seçim (lib/topluIslem.js): yalnız o an listede görünen görevleri seçer -->
            <label v-if="store.todos.length" class="pn-tumu" data-test="toplu-tumu">
              <input type="checkbox" class="pn-secim" :checked="tumu === 'hepsi'" :indeterminate.prop="tumu === 'kismen'"
                :disabled="topluMesgul" @change="tumunuSec" aria-label="Listedeki bütün görevleri seç">
              <span>Tümünü seç</span>
            </label>
          </div>
          <div class="pn-sekmeler" role="group" aria-label="Duruma göre süz">
            <button v-for="s in [null, 'decision', 'open','in_progress','review','done']" :key="s" type="button" @click="filterStatus(s)"
              class="pn-sekme" :class="{ 'pn-sekme--secili': store.statusFilter === s }">
              {{ s ? statusLabel(s) : 'Tümü' }}
            </button>
          </div>
        </div>

        <div v-for="todo in store.todos" :key="todo.id" @click="selectedTodoId = todo.id"
          class="pn-kart pn-kart--etkilesim p-4 sm:p-5 cursor-pointer" :class="{ 'pn-kart--secili': secili.has(todo.id) }">
          <div class="flex items-start justify-between gap-3">
            <!-- Seçim kutusu: kartı açmaz; Shift ile tıklama aradaki görevleri de seçer -->
            <label class="pn-secim-alan" @click.stop data-test="toplu-secim">
              <input type="checkbox" class="pn-secim" :checked="secili.has(todo.id)" :disabled="topluMesgul"
                @click="secimTikla(todo, $event)" :aria-label="`Görevi seç: ${todo.title}`">
            </label>
            <div class="flex-1 min-w-0">
              <div class="flex items-center gap-2 flex-wrap mb-2">
                <span class="badge" :class="`badge-${todo.status}`">{{ durumEtiketi(todo) }}</span>
                <span class="badge" :class="`badge-${todo.priority}`">{{ priorityLabel(todo.priority) }}</span>
                <span v-if="zamanliMi(todo)" class="badge bg-sky-500/15 text-sky-300" :title="zamanliIpucu(todo.zamanli)">{{ ZAMANLI_ETIKETI }}</span>
                <span v-if="todo.assigned_agent" class="text-xs text-gray-500 font-mono">{{ todo.assigned_agent }}</span>
                <span v-if="todo.portal" class="text-xs text-gray-400">· {{ todo.portal.name }}</span>
                <span v-if="needsApproval(todo)" class="badge bg-amber-500/15 text-amber-300">{{ approvalBadgeLabel }}</span>
                <span v-if="todo.admin_note" class="badge bg-indigo-500/15 text-indigo-300" title="Yönetici talimatı var (müşteri görmez)">Talimat</span>
              </div>
              <h3 class="text-white font-medium leading-snug">{{ todo.title }}</h3>
              <p v-if="todo.description" class="text-gray-500 text-sm mt-1">{{ todo.description?.slice(0, 120) }}</p>
              <!-- Zamanlı iş: turun planlandığı an, gecikme ya da bitiş, görevin sonraki çalışması (lib/zamanli.js) -->
              <div v-if="zamanliMi(todo)" data-test="zamanli-zaman" class="text-[11px] mt-2 flex items-center gap-1.5 flex-wrap">
                <template v-for="(p, i) in zamanliZaman(todo, simdi)" :key="i">
                  <span v-if="i" class="text-gray-700">·</span>
                  <span :class="ZAMAN_TONU[p.ton]">{{ p.metin }}</span>
                </template>
              </div>
              <!-- Zaman çizgisi: açılış → (bittiyse) bitiş + geçen süre -->
              <div class="text-[11px] text-gray-500 mt-3 flex items-center gap-1.5 flex-wrap font-mono">
                <span>{{ formatShortDate(todo.created_at) }}</span>
                <template v-if="todo.completed_at">
                  <span class="text-gray-700">→</span>
                  <span class="text-green-400">{{ formatShortDate(todo.completed_at) }}</span>
                  <span v-if="formatDuration(todo.created_at, todo.completed_at)" class="text-gray-500">
                    · {{ formatDuration(todo.created_at, todo.completed_at) }}
                  </span>
                </template>
                <span v-if="isSuresiEtiketi(todo.work_seconds)" data-test="panel-is-suresi" class="text-gray-400" :title="SURE_NOTU">· {{ isSuresiEtiketi(todo.work_seconds) }}</span>
                <span v-if="tahminEtiketi(todo.estimate)" data-test="panel-tahmin" class="text-indigo-300/80">· {{ tahminEtiketi(todo.estimate) }}</span>
                <span v-if="asimEtiketi(todo.pending_overrun)" data-test="panel-asim" class="text-amber-300">· {{ asimEtiketi(todo.pending_overrun) }}</span>
              </div>
              <!-- Images -->
              <div v-if="todo.images?.length" class="flex flex-wrap gap-2 mt-3" @click.stop>
                <a v-for="src in isGorselAdresleri('/api/admin', todo)" :key="src" :href="src" target="_blank" rel="noopener">
                  <img :src="src" class="w-20 h-20 object-cover rounded-lg border border-white/10 hover:border-white/30 transition-all cursor-zoom-in">
                </a>
              </div>
          </div>
          <!-- Action Buttons (Approve + Status + Delete) -->
          <div class="flex items-center gap-2" @click.stop>
            <button v-if="needsApproval(todo)" @click="approveTodoAction(todo.id)"
              class="pn-dugme pn-dugme--ikincil pn-dugme--kucuk !text-green-400 shrink-0" title="İnsan onayı ver">
              Onayla
            </button>
            <select :value="todo.status" @change="changeStatus(todo.id, $event.target.value)"
              class="pn-girdi !h-[30px] !w-auto !text-xs !px-2 shrink-0" aria-label="Durumu değiştir">
              <option v-for="s in ['open','in_progress','review','done','closed','decision']" :key="s" :value="s">{{ statusLabel(s) }}</option>
            </select>
            <button type="button" @click="deleteTodo(todo.id)" class="pn-dugme pn-dugme--hayalet pn-dugme--ikon hover:!text-red-400" title="Görevi sil" aria-label="Görevi sil"><svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.6" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M4 7h16M10 11v6M14 11v6M5 7l1 12a2 2 0 002 2h8a2 2 0 002-2l1-12M9 7V4h6v3"/></svg></button>
          </div>
        </div>
        <!-- Comments -->
          <div v-if="todo.comments?.length" class="mt-3 pt-3 border-t border-white/5 space-y-1">
            <div v-for="c in todo.comments.slice(0,3)" :key="c.id" class="text-xs text-gray-500">
              <span class="text-gray-400 font-medium">{{ c.author }}</span> · {{ c.body?.slice(0, 80) }}
            </div>
          </div>
        </div>

        <div v-if="!store.todos.length" class="pn-kart pn-bos">Bu süzgeçte görev yok.</div>

        <!-- Toplu işlem çubuğu: seçim varken ya da son işlemin sonucu dururken altta yapışık durur -->
        <div v-if="seciliSayi || topluSonuc || topluMesgul" class="pn-toplu" role="region" aria-label="Toplu işlem" data-test="toplu-cubuk">
          <template v-if="seciliSayi">
            <div class="flex items-center gap-1">
              <span class="pn-toplu__sayi" data-test="toplu-sayi">{{ seciliSayi }} görev seçili</span>
              <button type="button" class="pn-dugme pn-dugme--hayalet pn-dugme--kucuk" :disabled="topluMesgul" @click="secimiTemizle">Seçimi kaldır</button>
            </div>
            <div class="flex items-center gap-2 flex-wrap">
              <button type="button" class="pn-dugme pn-dugme--ikincil pn-dugme--kucuk !text-green-400" data-test="toplu-onayla"
                :disabled="topluMesgul || !onaySayisi" @click="topluOnayla"
                :title="onaySayisi ? 'Seçili görevlerden onay bekleyenleri onayla' : 'Seçili görevlerde onay bekleyen yok'">
                Onayla<span v-if="onaySayisi"> ({{ onaySayisi }})</span>
              </button>
              <select class="pn-girdi !h-[30px] !w-auto !text-xs !px-2" data-test="toplu-durum" :disabled="topluMesgul"
                @change="topluDurum($event)" aria-label="Seçili görevlerin durumunu değiştir">
                <option value="" selected>Durumu değiştir…</option>
                <option v-for="s in TOPLU_DURUMLAR" :key="s" :value="s">{{ statusLabel(s) }}</option>
              </select>
              <button type="button" class="pn-dugme pn-dugme--tehlike pn-dugme--kucuk" data-test="toplu-sil" :disabled="topluMesgul" @click="topluSil">Sil</button>
            </div>
          </template>
          <span v-if="topluIlerleme" class="pn-toplu__not" role="status">İşleniyor… {{ topluIlerleme }}</span>
          <span v-else-if="topluSonuc" class="pn-toplu__not" :class="{ 'pn-toplu__not--hata': topluHata }" role="status" data-test="toplu-sonuc">
            {{ topluSonuc }}
            <button type="button" class="pn-dugme pn-dugme--hayalet pn-dugme--ikon !w-6 !h-6 ml-1" aria-label="Sonucu kapat" @click="sonucuKapat">✕</button>
          </span>
        </div>
      </div>

      <!-- Portals Sidebar -->
      <div class="space-y-4">
        <h2 class="pn-bolum-baslik">Müşteri portalları</h2>

        <!-- Token'sız "Ana Portal" 23.09.2026'da kapatıldı: her müşteri yalnız kendi
             kişisel bağlantısıyla girer; projenin tüm işleri yalnız bu panelde görünür. -->
        <p class="text-xs text-gray-500">Her müşteriye kendi portal bağlantısını verin. Müşteri yalnız kendi taleplerini görür; projenin tüm işleri yalnız bu panelde görünür.</p>

        <!-- Child Portals -->
        <div v-for="p in store.currentProject.portals" :key="p.id" class="pn-kart p-4">
          <div class="flex items-center justify-between mb-2 gap-2">
            <div class="flex-1 flex items-center gap-2">
              <span v-if="editingPortal !== p.id" class="text-sm font-medium text-white flex items-center gap-1">
                {{ p.name }}
                <button @click="startEditPortal(p)" class="text-gray-500 hover:text-white" title="Düzenle"><svg class="w-3.5 h-3.5" fill="none" stroke="currentColor" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M15.232 5.232l3.536 3.536m-2.036-5.036a2.5 2.5 0 113.536 3.536L6.5 21.036H3v-3.572L16.732 3.732z"/></svg></button>
              </span>
              <input v-else v-model="editPortalName" @keyup.enter="savePortalName(p)" @blur="savePortalName(p)" type="text" class="bg-gray-950 border border-gray-700 rounded px-2 py-1 text-xs text-white w-full focus:outline-none focus:border-indigo-500" autofocus>
            </div>
            <button type="button" @click="removePortal(p.id)" class="pn-dugme pn-dugme--hayalet pn-dugme--ikon hover:!text-red-400 shrink-0" title="Portalı sil" aria-label="Portalı sil"><svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.6" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M4 7h16M10 11v6M14 11v6M5 7l1 12a2 2 0 002 2h8a2 2 0 002-2l1-12M9 7V4h6v3"/></svg></button>
          </div>
          <router-link :to="`/portal/${store.currentProject.client_key}/p/${p.token}`" target="_blank" class="text-xs text-indigo-400 hover:text-indigo-300 mb-1 flex items-center gap-1">
             /portal/…/p/{{ p.token?.slice(0, 12) }}…
             <svg class="w-3 h-3" fill="none" stroke="currentColor" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M10 6H6a2 2 0 00-2 2v10a2 2 0 002 2h10a2 2 0 002-2v-4M14 4h6m0 0v6m0-6L10 14"/></svg>
          </router-link>
          <div class="flex items-center justify-between gap-2 mt-1 text-[11px]" data-test="portal-telegram-status">
            <span :class="p.telegram_linked ? 'text-green-400' : 'text-gray-500'">
              Telegram: {{ p.telegram_linked ? 'bağlı' : 'bağlı değil (müşteri portaldan bağlar)' }}
            </span>
            <button v-if="p.telegram_linked" @click="unlinkPortalTelegram(p.id)" class="text-gray-500 hover:text-red-300 cursor-pointer">kaldır</button>
          </div>
          <!-- Portal bazında insan onayı (26.09.2026): proje "insan onayı" modundaysa
               zaten her şey panelden onaylanır, kutu gösterilmez. -->
          <label v-if="approvalMode !== 'human'" class="flex items-start gap-2 mt-2 text-[11px] text-gray-400 cursor-pointer" data-test="portal-human-approval">
            <input type="checkbox" :checked="!!p.human_approval" @change="togglePortalHumanApproval(p, $event)" class="mt-0.5 accent-indigo-500 cursor-pointer">
            <span>Yalnız ben onaylarım — bu portalın talepleri AI onay ajanına gitmez, panelde onay bekler.</span>
          </label>
          <!-- Otomatik onay (15.11.2026): portalın kendi anahtarıyla gelen talep onaylı doğar, runner hemen alır. Sitenin kendi
               sunucusundan açtığı işler için. Yapay zekâ anahtarıyla açılan portalda (anahtarı ajan bilir) sunucu reddeder; kutu gösterilmez. -->
          <label v-if="approvalMode !== 'human' && p.created_via !== 'mcp'" class="flex items-start gap-2 mt-1 text-[11px] text-gray-400 cursor-pointer" data-test="portal-auto-approve">
            <input type="checkbox" :checked="!!p.auto_approve" @change="togglePortalAutoApprove(p, $event)" class="mt-0.5 accent-indigo-500 cursor-pointer">
            <span>Otomatik onay — bu portaldan gelen her talep onay beklemeden runner'a gider. Yalnız güvendiğiniz kaynakta açın.</span>
          </label>
          <!-- Paket portalı (docs/IS-SURESI.md bölüm 6): her talep önce salt-okur süre tahmini alır, müşteri kabul edince başlar -->
          <label class="flex items-start gap-2 mt-1 text-[11px] text-gray-400 cursor-pointer" data-test="portal-estimate-required">
            <input type="checkbox" :checked="!!p.estimate_required" @change="togglePortalEstimate(p, $event)" class="mt-0.5 accent-indigo-500 cursor-pointer">
            <span>Paket portalı — her talep önce süre tahmini alır; müşteri kabul edince iş başlar (runner 1.3.10 gerekir).</span>
          </label>
          <div class="flex items-center gap-1 mt-1">
            <span class="text-[11px] text-gray-500">Bağlantı anahtarı</span>
            <button @click="copyText(p.token)" class="text-gray-500 hover:text-white" title="Portal anahtarını kopyala" aria-label="Portal anahtarını kopyala"><svg class="w-3 h-3" fill="none" stroke="currentColor" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M8 16H6a2 2 0 01-2-2V6a2 2 0 012-2h8a2 2 0 012 2v2m-6 12h8a2 2 0 002-2v-8a2 2 0 00-2-2h-8a2 2 0 00-2 2v8a2 2 0 002 2z"/></svg></button>
          </div>
        </div>

        <!-- Add Portal Form -->
        <div class="pn-kart p-4 space-y-3">
          <h3 class="text-sm font-medium text-white">Yeni portal</h3>
          <input v-model="newPortalName" type="text" placeholder="Müşteri ya da kişi adı" aria-label="Portal adı"
            class="pn-girdi"
            @keyup.enter="addPortal">
          <button @click="addPortal" :disabled="!newPortalName.trim()"
            class="pn-dugme pn-dugme--ikincil pn-dugme--tam">
            Portal oluştur
          </button>
        </div>

        <!-- Telegram Bot — platform botunun ayarı: yalnız yönetici -->
        <div v-if="authStore.isAdmin" class="pn-kart p-4 space-y-3">
          <div class="flex items-center justify-between">
            <h3 class="text-sm font-medium text-white">Telegram botu</h3>
            <span v-if="telegram.is_configured" class="badge badge-done">Aktif</span>
            <span v-else class="badge badge-open">Pasif</span>
          </div>

          <!-- Bot Token -->
          <div v-if="!telegramEditing">
            <div v-if="telegram.is_configured" class="text-xs text-gray-500">
              Token: <code class="bg-gray-800 px-1 rounded">{{ telegram.bot_token }}</code>
              <button @click="telegramEditing = true" class="text-indigo-400 hover:text-indigo-300 ml-1">Değiştir</button>
            </div>
            <div v-else>
              <button @click="telegramEditing = true" class="text-xs text-indigo-400 hover:text-indigo-300">Bot Token Ayarla →</button>
            </div>
          </div>
          <div v-else class="space-y-2">
            <input v-model="telegramToken" type="text" placeholder="Bot token (@BotFather'dan alın)"
              class="bg-gray-950 border border-gray-700 rounded-lg px-3 py-2 text-white text-xs w-full focus:border-indigo-500 focus:outline-none">
            <input v-model="telegramUsername" type="text" placeholder="Bot username (e.g. MyClawBot)"
              class="bg-gray-950 border border-gray-700 rounded-lg px-3 py-2 text-white text-xs w-full focus:border-indigo-500 focus:outline-none">
            <div class="flex gap-2">
              <button @click="saveTelegram" :disabled="!telegramToken.trim() || telegramSaving"
                class="pn-dugme pn-dugme--ana pn-dugme--kucuk flex-1">
                {{ telegramSaving ? 'Kaydediliyor...' : 'Kaydet & Webhook Ayarla' }}
              </button>
              <button @click="telegramEditing = false" class="pn-dugme pn-dugme--hayalet pn-dugme--kucuk">Vazgeç</button>
            </div>
          </div>

          <!-- Webhook URL -->
          <div v-if="telegram.is_configured" class="text-[10px] text-gray-600 break-all">
            Webhook: {{ telegram.webhook_url }}
          </div>

          <!-- Bot Test -->
          <button v-if="telegram.is_configured" @click="testTelegram"
            class="pn-dugme pn-dugme--ikincil pn-dugme--kucuk pn-dugme--tam">
            Bağlantıyı dene
          </button>
          <div v-if="telegramBot" class="text-xs text-green-400">
            @{{ telegramBot.username }} — {{ telegramBot.first_name }}
          </div>

        </div>

        <!-- Runner: iş alımı anahtarı (docs/IS-KIRASI.md § 3.7) -->
        <div class="pn-kart p-4 space-y-3">
          <div class="flex items-center justify-between gap-2">
            <h3 class="text-sm font-medium text-white">Runner</h3>
            <button type="button" @click="toggleOrchestrator" :title="isAlimi.title" class="pn-rozet cursor-pointer"
              :class="isAlimi.tone === 'green' ? 'pn-rozet--vurgu' : 'pn-rozet--uyari'">
              <span class="w-1.5 h-1.5 rounded-full bg-current" aria-hidden="true"></span>{{ isAlimi.button }}
            </button>
          </div>
          <p class="text-xs leading-relaxed" :class="isAlimi.tone === 'green' ? 'text-gray-400' : 'text-amber-300/90'">{{ isAlimi.help }}</p>
          <p class="text-xs text-gray-500">{{ RUNNER_NOTU }}</p>

          <div class="space-y-2">
            <label for="pencere-adi" class="pn-etiket !text-xs">Antigravity pencere adı</label>
            <input id="pencere-adi" :value="store.currentProject.window_name" @change="saveWindowName($event.target.value)" type="text"
              :placeholder="store.currentProject.name"
              class="pn-girdi !text-xs">
          </div>

          <button @click="openAIProjectModal" :disabled="creatingAITodo"
            class="pn-dugme pn-dugme--ana pn-dugme--tam">
            <span v-if="creatingAITodo">Hazırlanıyor…</span>
            <template v-else>
              <svg class="w-4 h-4" fill="none" stroke="currentColor" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M19 11H5m14 0a2 2 0 012 2v6a2 2 0 01-2 2H5a2 2 0 01-2-2v-6a2 2 0 012-2m14 0V9a2 2 0 00-2-2M5 11V9a2 2 0 002-2m0 0V5a2 2 0 012-2h6a2 2 0 012 2v2M7 7h10"/></svg>
              Proje dosyalarını oluştur (AI)
            </template>
          </button>

          <button @click="copyOrchestratorConfig"
            class="pn-dugme pn-dugme--ikincil pn-dugme--kucuk pn-dugme--tam">
            JSON ayarını kopyala
          </button>
          <div v-if="configCopied" class="text-xs text-green-400">Kopyalandı.</div>
        </div>

        <!-- Onay Modu -->
        <div class="pn-kart p-4 space-y-3">
          <h3 class="text-sm font-medium text-white">Onay modu</h3>
          <p class="text-[11px] text-gray-500">Görevlerin developer/deployer'a gitmeden önce nasıl onaylanacağını belirler.</p>
          <select :value="approvalMode" @change="setApprovalMode($event.target.value)" aria-label="Onay modu"
            class="pn-girdi !text-xs cursor-pointer">
            <option value="auto">Otomatik — onay yok (tam otonom)</option>
            <option value="ai">Yapay zekâ onayı — approver ajanı onaylar</option>
            <option value="human">İnsan onayı — yalnız panelden onaylanır</option>
          </select>
          <div class="text-[11px] text-gray-500">
            <span v-if="approvalMode==='auto'">Tüm görevler otomatik onaylı; pipeline baştan sona otonom akar.</span>
            <span v-else-if="approvalMode==='ai'">Görevler designer→reviewer→approver akışından geçer; approver ajanı onaylar.</span>
            <span v-else>Görevler "⏳ Onay bekliyor" kalır; bir insan <b>Onayla</b> demeden developer/deployer çalışmaz. Portal'dan gelen istekler her durumda onay bekler.</span>
          </div>
          <div v-if="approvalSaved" class="text-xs text-green-400">Kaydedildi.</div>
        </div>

        <!-- İş alma (iş kirası) — docs/IS-KIRASI.md -->
        <div v-if="store.leases?.enabled" class="pn-kart p-4 space-y-3" data-test="lease-settings">
          <h3 class="text-sm font-medium text-white">İş alma</h3>
          <p class="text-[11px] text-gray-500">Bu projeye bakan runner'lar işi sunucudan kilitli alır; bir işi aynı anda yalnız bir runner yapar.</p>
          <label class="flex items-center justify-between gap-2 text-xs text-gray-300">
            Aynı anda en çok iş
            <input type="number" min="1" :max="store.leases.max_parallel_limit" :value="store.currentProject.max_parallel ?? 1"
              @change="saveLeaseSetting({ max_parallel: clampParallel($event.target.value) })"
              class="pn-girdi !h-8 !w-16 text-right">
          </label>
          <p class="text-[11px] text-gray-500">1'den büyükse işler farklı bilgisayarlarda aynı anda yürür; aynı depoda çakışmayı önlemek proje ayarınızın (dal, istem) işidir.</p>
          <label class="flex items-start gap-2 text-xs text-gray-300 cursor-pointer">
            <input type="checkbox" :checked="store.currentProject.lease_mode === 'strict'" @change="saveLeaseSetting({ lease_mode: $event.target.checked ? 'strict' : 'off' })" class="mt-0.5 accent-indigo-500 cursor-pointer">
            <span>Katı mod: iş yalnız yeni runner'larla (1.3.0+) alınır; eski runner bu projede çalışmaz.</span>
          </label>
          <div class="text-[11px] text-gray-400">
            <div>Son 24 saatte görülen runner: <b class="text-white">{{ store.leases.runners.length }}</b></div>
            <ul v-if="store.leases.runners.length" class="mt-1 space-y-0.5">
              <li v-for="r in store.leases.runners" :key="r.id" class="font-mono text-gray-500">{{ r.id }} · {{ r.engine || '?' }} {{ r.version || '' }} · {{ new Date(r.last_seen_at).toLocaleTimeString('tr-TR', { hour: '2-digit', minute: '2-digit' }) }}</li>
            </ul>
            <div v-if="store.leases.active.length" class="mt-1">Şu an yürüyen: <span v-for="a in store.leases.active" :key="a.todo_id" class="font-mono">#{{ a.todo_id }} ({{ a.runner }}) </span></div>
          </div>
          <div v-if="leaseSaved" class="text-xs text-green-400">Kaydedildi.</div>
        </div>
      </div>
    </div>
  </div>
  
  <div v-else-if="store.loadingProject" class="pn-bos">Yükleniyor…</div>

  <!-- AI Project Setup Modal -->
  <div v-if="showAIModal" class="pn-perde" @click="showAIModal = false">
    <div class="pn-pencere !max-w-2xl" role="dialog" aria-modal="true" aria-labelledby="ai-kurucu-baslik" @click.stop>
      <div class="flex items-center justify-between mb-6">
        <h3 id="ai-kurucu-baslik" class="pn-bolum-baslik text-lg">Yapay zekâ ile proje kurulumu</h3>
        <button type="button" @click="showAIModal = false" class="pn-dugme pn-dugme--hayalet pn-dugme--ikon" aria-label="Kapat">✕</button>
      </div>
      
      <div class="space-y-4">
        <div>
          <label class="pn-etiket">Kurulacak dizin</label>
          <input v-model="aiForm.directory" type="text" placeholder="/home/acr/Documents/yeni-projem"
            class="pn-girdi">
          <p class="text-[10px] text-gray-500 mt-1">Belirtilmezse varsayılan dizine veya sizin yönlendirdiğiniz bir klasöre kurulur.</p>
        </div>

        <div>
          <label class="pn-etiket">Kullanılacak araçlar</label>
          <input v-model="aiForm.tools" type="text" placeholder="Laravel 11, Vue 3, Tailwind, MySQL..."
            class="pn-girdi">
        </div>

        <div>
          <label class="pn-etiket">Proje hedefleri ve ayrıntıları</label>
          <textarea v-model="aiForm.goals" rows="6" placeholder="Bu proje ne yapacak? Temel özellikleri maddeler halinde açıklayın..."
            class="pn-girdi resize-none"></textarea>
        </div>
      </div>

      <div class="flex justify-end gap-3 mt-6 pt-4 border-t border-white/10">
        <button type="button" @click="showAIModal = false" class="pn-dugme pn-dugme--hayalet">
          Vazgeç
        </button>
        <button @click="submitAITodo" :disabled="creatingAITodo || !aiForm.goals.trim()" 
          class="pn-dugme pn-dugme--ana">
          {{ creatingAITodo ? 'Gönderiliyor…' : 'Talebi oluştur ve başlat' }}
        </button>
      </div>
    </div>
  </div>

  <!-- Görev Detay Modal -->
  <div v-if="selectedTodo" class="pn-perde" @click="selectedTodoId = null">
    <div class="pn-pencere !max-w-2xl max-h-[85vh] overflow-y-auto" role="dialog" aria-modal="true" :aria-label="selectedTodo.title" @click.stop>
      <div class="flex items-start justify-between gap-4 mb-4">
        <div class="flex items-center gap-2 flex-wrap">
          <span class="badge" :class="`badge-${selectedTodo.status}`">{{ durumEtiketi(selectedTodo) }}</span>
          <span class="badge" :class="`badge-${selectedTodo.priority}`">{{ priorityLabel(selectedTodo.priority) }}</span>
          <span v-if="zamanliMi(selectedTodo)" class="badge bg-sky-500/15 text-sky-300" :title="zamanliIpucu(selectedTodo.zamanli)">{{ ZAMANLI_ETIKETI }}</span>
          <span v-if="selectedTodo.assigned_agent" class="text-xs text-gray-500 font-mono">{{ selectedTodo.assigned_agent }}</span>
          <span v-if="selectedTodo.portal" class="text-xs text-gray-400">· {{ selectedTodo.portal.name }}</span>
          <span v-if="needsApproval(selectedTodo)" class="badge bg-amber-500/15 text-amber-300">{{ approvalBadgeLabel }}</span>
          <span v-if="selectedTodo.admin_note" class="badge bg-indigo-500/15 text-indigo-300" title="Yönetici talimatı var (müşteri görmez)">Talimat</span>
        </div>
        <button type="button" @click="selectedTodoId = null" class="pn-dugme pn-dugme--hayalet pn-dugme--ikon shrink-0" aria-label="Kapat">✕</button>
      </div>

      <h3 class="text-white font-semibold text-lg break-words">{{ selectedTodo.title }}</h3>
      <div v-if="zamanliMi(selectedTodo)" data-test="zamanli-zaman-ayrinti" class="text-xs mt-1 flex items-center gap-1.5 flex-wrap">
        <template v-for="(p, i) in zamanliZaman(selectedTodo, simdi)" :key="i">
          <span v-if="i" class="text-gray-700">·</span>
          <span :class="ZAMAN_TONU[p.ton]">{{ p.metin }}</span>
        </template>
      </div>
      <div v-if="selectedTodo.created_at" class="text-xs text-gray-600 mt-1">Oluşturulma: {{ formatDate(selectedTodo.created_at) }}</div>
      <div v-if="selectedTodo.completed_at" class="text-xs text-emerald-400/80 mt-0.5">
        Bitiş: {{ formatDate(selectedTodo.completed_at) }}
        <span v-if="formatDuration(selectedTodo.created_at, selectedTodo.completed_at)" class="text-gray-600">
          · {{ formatDuration(selectedTodo.created_at, selectedTodo.completed_at) }} sürdü
        </span>
      </div>

      <p v-if="selectedTodo.description" class="text-gray-400 text-sm mt-3 whitespace-pre-line break-words">{{ selectedTodo.description }}</p>

      <div v-if="selectedTodo.images?.length" class="mt-4">
        <div class="text-xs text-gray-500 font-medium mb-2">Görseller</div>
        <div class="grid grid-cols-3 sm:grid-cols-4 gap-2">
          <a v-for="src in isGorselAdresleri('/api/admin', selectedTodo)" :key="src" :href="src" target="_blank" rel="noopener">
            <img :src="src" class="w-full h-28 object-cover rounded-lg border border-white/10 hover:border-white/30 transition-all cursor-zoom-in">
          </a>
        </div>
      </div>

      <!-- Süre tahmini ve aşım (paket portalı; docs/IS-SURESI.md bölüm 6) -->
      <div v-if="selectedTodo.portal?.estimate_required || selectedTodo.estimate" data-test="panel-tahmin-kutusu"
        class="mt-4 rounded-xl border border-white/10 bg-gray-900 p-4 space-y-3">
        <div class="text-white text-sm font-semibold">Süre tahmini</div>
        <p class="text-indigo-100/90 text-sm">{{ tahminEtiketi(selectedTodo.estimate) || 'Henüz tahmin yok — runner tahmin turunda üretir ya da aşağıdan siz yazarsınız.' }}</p>
        <p v-if="selectedTodo.estimate?.summary" class="text-indigo-100/70 text-xs whitespace-pre-line break-words">{{ selectedTodo.estimate.summary }}</p>
        <p class="text-xs text-gray-400">Ölçülen: {{ sureMetni(selectedTodo.work_seconds) || '—' }} · Pakete yazılan: {{ sureMetni(selectedTodo.billable_seconds) || '—' }}</p>
        <div v-if="asimEtiketi(selectedTodo.pending_overrun)" class="flex items-center gap-2 flex-wrap">
          <span class="text-amber-300 text-xs font-medium">{{ asimEtiketi(selectedTodo.pending_overrun) }}</span>
          <button type="button" @click="decideOverrun('billed')" :disabled="overrunBusy" class="pn-dugme pn-dugme--ikincil pn-dugme--kucuk !text-green-400">Müşteriye yazılsın</button>
          <button type="button" @click="decideOverrun('absorbed')" :disabled="overrunBusy" class="pn-dugme pn-dugme--ikincil pn-dugme--kucuk">ACR üstlensin</button>
        </div>
        <form v-if="selectedTodo.portal?.estimate_required && !['done','closed'].includes(selectedTodo.status)" @submit.prevent="sendOwnerEstimate" class="space-y-2">
          <div class="flex items-center gap-2">
            <input v-model.number="estimateMinutes" type="number" min="5" max="2400" placeholder="Dakika"
              class="pn-girdi !w-28 !h-9" aria-label="Tahmin (dakika)">
            <span class="text-xs text-gray-400">dakika · müşteriye yeni soru gider, eski düğmeler geçersiz olur</span>
          </div>
          <textarea v-model="estimatePlan" rows="2" placeholder="Müşteriye görünen kısa plan"
            class="pn-girdi resize-none" aria-label="Müşteriye görünen plan"></textarea>
          <div class="flex items-center gap-2">
            <button type="submit" :disabled="estimateBusy || !estimateMinutes || !estimatePlan.trim()"
              class="pn-dugme pn-dugme--ana pn-dugme--kucuk">
              {{ selectedTodo.estimate ? 'Tahmini düzelt' : 'Tahmini yaz' }}
            </button>
            <span v-if="estimateMessage" class="text-xs" :class="estimateError ? 'text-red-400' : 'text-emerald-300'">{{ estimateMessage }}</span>
          </div>
        </form>
      </div>

      <!-- Karar — ajan bir karar noktasına geldi, iş kullanıcıda bekliyor -->
      <div v-if="selectedTodo.decision_question"
        class="mt-4 rounded-xl border border-amber-500/40 bg-amber-500/10 p-4 space-y-3">
        <div class="text-amber-200 text-sm font-semibold flex items-center gap-2">
          {{ kararCevaplandi(selectedTodo) ? KARAR_VERILDI_NOTU : (selectedTodo.status === 'decision' ? 'Karar bekleniyor' : 'Karar geçmişi') }}
        </div>
        <p class="text-amber-100/90 text-sm whitespace-pre-line break-words">{{ selectedTodo.decision_question }}</p>
        <!-- Sorunun görselleri (sahne/set onayı); tıklayınca tam boy -->
        <div v-if="gorselAdresleri('/api/admin', selectedTodo).length" data-test="karar-gorselleri" class="grid grid-cols-3 sm:grid-cols-4 gap-2">
          <a v-for="(src, i) in gorselAdresleri('/api/admin', selectedTodo)" :key="src" :href="src" target="_blank" rel="noopener">
            <img :src="src" :alt="`Karar görseli ${i + 1}`" loading="lazy"
              class="w-full aspect-[9/16] object-cover rounded-lg border border-amber-500/30 hover:border-amber-300 transition-all cursor-zoom-in">
          </a>
        </div>
        <div v-if="sahipKarari(selectedTodo) && selectedTodo.portal_id" class="text-xs text-amber-200/80">Bu kararı proje sahibi olarak siz verirsiniz; portal cevaplayamaz.</div>

        <div v-if="selectedTodo.decision_answer" class="rounded-lg bg-emerald-500/10 border border-emerald-500/30 p-3">
          <div class="text-emerald-300 text-sm font-medium">Karar verildi — ajan kaldığı yerden devam edecek</div>
          <div class="text-emerald-100/70 text-xs mt-1 whitespace-pre-line break-words">{{ selectedTodo.decision_answer }}</div>
        </div>

        <template v-else-if="selectedTodo.status === 'decision'">
          <div v-if="selectedTodo.decision_options?.length" class="flex flex-wrap gap-2">
            <button v-for="(opt, i) in selectedTodo.decision_options" :key="i" type="button"
              @click="sendAdminDecision(selectedTodo, opt)" :disabled="decisionSending"
              class="px-3 py-1.5 rounded-lg text-xs font-medium bg-amber-500/20 hover:bg-amber-500/30 text-amber-100 border border-amber-500/50 transition-colors disabled:opacity-40 cursor-pointer">
              {{ opt }}
            </button>
          </div>

          <textarea v-model="decisionAnswer" rows="2" placeholder="Kararınızı yazın…"
            class="pn-girdi resize-none" aria-label="Kararınız"></textarea>

          <div class="flex items-center gap-2 flex-wrap">
            <button type="button" @click="sendAdminDecision(selectedTodo, decisionAnswer)"
              :disabled="!decisionAnswer.trim() || decisionSending"
              class="pn-dugme pn-dugme--ana">
              {{ decisionSending ? 'Gönderiliyor…' : 'Kararı gönder' }}
            </button>
            <span v-if="decisionError" class="text-xs text-red-400">{{ decisionError }}</span>
          </div>
        </template>
      </div>

      <div class="mt-5 pt-4 border-t border-white/10">
        <div class="text-xs text-gray-500 font-medium mb-3">Yorumlar ({{ selectedTodo.comments?.length || 0 }})</div>
        <div v-if="selectedTodo.comments?.length" class="space-y-3">
          <div v-for="c in selectedTodo.comments" :key="c.id" class="bg-gray-950/60 rounded-lg p-3 border border-white/5">
            <div class="flex items-center gap-2 flex-wrap mb-1">
              <span class="text-xs font-semibold text-gray-200">{{ c.author }}</span>
              <span class="text-[10px] text-gray-600">{{ formatDate(c.created_at) }}</span>
            </div>
            <p class="text-sm text-gray-400 whitespace-pre-line break-words">{{ c.body }}</p>
          </div>
        </div>
        <div v-else class="text-sm text-gray-600">Henüz yorum yok</div>
      </div>

      <!-- Yönetici talimatı — İÇ not. Ajan bunu müşteri açıklamasının ÜSTÜNDE tutar;
           istek iptal edilmez, yönlendirilir. Müşteri portalında GÖRÜNMEZ. -->
      <div class="mt-5 pt-4 border-t border-white/10 space-y-2">
        <div class="flex items-center justify-between gap-2 flex-wrap">
          <span class="text-xs text-gray-500 font-medium">{{ t('proj.adminNoteLabel') }} — {{ t('proj.adminNoteHint') }}</span>
          <span v-if="selectedTodo.admin_note_at" class="text-[10px] text-gray-600">Güncellendi: {{ formatDate(selectedTodo.admin_note_at) }}</span>
        </div>
        <textarea v-model="adminNote" rows="3"
          placeholder="Ajana talimat: müşteri isteğini iptal etmez, yönlendirir. Örn: bu işi X modülünde yap, Y dosyasına dokunma."
          class="pn-girdi resize-none" aria-label="Yönetici talimatı"></textarea>
        <div class="flex items-center gap-2 flex-wrap">
          <button type="button" @click="saveAdminNote(selectedTodo)" :disabled="adminNoteSaving || !adminNoteDirty"
            class="pn-dugme pn-dugme--ikincil pn-dugme--kucuk">
            {{ adminNoteSaving ? 'Kaydediliyor…' : 'Notu kaydet' }}
          </button>
          <span v-if="needsApproval(selectedTodo)" class="text-[11px] text-gray-600">"Onayla" dediğinizde bu not da kaydedilir.</span>
          <span v-if="adminNoteError" class="text-xs text-red-400">{{ adminNoteError }}</span>
          <span v-else-if="adminNoteSaved" class="text-xs text-emerald-400">Kaydedildi.</span>
        </div>
      </div>

      <div class="flex items-center gap-2 flex-wrap mt-6 pt-4 border-t border-white/10">
        <button v-if="needsApproval(selectedTodo)" @click="approveTodoAction(selectedTodo.id, true)"
          class="pn-dugme pn-dugme--ikincil pn-dugme--kucuk !text-green-400 shrink-0" title="İnsan onayı ver">
          Onayla
        </button>
        <select :value="selectedTodo.status" @change="changeStatus(selectedTodo.id, $event.target.value)"
          class="pn-girdi !h-[30px] !w-auto !text-xs !px-2 shrink-0" aria-label="Durumu değiştir">
          <option v-for="s in ['open','in_progress','review','done','closed','decision']" :key="s" :value="s">{{ statusLabel(s) }}</option>
        </select>
        <button type="button" @click="deleteTodo(selectedTodo.id)" class="pn-dugme pn-dugme--hayalet pn-dugme--ikon hover:!text-red-400" title="Görevi sil" aria-label="Görevi sil"><svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.6" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M4 7h16M10 11v6M14 11v6M5 7l1 12a2 2 0 002 2h8a2 2 0 002-2l1-12M9 7V4h6v3"/></svg></button>
      </div>
    </div>
  </div>
  </div>
</template>

<script setup>
import { ref, computed, onMounted, onUnmounted, watch } from 'vue'
import { useProjectStore } from '../stores/projectStore'
import { useAuthStore } from '../stores/authStore'
import { useI18n } from '../lib/i18n.js'
import axios from 'axios'

const { t } = useI18n()
import { isAlimiEtiketi, durdurmaSorusu, RUNNER_NOTU } from '../lib/isAlimi.js'
import { ZAMANLI_ETIKETI, zamanliMi, zamanliIpucu, zamanliZaman, ZAMAN_TONU } from '../lib/zamanli.js'
import { isSuresiEtiketi, ayToplami, tahminEtiketi, asimEtiketi, sureMetni, SURE_NOTU } from '../lib/workTime.js'
import { sahipKarari, gorselAdresleri, isGorselAdresleri } from '../lib/kararGorsel.js'
import { durumAdi, durumEtiketi, kararCevaplandi, KARAR_VERILDI_NOTU } from '../lib/todoDurum.js'
import {
    onayBekliyor, TOPLU_DURUMLAR, gorunenSecili, tumuDurumu, tumunuDegistir, secimiDegistir, secimiBuda,
    onayAdaylari, durumAdaylari, topluKos, sonucMetni, onaySorusu,
} from '../lib/topluIslem.js'

const props = defineProps({ id: [String, Number] })
const store = useProjectStore()
const authStore = useAuthStore()
const newPortalName = ref('')
const editingPortal = ref(null)
const editPortalName = ref('')

const editingProjectName = ref(false)
const editProjectName = ref('')

// Telegram state
const telegram = ref({ is_configured: false, bot_token: null, bot_username: null, webhook_url: '' })
const telegramEditing = ref(false)
const telegramToken = ref('')
const telegramUsername = ref('')
const telegramSaving = ref(false)
const telegramBot = ref(null)

const startEditPortal = (p) => {
    editingPortal.value = p.id
    editPortalName.value = p.name
}
const savePortalName = async (p) => {
    if(!editPortalName.value.trim() || editPortalName.value.trim() === p.name) {
        editingPortal.value = null
        return
    }
    await store.updatePortalName(p.id, editPortalName.value.trim())
    editingPortal.value = null
}

const startEditProjectName = () => {
    editingProjectName.value = true
    editProjectName.value = store.currentProject.name
}

const saveProjectName = async () => {
    const newName = editProjectName.value.trim()
    if(!newName || newName === store.currentProject.name) {
        editingProjectName.value = false
        return
    }
    try {
        const r = await fetch(`/api/admin/projects/${props.id}`, {
            method: 'PUT', credentials: 'include',
            headers: { 'Content-Type': 'application/json', 'X-XSRF-TOKEN': decodeURIComponent(document.cookie.match(/XSRF-TOKEN=([^;]+)/)?.[1] || '') },
            body: JSON.stringify({ name: newName })
        })
        if (r.ok) {
            store.currentProject.name = newName
        }
    } catch(e) {}
    editingProjectName.value = false
}

const copyText = (text, e) => {
  if (e) {
    e.preventDefault()
    e.stopPropagation()
  }
  navigator.clipboard.writeText(text)
}

const labels = { total: 'Toplam', open: 'Açık', in_progress: 'Devam', review: 'İnceleme', done: 'Tamamlandı', closed: 'Kapatıldı' }

const statusLabel = durumAdi
const priorityLabel = (p) => ({ low: 'Düşük', medium: 'Orta', high: 'Yüksek', critical: 'Kritik' }[p] || p)

const load = () => { if (props.id) store.fetchProject(props.id, store.statusFilter) }
onMounted(() => { load(); if (authStore.isAdmin) loadTelegram() })

// Zamanlı işin gecikmesi sayfa açık kaldıkça ilerlesin: "şimdi" dakikada bir yenilenir.
const simdi = ref(new Date())
const simdiSaati = setInterval(() => { simdi.value = new Date() }, 60000)
onUnmounted(() => clearInterval(simdiSaati))
watch(() => props.id, (newId) => { if (newId) { load(); loadTelegram() } })

const filterStatus = (s) => store.fetchProject(props.id, s)
const changeStatus = (todoId, status) => store.updateTodoStatus(todoId, status)

// Toplu seçim ve işlem (lib/topluIslem.js). Her görev için var olan tek görev ucu çağrılır; bitince liste ve
// sayılar sayfa yeniden yüklenmeden tazelenir. Hata veren görevler seçili kalır, tekrar denenebilir.
const secili = ref(new Set())
const sonTiklanan = ref(null)
const topluMesgul = ref(false)
const topluIlerleme = ref('')
const topluSonuc = ref('')
const topluHata = ref(false)
let sonucSaati = null
const seciliSayi = computed(() => gorunenSecili(secili.value, store.todos).length)
const tumu = computed(() => tumuDurumu(secili.value, store.todos))
const onaySayisi = computed(() => onayAdaylari(secili.value, store.todos).length)

const tumunuSec = () => {
    secili.value = tumunuDegistir(secili.value, store.todos)
    sonTiklanan.value = null
}
const secimTikla = (todo, e) => {
    secili.value = secimiDegistir(secili.value, store.todos, todo.id, e?.shiftKey ? sonTiklanan.value : null)
    sonTiklanan.value = todo.id
}
const secimiTemizle = () => {
    secili.value = new Set()
    sonTiklanan.value = null
}
const sonucuKapat = () => {
    clearTimeout(sonucSaati)
    topluSonuc.value = ''
    topluHata.value = false
}
// Liste değişince (süzgeç, tek silme, proje değişimi) görünmeyen görev seçimden çıkar.
watch(() => store.todos, (todos) => { secili.value = secimiBuda(secili.value, todos) })
watch(() => props.id, secimiTemizle)
onUnmounted(() => clearTimeout(sonucSaati))

const topluCalistir = async (eylem, idler, is, atlanan = 0) => {
    sonucuKapat()
    topluMesgul.value = true
    topluIlerleme.value = `0/${idler.length}`
    try {
        const sonuc = await topluKos(idler, is, { ilerleme: (b, t) => { topluIlerleme.value = `${b}/${t}` } })
        try { await store.fetchProject(props.id, store.statusFilter, { sessiz: true }) } catch (e) { /* liste eski kalır */ }
        secili.value = secimiBuda(new Set(sonuc.hatali.map(h => h.id)), store.todos)
        sonTiklanan.value = null
        topluSonuc.value = sonucMetni(eylem, sonuc, atlanan)
        topluHata.value = sonuc.hatali.length > 0
        // Hata yoksa sonuç birkaç saniye sonra kendiliğinden kapanır; hata varsa kullanıcı kapatır.
        if (!topluHata.value) sonucSaati = setTimeout(sonucuKapat, 8000)
    } finally {
        topluIlerleme.value = ''
        topluMesgul.value = false
    }
}

const topluOnayla = async () => {
    const idler = onayAdaylari(secili.value, store.todos)
    if (!idler.length || !confirm(onaySorusu('onay', idler.length))) return
    await topluCalistir('onay', idler, (id) => store.approveTodo(id), seciliSayi.value - idler.length)
}
const topluDurum = async (e) => {
    const durum = e.target.value
    e.target.value = ''
    if (!durum) return
    const idler = durumAdaylari(secili.value, store.todos, durum)
    const atlanan = seciliSayi.value - idler.length
    if (!idler.length) {
        sonucuKapat()
        topluSonuc.value = sonucMetni('durum', {}, atlanan)
        sonucSaati = setTimeout(sonucuKapat, 8000)
        return
    }
    if (!confirm(onaySorusu('durum', idler.length, statusLabel(durum)))) return
    await topluCalistir('durum', idler, (id) => store.updateTodoStatus(id, durum), atlanan)
}
const topluSil = async () => {
    const idler = gorunenSecili(secili.value, store.todos)
    if (!idler.length || !confirm(onaySorusu('sil', idler.length))) return
    await topluCalistir('sil', idler, (id) => store.deleteTodo(id))
}

const selectedTodoId = ref(null)
const selectedTodo = computed(() => store.todos.find(t => t.id === selectedTodoId.value))
const formatDate = (d) => d ? new Date(d).toLocaleString('tr-TR') : ''

// Kart üstündeki dar alan için kısa biçim: 01.09.2026 14:23
const formatShortDate = (d) => {
    if (!d) return ''
    const t = new Date(d)
    if (isNaN(t)) return ''
    return t.toLocaleString('tr-TR', {
        day: '2-digit', month: '2-digit', year: 'numeric',
        hour: '2-digit', minute: '2-digit',
    })
}

// İki damga arası geçen süre — kaba ama okunur: "3g 4s", "2s 14dk", "45dk".
// Saniyelik farklar "<1dk" olarak gösterilir (kartta yer dar).
const formatDuration = (from, to) => {
    if (!from || !to) return ''
    const ms = new Date(to) - new Date(from)
    if (!isFinite(ms) || ms < 0) return ''

    const dakika = Math.floor(ms / 60000)
    if (dakika < 1) return '<1dk'

    const gun = Math.floor(dakika / 1440)
    const saat = Math.floor((dakika % 1440) / 60)
    const kalanDakika = dakika % 60

    if (gun > 0) return saat > 0 ? `${gun}g ${saat}s` : `${gun}g`
    if (saat > 0) return kalanDakika > 0 ? `${saat}s ${kalanDakika}dk` : `${saat}s`
    return `${dakika}dk`
}

// Karar mekanizması — ajan 'decision' statüsüne düşürdüğü işi kullanıcıya sorar.
// Panelden verilen cevap portal'sız görevleri de akıtır (ve portal cevabını ezebilir).
const decisionAnswer = ref('')
const decisionSending = ref(false)
const decisionError = ref('')

// Süre tahmini (sahip yazar/düzeltir) ve aşım kararı — docs/IS-SURESI.md bölüm 6
const estimateMinutes = ref(null)
const estimatePlan = ref('')
const estimateBusy = ref(false)
const estimateMessage = ref('')
const estimateError = ref(false)
const overrunBusy = ref(false)
const sendOwnerEstimate = async () => {
    if (estimateBusy.value || !selectedTodo.value) return
    estimateBusy.value = true
    estimateMessage.value = ''
    try {
        await store.proposeEstimate(props.id, selectedTodo.value.id, estimateMinutes.value, estimatePlan.value.trim())
        estimateError.value = false
        estimateMessage.value = 'Tahmin müşteriye gönderildi.'
        estimateMinutes.value = null
        estimatePlan.value = ''
    } catch (e) {
        estimateError.value = true
        estimateMessage.value = e.response?.data?.message || 'Tahmin gönderilemedi.'
    } finally {
        estimateBusy.value = false
    }
}
const decideOverrun = async (decision) => {
    const bekleyen = selectedTodo.value?.pending_overrun
    if (overrunBusy.value || !bekleyen) return
    overrunBusy.value = true
    try {
        alert(await store.decideOverrun(props.id, bekleyen.estimate_id, decision))
    } catch (e) {
        alert(e.response?.data?.message || 'Karar kaydedilemedi.')
    } finally {
        overrunBusy.value = false
    }
}

// Yönetici talimatı (admin_note) — panelden yazılan İÇ not; ajan müşteri
// açıklamasının üstünde tutar, müşteri portalında görünmez.
const adminNote = ref('')
const adminNoteSaving = ref(false)
const adminNoteError = ref('')
const adminNoteSaved = ref(false)
const adminNoteDirty = computed(() => (adminNote.value || '') !== (selectedTodo.value?.admin_note || ''))

// Modal başka göreve geçince taslak cevap/not taşınmasın
watch(selectedTodoId, () => {
    decisionAnswer.value = ''
    decisionError.value = ''
    adminNote.value = selectedTodo.value?.admin_note || ''
    adminNoteError.value = ''
    adminNoteSaved.value = false
})

const saveAdminNote = async (todo) => {
    if (!todo || adminNoteSaving.value) return
    adminNoteSaving.value = true
    adminNoteError.value = ''
    adminNoteSaved.value = false
    try {
        await store.saveAdminNote(todo.id, adminNote.value)
        adminNoteSaved.value = true
    } catch (e) {
        adminNoteError.value = e.response?.data?.message || 'Not kaydedilemedi.'
    } finally {
        adminNoteSaving.value = false
    }
}

const sendAdminDecision = async (todo, answer) => {
    const text = (answer || '').trim()
    if (!text || decisionSending.value) return
    decisionSending.value = true
    decisionError.value = ''
    try {
        // Gördüğü sorunun sürümü gider: soru bu arada yenilendiyse eski cevap yazılmaz (409)
        await store.answerDecision(todo.id, text, todo.decision_version)
        decisionAnswer.value = ''
    } catch (e) {
        decisionError.value = e.response?.data?.message || 'Karar gönderilemedi.'
    } finally {
        decisionSending.value = false
    }
}

// İnsan onayı (#6). withNote=true (modal) ise yazılmış yönetici talimatı
// onayla BİRLİKTE gider; liste kartındaki hızlı onay notsuz çalışır.
const approveTodoAction = async (todoId, withNote = false) => {
    try {
        await store.approveTodo(todoId, withNote ? adminNote.value : null)
        if (withNote) {
            adminNoteError.value = ''
            adminNoteSaved.value = (adminNote.value || '').trim() !== ''
        }
    }
    catch (e) { alert('Onaylanamadı: ' + (e.response?.data?.message || 'hata')) }
}

// Onay modu — requires_approval + human_approval ikilisini tek seçime indirger
const approvalSaved = ref(false)
const approvalMode = computed(() => {
    const p = store.currentProject
    if (!p?.requires_approval) return 'auto'
    return p.human_approval ? 'human' : 'ai'
})
// Bitmiş iş onay beklemez: done/closed görevlerde ne rozet ne "Onayla" düğmesi
// gösterilir. (AI onay modunda güvenilir kaynaklı todo'lar approved=false doğup
// iş bitse bile bayrağı hiç değişmiyordu → tamamlanmış görevler "Onay bekliyor"
// görünüyordu. Bayrağı artık model dikişi düzeltiyor; burası görüntü tarafı.)
// Kural tek yerde: lib/topluIslem.js → onayBekliyor (toplu onay da aynı kuralı kullanır).
const needsApproval = onayBekliyor

// Rozet metni onay moduna göre: insan onayı bekleyen iş ile approver ajanının
// sırasındaki iş farklı şeylerdir. ('auto' modda todo zaten onaylı doğar.)
const approvalBadgeLabel = computed(() => approvalMode.value === 'ai' ? '🤖 AI onayında' : '⏳ Onay bekliyor')

const setApprovalMode = async (mode) => {
    const requires_approval = mode !== 'auto'
    const human_approval = mode === 'human'
    try {
        const r = await fetch(`/api/admin/projects/${props.id}`, {
            method: 'PUT', credentials: 'include',
            headers: { 'Content-Type': 'application/json', 'X-XSRF-TOKEN': decodeURIComponent(document.cookie.match(/XSRF-TOKEN=([^;]+)/)?.[1] || '') },
            body: JSON.stringify({ requires_approval, human_approval })
        })
        if (r.ok) {
            store.currentProject.requires_approval = requires_approval
            store.currentProject.human_approval = human_approval
            approvalSaved.value = true
            setTimeout(() => approvalSaved.value = false, 2000)
        }
    } catch (e) {}
}
// İş kirası ayarları (proje sahibinin seçimi)
const leaseSaved = ref(false)
const clampParallel = (v) => {
    const n = Math.round(Number(v))
    const max = store.leases?.max_parallel_limit || 50
    return Number.isFinite(n) ? Math.min(Math.max(n, 1), max) : 1
}
const saveLeaseSetting = async (patch) => {
    try {
        const { data } = await axios.put(`/api/admin/projects/${props.id}`, patch)
        Object.assign(store.currentProject, { lease_mode: data.project.lease_mode, max_parallel: data.project.max_parallel })
        leaseSaved.value = true
        setTimeout(() => leaseSaved.value = false, 2000)
    } catch (e) { alert('Kaydedilemedi: ' + (e.response?.data?.message || 'hata')) }
}
const deleteTodo = async (todoId) => {
    if (confirm('Bu görevi silmek istediğinize emin misiniz? (Bağlı resimler varsa geri döndürülemez şekilde silinecektir)')) {
        await store.deleteTodo(todoId)
    }
}
const addPortal = async () => {
    if (!newPortalName.value.trim()) return
    await store.createPortal(props.id, newPortalName.value.trim())
    newPortalName.value = ''
}
const removePortal = async (id) => {
    if (confirm('Portalı silmek istediğinize emin misiniz?')) {
        await store.deletePortal(id)
    }
}
// Kaydedilemezse kutu eski hâline döner (DOM durumu veriden kopmasın).
const togglePortalHumanApproval = async (p, event) => {
    const istenen = event.target.checked
    try {
        await store.updatePortalHumanApproval(p.id, istenen)
    } catch (e) {
        event.target.checked = !istenen
        alert('Ayar kaydedilemedi, tekrar deneyin.')
    }
}

const togglePortalAutoApprove = async (p, event) => {
    const istenen = event.target.checked
    if (istenen && !confirm('Bu portaldan gelen talepler onay beklemeden çalışacak. Açılsın mı?')) {
        event.target.checked = false
        return
    }
    try {
        await store.updatePortalAutoApprove(p.id, istenen)
    } catch (e) {
        event.target.checked = !istenen
        alert('Ayar kaydedilemedi, tekrar deneyin.')
    }
}

const togglePortalEstimate = async (p, event) => {
    const istenen = event.target.checked
    try {
        await store.updatePortalEstimateRequired(p.id, istenen)
    } catch (e) {
        event.target.checked = !istenen
        alert('Ayar kaydedilemedi, tekrar deneyin.')
    }
}

// Telegram functions
const loadTelegram = async () => {
  try {
    const r = await fetch('/api/admin/telegram', { credentials: 'include' })
    if (r.ok) {
        telegram.value = await r.json()
        telegramUsername.value = telegram.value.bot_username || ''
    }
  } catch(e) {}
}
const saveTelegram = async () => {
  telegramSaving.value = true
  try {
    const r = await fetch('/api/admin/telegram', {
      method: 'POST', credentials: 'include',
      headers: { 'Content-Type': 'application/json', 'X-XSRF-TOKEN': decodeURIComponent(document.cookie.match(/XSRF-TOKEN=([^;]+)/)?.[1] || '') },
      body: JSON.stringify({ bot_token: telegramToken.value, bot_username: telegramUsername.value })
    })
    if (r.ok) {
      await loadTelegram()
      telegramEditing.value = false
      telegramToken.value = ''
    }
  } catch(e) {} finally { telegramSaving.value = false }
}
const testTelegram = async () => {
  try {
    const r = await fetch('/api/admin/telegram/test', { credentials: 'include' })
    if (r.ok) {
      const data = await r.json()
      telegramBot.value = data.bot
    }
  } catch(e) {}
}
// Portal Telegram'ı müşteri kendi portalından KODLA bağlar; sahip yalnız kaldırabilir.
const unlinkPortalTelegram = async (portalId) => {
  if (!confirm('Bu portalın Telegram bağlantısı kaldırılsın mı?')) return
  try {
    const r = await fetch(`/api/admin/portals/${portalId}/telegram`, {
      method: 'DELETE', credentials: 'include',
      headers: { 'X-XSRF-TOKEN': decodeURIComponent(document.cookie.match(/XSRF-TOKEN=([^;]+)/)?.[1] || '') }
    })
    if (r.ok) await load()
  } catch(e) {}
}

// Orchestrator functions
const configCopied = ref(false)

const isAlimi = computed(() => isAlimiEtiketi(store.currentProject?.orchestrator_enabled))
// Bu ayın Claw çalışma süresi kutusu (sunucu alanı yoksa gösterilmez)
const ayKutusu = computed(() => ayToplami(store.work))

const toggleOrchestrator = async () => {
  const soru = durdurmaSorusu(store.currentProject.orchestrator_enabled, store.currentProject.name)
  if (soru && !confirm(soru)) return
  try {
    const r = await fetch(`/api/admin/projects/${props.id}/orchestrator`, {
      method: 'POST', credentials: 'include',
      headers: { 'X-XSRF-TOKEN': decodeURIComponent(document.cookie.match(/XSRF-TOKEN=([^;]+)/)?.[1] || '') },
    })
    if (r.ok) {
      const data = await r.json()
      store.currentProject.orchestrator_enabled = data.orchestrator_enabled
    }
  } catch(e) {}
}

const saveWindowName = async (value) => {
  try {
    await fetch(`/api/admin/projects/${props.id}`, {
      method: 'PUT', credentials: 'include',
      headers: { 'Content-Type': 'application/json', 'X-XSRF-TOKEN': decodeURIComponent(document.cookie.match(/XSRF-TOKEN=([^;]+)/)?.[1] || '') },
      body: JSON.stringify({ window_name: value })
    })
  } catch(e) {}
}

const copyOrchestratorConfig = async () => {
  try {
    const r = await fetch(`/api/admin/orchestrator/config?project_id=${props.id}`, { credentials: 'include' })
    if (r.ok) {
      const data = await r.json()
      await navigator.clipboard.writeText(JSON.stringify(data, null, 2))
      configCopied.value = true
      setTimeout(() => configCopied.value = false, 2000)
    }
  } catch(e) {}
}

const showAIModal = ref(false)
const creatingAITodo = ref(false)
const aiForm = ref({
  directory: '',
  tools: '',
  goals: ''
})

const openAIProjectModal = () => {
  aiForm.value = { directory: '', tools: '', goals: '' }
  showAIModal.value = true
}

const submitAITodo = async () => {
  creatingAITodo.value = true
  try {
    const formattedDesc = `Bu proje için **.agent/workflows/skills/project-creator.md** (Proje Kurucu) yeteneğini çalıştır ve temel dosyaları aşağıda belirtilen isterlere uygun olarak kur:

**Dizin / Path:** ${aiForm.value.directory || 'Projeye uygun varsayılan bir yer seçin'}
**Kullanılacak Teknolojiler (Stack):** ${aiForm.value.tools || 'Varsayılan optimal stack (Vue vb.)'}
**Hedefler ve Detaylar:**
${aiForm.value.goals}
`

    const fd = new FormData()
    fd.append('title', '/Proje Kurucu - Detaylı Sistem Başlatımı')
    fd.append('description', formattedDesc)
    fd.append('priority', 'high')
    fd.append('assigned_agent', 'designer') 
    
    await store.createTodo(props.id, fd)
    showAIModal.value = false
    alert('🎉 AI Kurulum planı başarıyla iletildi! Yandaki Görevler listesinden kontrol edebilirsiniz.')
  } catch (error) {
    console.error('AI talebi gönderilemedi:', error)
    alert('Talep gönderilirken hata oluştu.')
  } finally {
    creatingAITodo.value = false
  }
}
</script>

