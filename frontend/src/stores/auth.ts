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

const TOKEN_KEY = 'airphone_admin_token'
const TENANT_KEY = 'airphone_admin_tenant'

export const useAuthStore = defineStore('auth', () => {
  const token = ref<string | null>(sessionStorage.getItem(TOKEN_KEY))
  const user = ref<AdminProfile | null>(null)
  const isAuthenticated = computed(() => Boolean(token.value))

  function acceptToken(accessToken: string, profile: AdminProfile): void {
    token.value = accessToken
    user.value = profile
    sessionStorage.setItem(TOKEN_KEY, accessToken)
    if (profile.tenant_id) sessionStorage.setItem(TENANT_KEY, String(profile.tenant_id))
    else sessionStorage.removeItem(TENANT_KEY)
  }

  async function login(email: string, password: string): Promise<LoginResult> {
    const { data } = await api.post('/admin/auth/login', { email, password })
    if (data.code === 'MFA_REQUIRED') {
      return { requiresMfa: true, challengeToken: data.challenge_token as string }
    }
    acceptToken(data.access_token as string, data.user as AdminProfile)
    return { requiresMfa: false }
  }

  async function verifyMfa(challengeToken: string, code: string): Promise<void> {
    const { data } = await api.post('/admin/auth/login/mfa', {
      challenge_token: challengeToken,
      code,
    })
    acceptToken(data.access_token as string, data.user as AdminProfile)
  }

  async function loadUser(): Promise<void> {
    if (!token.value) return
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
    token.value = null
    user.value = null
    sessionStorage.removeItem(TOKEN_KEY)
    sessionStorage.removeItem(TENANT_KEY)
  }

  return { token, user, isAuthenticated, login, verifyMfa, loadUser, logout, clearSession }
})
