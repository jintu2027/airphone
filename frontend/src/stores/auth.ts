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
  permissions: string[]
}

export interface LoginResult {
  requiresMfa: boolean
  challengeToken?: string
}

const SESSION_KEY = 'airphone_admin_session'
const TENANT_KEY = 'airphone_admin_tenant'

export const useAuthStore = defineStore('auth', () => {
  const sessionActive = ref(localStorage.getItem(SESSION_KEY) === '1')
  const user = ref<AdminProfile | null>(null)
  const isAuthenticated = computed(() => sessionActive.value)

  function acceptProfile(profile: AdminProfile): void {
    sessionActive.value = true
    user.value = profile
    localStorage.setItem(SESSION_KEY, '1')
    if (profile.tenant_id) sessionStorage.setItem(TENANT_KEY, String(profile.tenant_id))
    else sessionStorage.removeItem(TENANT_KEY)
  }

  async function login(email: string, password: string): Promise<LoginResult> {
    const { data } = await api.post('/admin/auth/login', { email, password })
    if (data.code === 'MFA_REQUIRED') {
      return { requiresMfa: true, challengeToken: data.challenge_token as string }
    }
    acceptProfile(data.user as AdminProfile)
    return { requiresMfa: false }
  }

  async function verifyMfa(challengeToken: string, code: string): Promise<void> {
    const { data } = await api.post('/admin/auth/login/mfa', {
      challenge_token: challengeToken,
      code,
    })
    acceptProfile(data.user as AdminProfile)
  }

  async function loadUser(): Promise<void> {
    if (!sessionActive.value) return
    const { data } = await api.get('/admin/auth/me')
    user.value = data.user as AdminProfile
    if (user.value.tenant_id) sessionStorage.setItem(TENANT_KEY, String(user.value.tenant_id))
    else sessionStorage.removeItem(TENANT_KEY)
  }

  async function logout(): Promise<void> {
    try {
      await api.post('/admin/auth/logout')
    } finally {
      clearSession()
    }
  }

  function clearSession(): void {
    sessionActive.value = false
    user.value = null
    localStorage.removeItem(SESSION_KEY)
    sessionStorage.removeItem(TENANT_KEY)
  }

  return { user, isAuthenticated, login, verifyMfa, loadUser, logout, clearSession }
})
