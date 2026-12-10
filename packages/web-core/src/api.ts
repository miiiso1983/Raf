// RafGo API client (contract: packages/api-contract/openapi.yaml).
// Errors arrive as RFC 9457 problem+json and are surfaced as ApiError with a stable `code`.

export class ApiError extends Error {
  constructor(
    public status: number,
    public code: string,
    message: string,
    public errors: Record<string, string[]> = {},
    public extra: Record<string, unknown> = {},
  ) {
    super(message)
  }
}

export interface ApiConfig {
  baseUrl: string
  getToken: () => string | null
  getContext: () => string | null
  getLocale: () => string
  onUnauthenticated?: () => void
}

let config: ApiConfig | null = null

export function configureApi(c: ApiConfig): void {
  config = c
}

export async function api<T = unknown>(method: string, path: string, body?: unknown, extraHeaders: Record<string, string> = {}): Promise<T> {
  if (!config) throw new Error('API not configured')
  const headers: Record<string, string> = { Accept: 'application/json', 'Accept-Language': config.getLocale(), ...extraHeaders }
  const token = config.getToken()
  if (token) headers.Authorization = `Bearer ${token}`
  const ctx = config.getContext()
  if (ctx) headers['X-RafGo-Context'] = ctx
  let payload: BodyInit | undefined
  if (body instanceof FormData) payload = body
  else if (body !== undefined) {
    headers['Content-Type'] = 'application/json'
    payload = JSON.stringify(body)
  }
  const res = await fetch(config.baseUrl + path, { method, headers, body: payload })
  if (res.status === 204) return undefined as T
  const text = await res.text()
  const data = text ? JSON.parse(text) : null
  if (!res.ok) {
    if (res.status === 401) config.onUnauthenticated?.()
    throw toApiError(res.status, data)
  }
  return data as T
}

export function toApiError(status: number, data: any): ApiError {
  const { code, message, errors, type, title, status: _s, request_id, ...extra } = data ?? {}
  return new ApiError(status, code ?? 'http.error', message ?? `HTTP ${status}`, errors ?? {}, { request_id, ...extra })
}

export const get = <T>(p: string) => api<T>('GET', p)
export const post = <T>(p: string, b?: unknown, h?: Record<string, string>) => api<T>('POST', p, b ?? {}, h)
export const patch = <T>(p: string, b: unknown) => api<T>('PATCH', p, b)
export const put = <T>(p: string, b: unknown) => api<T>('PUT', p, b)
export const del = <T>(p: string) => api<T>('DELETE', p)

/** Authenticated binary download (e.g. identity documents). The caller should revoke the object URL when done. */
export async function apiBlobUrl(path: string): Promise<string> {
  if (!config) throw new Error('API not configured')
  const headers: Record<string, string> = { 'Accept-Language': config.getLocale() }
  const token = config.getToken()
  if (token) headers.Authorization = `Bearer ${token}`
  const res = await fetch(config.baseUrl + path, { headers })
  if (!res.ok) throw toApiError(res.status, await res.json().catch(() => null))
  return URL.createObjectURL(await res.blob())
}
