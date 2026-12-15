import postRequest from '@utils/request/post'
import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest'

import { readerId, recordViewApi } from './record-view-api'

vi.mock('@utils/request/post', () => ({ default: vi.fn() }))

beforeEach(() => {
  vi.clearAllMocks()
  vi.mocked(postRequest).mockResolvedValue({ data: { recorded: true } } as never)
  window.localStorage.clear()
})

afterEach(() => {
  vi.useRealTimers()
})

// The server decides whether a view counts. The browser only saves the request
// it already knows the server will refuse.
describe('recording a view', () => {
  it('sends one view for a topic the browser has not reported', () => {
    recordViewApi(9)

    expect(postRequest).toHaveBeenCalledWith('posts/9/view', {
      body: { reader: expect.stringMatching(/^[a-f0-9]{32}$/) },
      keepalive: true
    })
  })

  // Guests behind one shared address are told apart by this ID.
  it('sends the same reader ID on every view from this browser', () => {
    recordViewApi(9)
    recordViewApi(10)

    const [first, second] = vi.mocked(postRequest).mock.calls.map(
      call => (call[1]?.body as { reader: string }).reader
    )
    expect(first).toBe(second)
    expect(readerId()).toBe(first)
  })

  it('replaces a stored reader ID that has the wrong shape', () => {
    window.localStorage.setItem('bc_reader', 'not-an-id')

    expect(readerId()).toMatch(/^[a-f0-9]{32}$/)
  })

  it('sends nothing for the same topic again the same day', () => {
    recordViewApi(9)
    recordViewApi(9)

    expect(postRequest).toHaveBeenCalledTimes(1)
  })

  it('sends a view for each different topic', () => {
    recordViewApi(9)
    recordViewApi(10)

    expect(postRequest).toHaveBeenCalledTimes(2)
  })

  it('sends again after a day', () => {
    vi.useFakeTimers()
    vi.setSystemTime(new Date('2026-12-01T10:00:00Z'))
    recordViewApi(9)

    vi.setSystemTime(new Date('2026-12-02T10:00:01Z'))
    recordViewApi(9)

    expect(postRequest).toHaveBeenCalledTimes(2)
  })

  // One storage entry for all topics, not one key for each, kept to a day.
  it('keeps the viewed topics in one entry and drops those older than a day', () => {
    vi.useFakeTimers()
    vi.setSystemTime(new Date('2026-12-01T10:00:00Z'))
    recordViewApi(9)

    vi.setSystemTime(new Date('2026-12-02T10:00:01Z'))
    recordViewApi(10)

    const viewed = JSON.parse(window.localStorage.getItem('bc_viewed') ?? '{}') as Record<string, number>
    expect(Object.keys(viewed)).toEqual(['10'])
    expect(Object.keys(window.localStorage).filter(key => key.startsWith('bc_viewed:'))).toEqual([])
  })

  it('removes the one-key-for-each-topic entries that earlier builds left', () => {
    window.localStorage.setItem('bc_viewed:1', '1')
    window.localStorage.setItem('bc_viewed:2', '2')
    window.localStorage.setItem('other', 'kept')

    recordViewApi(9)

    expect(window.localStorage.getItem('bc_viewed:1')).toBeNull()
    expect(window.localStorage.getItem('bc_viewed:2')).toBeNull()
    expect(window.localStorage.getItem('other')).toBe('kept')
  })

  it('reads a broken entry as no topics viewed', () => {
    window.localStorage.setItem('bc_viewed', 'not json')

    recordViewApi(9)

    expect(postRequest).toHaveBeenCalledTimes(1)
  })

  it('sends nothing without a topic id', () => {
    recordViewApi(0)

    expect(postRequest).not.toHaveBeenCalled()
  })

  // Nothing on the page waits for a view, so a failure must not surface.
  it('swallows a failed request', async () => {
    vi.mocked(postRequest).mockRejectedValue(new Error('offline'))

    expect(() => recordViewApi(9)).not.toThrow()
    await Promise.resolve()
  })
})
