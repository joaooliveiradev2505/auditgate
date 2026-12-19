const API_BASE = import.meta.env.VITE_API_BASE_URL || '/api'

export class ApiError extends Error {
  status: number
  errors?: Record<string, string[]>

  constructor(message: string, status: number, errors?: Record<string, string[]>) {
    super(message)
    this.status = status
    this.errors = errors
  }
}

export async function apiFetch<T>(path: string, init?: RequestInit): Promise<T> {
  const headers = new Headers(init?.headers || {})
  if (!headers.has('Accept')) {
    headers.set('Accept', 'application/json')
  }
  if (init?.body && !(init.body instanceof FormData) && !headers.has('Content-Type')) {
    headers.set('Content-Type', 'application/json')
  }

  const response = await fetch(`${API_BASE}${path}`, {
    ...init,
    headers,
  })

  if (!response.ok) {
    let payload: { message?: string; errors?: Record<string, string[]> } = {}
    try {
      payload = await response.json()
    } catch {
      // ignore non-json error bodies
    }
    const firstFieldErr = payload.errors ? Object.values(payload.errors).flat()[0] : undefined
    throw new ApiError(
      firstFieldErr || payload.message || `Request failed with HTTP ${response.status}`,
      response.status,
      payload.errors,
    )
  }

  return response.json() as Promise<T>
}

export function resolveApiUrl(path: string): string {
  return `${API_BASE}${path}`
}
