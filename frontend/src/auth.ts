import { reactive } from 'vue'
import { api, setCsrf } from './api'

export type User = {
  id: number
  email: string
  display_name: string
  role: string
  locale: string
  is_active?: boolean
}

type SessionState = {
  ready: boolean
  user: User | null
  appName: string
  availableLocales: string[]
}

export const session = reactive<SessionState>({
  ready: false,
  user: null,
  appName: 'DynDNS Server',
  availableLocales: ['en', 'de'],
})

export async function refreshSession(): Promise<void> {
  try {
    const data = await api.get<{
      authenticated: boolean
      user: User | null
      csrf: string
      app_name: string
      available_locales?: string[]
    }>('/api/session')
    setCsrf(data.csrf || '')
    session.user = data.authenticated ? data.user : null
    session.appName = data.app_name || 'DynDNS Server'
    if (data.available_locales?.length) {
      session.availableLocales = data.available_locales
    }
  } catch {
    session.user = null
  } finally {
    session.ready = true
  }
}

export async function login(email: string, password: string, totp?: string, pendingToken?: string) {
  return api.post<{
    status: string
    csrf?: string
    pending_token?: string
    email?: string
    user?: User
    available_locales?: string[]
  }>('/api/login', { email, password, totp, pending_token: pendingToken })
}

export async function logout(): Promise<void> {
  await api.post('/api/logout')
  session.user = null
}
