import { render, screen } from '@testing-library/react'
import { describe, expect, it } from 'vitest'

import ViewCount, { formatViews } from './view-count'

describe('the view count', () => {
  it('shortens a large number', () => {
    expect(formatViews(1234)).toMatch(/^1\.2\s?K$/)
    expect(formatViews(999)).toBe('999')
  })

  it('draws nothing when the reader does not see counts', () => {
    // eslint-disable-next-line unicorn/no-null -- what the server sends
    const { container } = render(<ViewCount views={null} />)

    expect(container).toBeEmptyDOMElement()
  })

  it('draws nothing for a topic from an older server', () => {
    const { container } = render(<ViewCount />)

    expect(container).toBeEmptyDOMElement()
  })

  it('names what it counts for screen readers', () => {
    render(<ViewCount views={1} />)

    expect(screen.getByText('View')).toHaveClass('bc-sr-only')
  })

  it('shows zero rather than nothing for a topic nobody has read', () => {
    render(<ViewCount views={0} />)

    expect(screen.getByText('0', { exact: false })).toBeInTheDocument()
  })
})
