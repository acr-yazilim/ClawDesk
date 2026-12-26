import { defineStore } from 'pinia'
import axios from 'axios'

export const usePortalStore = defineStore('portal', {
    state: () => ({
        project: null,
        portal: null,
        todos: [],
        stats: {},
        // Bu ayın Claw çalışma süresi (docs/IS-SURESI.md): { period, timezone, seconds }
        work: null,
        telegram_bot_username: null,
        loading: false,
        // Bağlantı geçersiz (token'sız eski ana portal, silinmiş/pasif portal)
        invalidLink: false,
    }),

    actions: {
        async fetchPortal(clientKey, portalToken = null) {
            this.invalidLink = false
            // Portal yalnız kişisel bağlantıyla (token) açılır; token'sız eski
            // "ana portal" bağlantısı sunucuya hiç sorulmaz.
            if (!portalToken) {
                this.project = null
                this.invalidLink = true
                return
            }
            this.loading = true
            try {
                const { data } = await axios.get(`/api/portal/${clientKey}/p/${portalToken}`)
                this.project = data.project
                this.portal = data.portal
                this.todos = data.todos
                this.stats = data.stats
                this.work = data.work ?? null
                this.telegram_bot_username = data.telegram_bot_username
            } catch (e) {
                if (e.response?.status === 404) {
                    this.project = null
                    this.invalidLink = true
                    return
                }
                throw e
            } finally { this.loading = false }
        },

        async createTodo(clientKey, portalToken, formData) {
            const url = `/api/portal/${clientKey}/p/${portalToken}/todos`
            const { data } = await axios.post(url, formData, {
                headers: { 'Content-Type': 'multipart/form-data' }
            })
            this.todos.unshift(data.todo)
            this.stats.total++
            this.stats.open++
            return data.todo
        },

        /**
         * Karar cevabı — ajan "X yerine Y daha doğru, ister misiniz?" diye sorup
         * işi kullanıcıya geri gönderdiğinde çalışır. Yanıt gelince runner aynı
         * claude oturumunu sürdürür. YALNIZ token'lı portal rotası vardır.
         */
        async answerDecision(clientKey, portalToken, todoId, answer, decisionVersion = null) {
            const url = `/api/portal/${clientKey}/p/${portalToken}/todos/${todoId}/decision`
            const { data } = await axios.post(url, { answer, decision_version: decisionVersion ?? undefined })
            const idx = this.todos.findIndex(t => t.id === todoId)
            if (idx !== -1) this.todos[idx] = data.todo
            return data.todo
        },

        /**
         * Telegram bağlama — tek kullanımlık kodlu bağlantı üretir. Müşteri
         * bağlantıyla botu başlatınca sunucu sohbeti kendisi bağlar; sohbet
         * kimliği elle yazılmaz.
         */
        async linkTelegram(clientKey, portalToken) {
            const { data } = await axios.post(`/api/portal/${clientKey}/p/${portalToken}/telegram/link`)
            return data // { deep_link, bot_username, expires_at }
        },

        async unlinkTelegram(clientKey, portalToken) {
            const { data } = await axios.delete(`/api/portal/${clientKey}/p/${portalToken}/telegram`)
            if (this.portal) this.portal.telegram_linked = false
            return data.portal
        },
    },
})
