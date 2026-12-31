import axios from 'axios'

export const api = axios.create({
  baseURL: import.meta.env.VITE_API_BASE_URL || '/api',
  timeout: 8000,
  withCredentials: true,
  headers: { Accept: 'application/json' },
})

api.interceptors.request.use((config) => {
  const tenantId = sessionStorage.getItem('airphone_admin_tenant')
  if (tenantId) config.headers['X-Tenant-ID'] = tenantId
  return config
})

api.interceptors.response.use(
  (response) => response,
  (error: unknown) => {
    const response = (error as { response?: { status?: number; data?: { code?: string } } }).response
    const status = response?.status
    if (status === 403 && response?.data?.code === 'MFA_ENROLLMENT_REQUIRED' && typeof window !== 'undefined') {
      if (window.location.pathname !== '/security') window.location.assign('/security')
    }
    if (status === 401 && typeof window !== 'undefined') {
      localStorage.removeItem('airphone_admin_session')
      sessionStorage.removeItem('airphone_admin_tenant')
      if (window.location.pathname !== '/login') window.location.assign('/login')
    }
    return Promise.reject(error)
  },
)

export interface HealthResponse {
  service: string
  framework: string
  status: 'ok' | 'degraded'
}

export async function getHealth(): Promise<HealthResponse> {
  const { data } = await api.get<HealthResponse>('/health')
  return data
}
