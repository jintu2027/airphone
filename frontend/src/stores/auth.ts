import { computed, ref } from 'vue'
import { defineStore } from 'pinia'
import { api } from '../api/client'

export interface AdminProfile {
  id: number
  name: string
  email: string
  tenant_id: number | null
  is_super_admin: boolean
  mfa_enabled: boolean
}

const TOKEN_KEY = 'airphone_admin_token'

export const useAuthStore = defineStore('auth', () => {
  const token = ref<string | null>(sessionStorage.getItem(TOKEN_KEY))
  const user = ref<AdminProfile | null>(null)
  const isAuthenticated = computed(() => Boolean(token.value))

  async function login(email: string, password: string): Promise<void> {
    const { data } = await api.post('/admin/auth/login', { email, password })
    token.value = data.access_token as string
    user.value = data.user as AdminProfile
    sessionStorage.setItem(TOKEN_KEY, token.value)
  }

  async function loadUser(): Promise<void> {
    if (!token.value) return
    const { data } = await api.get('/admin/auth/me')
    user.value = data.user as AdminProfile
  }

  async function logout(): Promise<void> {
    try {
      await api.post('/admin/auth/logout')
    } finally {
      token.value = null
      user.value = null
      sessionStorage.removeItem(TOKEN_KEY)
    }
  }

  function clearSession(): void {
    token.value = null
    user.value = null
    sessionStorage.removeItem(TOKEN_KEY)
  }

  return { token, user, isAuthenticated, login, loadUser, logout, clearSession }
})
