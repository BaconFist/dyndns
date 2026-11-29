export type ApiError = {
  error: true
  code: string
  message: string
  help?: string[]
}

let csrf = ''

export function setCsrf(token: string): void {
  csrf = token
}

export function getCsrf(): string {
  return csrf
}

async function request<T>(method: string, path: string, body?: unknown): Promise<T> {
  const headers: Record<string, string> = {
    Accept: 'application/json',
  }
  if (body !== undefined) {
    headers['Content-Type'] = 'application/json'
  }
  if (csrf && method !== 'GET') {
    headers['X-CSRF-Token'] = csrf
  }

  const res = await fetch(path, {
    method,
    headers,
    credentials: 'same-origin',
    body: body !== undefined ? JSON.stringify(body) : undefined,
  })

  const data = await res.json().catch(() => ({}))
  if (!res.ok) {
    const err = data as ApiError
    throw Object.assign(new Error(err.message || res.statusText), {
      code: err.code || 'http.error',
      help: err.help || [],
      status: res.status,
    })
  }
  if (data && typeof data === 'object' && 'csrf' in data && typeof data.csrf === 'string') {
    setCsrf(data.csrf)
  }
  return data as T
}

export const api = {
  get: <T>(path: string) => request<T>('GET', path),
  post: <T>(path: string, body?: unknown) => request<T>('POST', path, body ?? {}),
  del: <T>(path: string) => request<T>('DELETE', path),
}
