import { createApp } from 'vue'
import { createPinia } from 'pinia'
import { createRouter, createWebHistory } from 'vue-router'
import App from './App.vue'

import Landing from './views/Landing.vue'
import Login from './views/Login.vue'
import Register from './views/Register.vue'
import AdminDashboard from './views/AdminDashboard.vue'
import AdminProject from './views/AdminProject.vue'
import AdminSettings from './views/AdminSettings.vue'
import AdminSchedules from './views/AdminSchedules.vue'
import AdminAi from './views/AdminAi.vue'
import PortalView from './views/PortalView.vue'
import axios from 'axios'

const router = createRouter({
    history: createWebHistory(),
    routes: [
        { path: '/', component: Landing },
        { path: '/login', component: Login, meta: { guest: true } },
        { path: '/register', component: Register, meta: { guest: true } },
        { path: '/admin', component: AdminDashboard, meta: { requiresAuth: true } },
        { path: '/admin/projects/:id', component: AdminProject, props: true, meta: { requiresAuth: true } },
        { path: '/admin/settings', component: AdminSettings, meta: { requiresAuth: true } },
        { path: '/admin/schedules', component: AdminSchedules, meta: { requiresAuth: true } },
        { path: '/admin/ai', component: AdminAi, meta: { requiresAuth: true } },
        { path: '/portal/:clientKey', component: PortalView, props: true },
        { path: '/portal/:clientKey/p/:portalToken', component: PortalView, props: true },
        // Embeddable client portal rendered inside allowed external origins.
        { path: '/embed/portal/:clientKey/:portalToken', component: PortalView, props: (r) => ({ ...r.params, gomulu: true }), meta: { gomulu: true } },
    ],
    scrollBehavior(to, from) {
        if (to.hash) {
            if (from.path === to.path) return { el: to.hash, behavior: 'smooth' }
            return new Promise((resolve) => setTimeout(() => resolve({ el: to.hash, behavior: 'smooth' }), 250))
        }
        return { top: 0 }
    }
})

router.beforeEach(async (to, from, next) => {
    if (to.meta.requiresAuth || to.meta.guest) {
        try {
            await axios.get('/api/admin/user')
            if (to.meta.guest) {
                next('/admin')
            } else {
                next()
            }
        } catch {
            if (to.meta.requiresAuth) {
                next('/login')
            } else {
                next()
            }
        }
    } else {
        next()
    }
})

const app = createApp(App)
app.use(createPinia())
app.use(router)
app.mount('#app')
