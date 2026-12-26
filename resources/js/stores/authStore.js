import { defineStore } from 'pinia'
import { ref, computed } from 'vue'
import axios from 'axios'

export const useAuthStore = defineStore('auth', () => {
  const user = ref(null)
  const loading = ref(false)
  const features = ref({})

  const isAuthenticated = computed(() => !!user.value)
  const isSelfHosted = computed(() => features.value?.self_hosted !== false)
  const hasSubscription = computed(() => {
    if (!user.value) return false
    if (isSelfHosted.value) return true
    if (user.value.role === 'admin') return true
    if (user.value.subscription_plan === 'free') return false
    return user.value.subscription_ends_at && new Date(user.value.subscription_ends_at) > new Date()
  })
  const isAdmin = computed(() => user.value?.role === 'admin')
  const planLabel = computed(() => {
    if (!user.value) return ''
    if (isSelfHosted.value) return 'Self-hosted'
    const map = { free: 'Free', self_hosted: 'Self-hosted', monthly: 'Monthly', yearly: 'Yearly' }
    return map[user.value.subscription_plan] || user.value.subscription_plan
  })

  async function fetchUser() {
    try {
      const res = await axios.get('/api/admin/user')
      if (res.data?.user) {
        user.value = res.data.user
        features.value = res.data.features || {}
      }
    } catch {
      user.value = null
    }
  }

  async function login(email, password) {
    const res = await axios.post('/api/admin/login', { email, password })
    user.value = res.data.user
    features.value = res.data.features || {}
    return res.data
  }

  async function register(name, email, password, password_confirmation) {
    const res = await axios.post('/api/admin/register', { name, email, password, password_confirmation })
    user.value = res.data.user
    features.value = res.data.features || {}
    return res.data
  }

  async function logout() {
    await axios.post('/api/admin/logout')
    user.value = null
    features.value = {}
  }

  return {
    user, loading, features, isAuthenticated, isSelfHosted, hasSubscription, isAdmin, planLabel,
    fetchUser, login, register, logout,
  }
})
