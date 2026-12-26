import { defineStore } from 'pinia'
import axios from 'axios'
import { zamanliKoru } from '../lib/zamanli.js'
import { sureKoru } from '../lib/workTime.js'

export const useProjectStore = defineStore('project', {
    state: () => ({
        projects: [],
        projectsPagination: { current_page: 1, last_page: 1, per_page: 12, total: 0 },
        currentProject: null,
        todos: [],
        stats: {},
        // İş kirası: { enabled, max_parallel_limit, runners: [], active: [] } (docs/IS-KIRASI.md)
        leases: null,
        // Bu ayın Claw çalışma süresi (docs/IS-SURESI.md): { period, timezone, seconds }
        work: null,
        loadingProjects: false,
        loadingProject: false,
        statusFilter: null,
        // 'mine' | 'all' — admin için liste kapsamı (non-admin'de backend yok sayar)
        projectScope: localStorage.getItem('acr_project_scope') === 'all' ? 'all' : 'mine',
    }),

    actions: {
        setProjectScope(scope) {
            this.projectScope = scope === 'all' ? 'all' : 'mine'
            localStorage.setItem('acr_project_scope', this.projectScope)
        },

        async fetchProjects(page = 1) {
            this.loadingProjects = true
            try {
                const { data } = await axios.get('/api/admin/projects', { params: { page, scope: this.projectScope } })
                this.projects = data.projects
                if (data.pagination) this.projectsPagination = data.pagination
            } finally { this.loadingProjects = false }
        },

        async createProject(name) {
            const { data } = await axios.post('/api/admin/projects', { name })
            this.projects.unshift(data.project)
            this.projectsPagination.total++
            return data.project
        },

        async deleteProject(id) {
            await axios.delete(`/api/admin/projects/${id}`)
            this.projects = this.projects.filter(p => p.id !== id)
            this.projectsPagination.total = Math.max(0, this.projectsPagination.total - 1)
            if (this.currentProject && this.currentProject.id === id) {
                this.currentProject = null
            }
        },

        // sessiz: sayfa "yükleniyor" durumuna geçmez (toplu işlemden sonra liste ve sayılar yerinde tazelenir;
        // ekran ve kaydırma yeri kaybolmaz).
        async fetchProject(id, status = null, { sessiz = false } = {}) {
            if (!sessiz) this.loadingProject = true
            this.statusFilter = status
            try {
                const params = status ? { status } : {}
                const { data } = await axios.get(`/api/admin/projects/${id}`, { params })
                this.currentProject = data.project
                this.todos = data.todos
                this.stats = data.stats
                this.leases = data.leases || null
                this.work = data.work || null
            } finally { if (!sessiz) this.loadingProject = false }
        },

        async createPortal(projectId, name) {
            const { data } = await axios.post(`/api/admin/projects/${projectId}/portals`, { name })
            if (this.currentProject) {
                this.currentProject.portals.push(data.portal)
            }
            return data.portal
        },

        async deletePortal(portalId) {
            await axios.delete(`/api/admin/portals/${portalId}`)
            if (this.currentProject) {
                this.currentProject.portals = this.currentProject.portals.filter(p => p.id !== portalId)
            }
        },

        async updatePortalName(portalId, name) {
            const { data } = await axios.put(`/api/admin/portals/${portalId}`, { name })
            if (this.currentProject) {
                const idx = this.currentProject.portals.findIndex(p => p.id === portalId)
                if (idx !== -1) {
                    this.currentProject.portals[idx].name = data.portal.name
                }
            }
        },

        // Portal bazında "yalnız insan onayı" (26.09.2026). Hata durumunda axios
        // fırlatır; çağıran taraf kutuyu eski hâline döndürür.
        async updatePortalHumanApproval(portalId, humanApproval) {
            const { data } = await axios.put(`/api/admin/portals/${portalId}`, { human_approval: humanApproval })
            if (this.currentProject) {
                const idx = this.currentProject.portals.findIndex(p => p.id === portalId)
                if (idx !== -1) {
                    this.currentProject.portals[idx].human_approval = data.portal.human_approval
                    this.currentProject.portals[idx].auto_approve = data.portal.auto_approve
                }
            }
            return data.portal.human_approval
        },

        // Otomatik onay (15.11.2026): talep onaylı doğar. Sunucu insan onayını kapatır; ikisini de yanıttan alırız.
        async updatePortalAutoApprove(portalId, autoApprove) {
            const { data } = await axios.put(`/api/admin/portals/${portalId}`, { auto_approve: autoApprove })
            const p = this.currentProject?.portals?.find(x => x.id === portalId)
            if (p) {
                p.auto_approve = data.portal.auto_approve
                p.human_approval = data.portal.human_approval
            }
            return data.portal.auto_approve
        },

        // Paket portalı (docs/IS-SURESI.md bölüm 6): her talep önce süre tahmini alır
        async updatePortalEstimateRequired(portalId, estimateRequired) {
            const { data } = await axios.put(`/api/admin/portals/${portalId}`, { estimate_required: estimateRequired })
            const p = this.currentProject?.portals?.find(x => x.id === portalId)
            if (p) p.estimate_required = data.portal.estimate_required
            return data.portal.estimate_required
        },

        // Sahibin süre tahmini (yaz / düzelt) — müşteriye karar sorusu olarak gider; kart yeniden yüklenir
        async proposeEstimate(projectId, todoId, minutes, summary) {
            await axios.post(`/api/admin/todos/${todoId}/estimate`, { minutes, summary })
            await this.fetchProject(projectId, this.statusFilter)
        },

        // Tavanı aşan süreye karar: billed (müşteriye yazılsın) | absorbed (ACR üstlensin)
        async decideOverrun(projectId, estimateId, decision) {
            const { data } = await axios.post(`/api/admin/estimates/${estimateId}/overrun`, { decision })
            await this.fetchProject(projectId, this.statusFilter)
            return data.message
        },

        async deleteTodo(todoId) {
            await axios.delete(`/api/admin/todos/${todoId}`)
            this.todos = this.todos.filter(t => t.id !== todoId)
            if (this.stats && this.stats.total !== undefined) {
                this.stats.total = Math.max(0, this.stats.total - 1)
            }
        },

        async updateTodoStatus(todoId, status) {
            const { data } = await axios.post(`/api/admin/todos/${todoId}/status`, { status })
            const idx = this.todos.findIndex(t => t.id === todoId)
            if (idx !== -1) this.todos[idx] = sureKoru(this.todos[idx], zamanliKoru(this.todos[idx], data.todo))
        },

        // İnsan onayı (#6): panelden todo onayla. Mevcut nesneyi koru, yalnız approved'ı çevir.
        // Opsiyonel yönetici talimatı (admin_note) onayla BİRLİKTE gider; boş gönderilirse
        // mevcut not silinmez (silme yalnız saveAdminNote'un işi).
        async approveTodo(todoId, adminNote = null) {
            const note = (adminNote || '').trim()
            const { data } = await axios.post(`/api/admin/todos/${todoId}/approve`, note ? { admin_note: note } : {})
            const t = this.todos.find(t => t.id === todoId)
            if (t) {
                t.approved = true
                this._applyAdminNote(t, data?.todo)
            }
            return data?.todo
        },

        // Yönetici talimatı — onaydan sonra da düzeltilebilir; boş gönderim notu SİLER.
        async saveAdminNote(todoId, adminNote) {
            const { data } = await axios.post(`/api/admin/todos/${todoId}/update`, { admin_note: adminNote ?? '' })
            const t = this.todos.find(t => t.id === todoId)
            if (t) this._applyAdminNote(t, data?.todo)
            return data?.todo
        },

        // Yanıttaki not alanlarını mevcut todo nesnesine işler (nesne kimliği korunur —
        // modal `selectedTodo` referansı kopmasın).
        _applyAdminNote(todo, fresh) {
            if (!todo || !fresh) return
            todo.admin_note = fresh.admin_note ?? null
            todo.admin_note_by = fresh.admin_note_by ?? null
            todo.admin_note_at = fresh.admin_note_at ?? null
        },

        // Karar cevabı (panelden) — portal'sız görevler ve override için.
        // Ajan 'decision' statüsüne düşürdüğü görevi cevap gelince sürdürür.
        async answerDecision(todoId, answer, decisionVersion = null) {
            const { data } = await axios.post(`/api/admin/todos/${todoId}/decision`, { answer, decision_version: decisionVersion ?? undefined })
            const idx = this.todos.findIndex(t => t.id === todoId)
            if (idx !== -1) this.todos[idx] = sureKoru(this.todos[idx], zamanliKoru(this.todos[idx], data.todo))
            return data.todo
        },

        async createTodo(projectId, payload) {
            const { data } = await axios.post(`/api/admin/projects/${projectId}/todos`, payload)
            if (this.currentProject && this.currentProject.id == projectId) {
                this.todos.unshift(data.todo)
                if (this.stats && this.stats.total !== undefined) {
                    this.stats.total++
                    this.stats.open++
                }
            }
            return data.todo
        },
    },
})
