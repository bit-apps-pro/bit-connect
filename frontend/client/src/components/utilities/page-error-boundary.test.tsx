import { render, screen } from '@testing-library/react'
import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest'

import PageErrorBoundary from './page-error-boundary'

const MISSING = 'Failed to fetch dynamically imported module: https://example.com/post.js'
const LIST = 'The list'

function Broken({ message }: { message: string }): never {
  throw new Error(message)
}

const show = (message: string) =>
  render(
    <PageErrorBoundary path="/a-post">
      <Broken message={message} />
    </PageErrorBoundary>
  )

describe('a page that fails to load', () => {
  const reload = vi.fn()

  beforeEach(() => {
    sessionStorage.clear()
    reload.mockClear()
    vi.spyOn(console, 'error').mockReturnValue()
    vi.stubGlobal('location', { ...window.location, reload })
  })

  afterEach(() => {
    vi.restoreAllMocks()
    vi.unstubAllGlobals()
  })

  it.each([
    MISSING,
    'error loading dynamically imported module: https://example.com/post.js',
    'Importing a module script failed.',
    'Unable to preload CSS for /assets/client/post.css'
  ])('reloads once for a missing file: %s', message => {
    show(message)
    expect(reload).toHaveBeenCalledTimes(1)
  })

  it('shows the message instead of a second reload', () => {
    show(MISSING).unmount()
    show(MISSING)

    expect(reload).toHaveBeenCalledTimes(1)
    expect(screen.getByRole('button', { name: 'Reload' })).toBeInTheDocument()
  })

  it('does not reload for an error in the page itself', () => {
    show('x is undefined')

    expect(reload).not.toHaveBeenCalled()
    expect(screen.getByRole('alert')).toBeInTheDocument()
  })

  it('does not reload while the reader is offline', () => {
    vi.spyOn(navigator, 'onLine', 'get').mockReturnValue(false)
    show(MISSING)

    expect(reload).not.toHaveBeenCalled()
    expect(screen.getByRole('alert')).toBeInTheDocument()
  })

  it('clears the message when the reader moves to another page', () => {
    const { rerender } = show('x is undefined')
    rerender(<PageErrorBoundary path="/">{LIST}</PageErrorBoundary>)

    expect(screen.getByText(LIST)).toBeInTheDocument()
  })
})
