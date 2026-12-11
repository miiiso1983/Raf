import { afterEach, describe, expect, it, vi } from 'vitest'
import { ApiError, configureApi, get, post } from './api'
import { registerMessages } from './i18n'
import messages from './messages'

registerMessages(messages)
configureApi({ baseUrl: '/api/v1', getToken: () => 't', getContext: () => null, getLocale: () => 'ar' })
const html = (status: number) => new Response('<html><body>502 Bad Gateway</body></html>', { status, headers: { 'Content-Type': 'text/html' } })

describe('api client and non-JSON answers', () => {
  afterEach(() => vi.unstubAllGlobals())

  it('turns an HTML error page into a friendly ApiError, not a parser error', async () => {
    vi.stubGlobal('fetch', vi.fn().mockResolvedValue(html(500)))
    const e = await post('/x').catch((x) => x)
    expect(e).toBeInstanceOf(ApiError)
    expect(e.code).toBe('server.unavailable')
    expect(e.message).toContain('الخادم')
  })

  it('retries a GET once after a gateway error', async () => {
    const f = vi.fn().mockResolvedValueOnce(html(502)).mockResolvedValueOnce(new Response('{"ok":1}', { status: 200 }))
    vi.stubGlobal('fetch', f)
    await expect(get('/x')).resolves.toEqual({ ok: 1 })
    expect(f).toHaveBeenCalledTimes(2)
  })

  it('does not retry writes', async () => {
    const f = vi.fn().mockResolvedValue(html(502))
    vi.stubGlobal('fetch', f)
    await expect(post('/x')).rejects.toBeInstanceOf(ApiError)
    expect(f).toHaveBeenCalledTimes(1)
  })
})
