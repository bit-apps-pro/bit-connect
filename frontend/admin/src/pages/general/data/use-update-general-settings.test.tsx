import { request } from '@common/request'
import { renderHook, waitFor } from '@testing-library/react'
import { beforeEach, describe, expect, it, vi } from 'vitest'

import { createQueryWrapper } from '../../../config/test-query-wrapper'
import { type GeneralSettings } from '../shared/types'
import useGeneralSettings from './use-general-settings'
import useUpdateGeneralSettings from './use-update-general-settings'

vi.mock('@common/request', () => ({ request: vi.fn() }))

const envelope = (data: Partial<GeneralSettings>) => ({ code: 'SUCCESS', data, status: 'success' })

beforeEach(() => {
  vi.clearAllMocks()
})

describe('saving the general settings', () => {
  // The onboarding branding step saves, then closes at once. The refetch the
  // save starts is cancelled when the step closes, and a cancelled fetch puts
  // the old value back. The next screen must not open on the old title.
  it('keeps the saved values when the screen closes before the refetch ends', async () => {
    const { queryClient, wrapper } = createQueryWrapper()
    let answerRefetch: ((value: unknown) => void) | undefined

    vi.mocked(request).mockImplementation(((path: string, options?: { method?: string; signal?: AbortSignal }) => {
      if (path === 'general-settings/update') {
        return Promise.resolve(envelope({ communityTitle: 'New Title' }))
      }
      if (queryClient.getQueryData(['general-settings']) === undefined) {
        return Promise.resolve(envelope({ communityTitle: 'Old Title' }))
      }
      // The refetch after the save: it never answers before the screen closes.
      return new Promise((resolve, reject) => {
        answerRefetch = resolve
        options?.signal?.addEventListener('abort', () => reject(new DOMException('Aborted', 'AbortError')))
      })
    }) as never)

    const screen = renderHook(
      () => ({ read: useGeneralSettings(), write: useUpdateGeneralSettings() }),
      { wrapper }
    )
    await waitFor(() => expect(screen.result.current.read.generalSettings.communityTitle).toBe('Old Title'))

    await screen.result.current.write.updateGeneralSettings({
      ...screen.result.current.read.generalSettings,
      communityTitle: 'New Title'
    })
    screen.unmount()
    answerRefetch?.(envelope({ communityTitle: 'New Title' }))

    const next = renderHook(() => useGeneralSettings(), { wrapper })

    expect(next.result.current.generalSettings.communityTitle).toBe('New Title')
  })
})
