import postRequest from '@utils/request/post'
import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest'

import { recordViewApi } from './record-view-api'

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

    expect(postRequest).toHaveBeenCalledWith('posts/9/view', { body: {}, keepalive: true })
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
