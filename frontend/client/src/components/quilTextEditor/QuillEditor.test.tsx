import { cleanup, render, screen, waitFor } from '@testing-library/react'
import userEvent from '@testing-library/user-event'
import { afterEach, describe, expect, it, vi } from 'vitest'

import QuillEditor from './QuillEditor'

/** Quill's contenteditable. happy-dom gives it no implicit role to query by. */
const editor = () => document.querySelector('.ql-editor') as HTMLElement
const button = (name: string) => screen.getByRole('button', { name })

// Mounting Quill inside the antd toolbar is the slowest render in the client
// suite, and every assertion here runs after a userEvent round trip. waitFor's
// own default is 1s regardless of testTimeout, which the full suite's parallel
// workers can exhaust before the format lands. Stay well under testTimeout so a
// genuine failure still reports as one.
const settled = { timeout: 5000 }

const submit = () => screen.getByRole('button', { name: /Comment/ })

/** The floating remove button the editor puts on document.body. */
const deleteButton = () => document.querySelector<HTMLElement>('button[aria-label^="Remove"]')

const hoverImage = () => {
  const image = document.createElement('img')
  image.src = 'https://example.test/a.png'
  editor().append(image)
  image.dispatchEvent(new MouseEvent('mouseover', { bubbles: true }))
}

describe('QuillEditor block formats', () => {
  afterEach(cleanup)

  it('offers the block formats the storage pipeline already supports', () => {
    render(<QuillEditor />)

    expect(button('Bulleted list')).toBeInTheDocument()
    expect(button('Numbered list')).toBeInTheDocument()
    expect(button('Code block')).toBeInTheDocument()
  })

  // The value handed to onChange is what the API is sent, so these assert the
  // whole path: toolbar → Quill → formatForWordPress.
  it('reports a bulleted list as a <ul>, not the <ol> Quill renders', async () => {
    const onChange = vi.fn()
    render(<QuillEditor onChange={onChange} />)

    await userEvent.click(editor())
    await userEvent.keyboard('one')
    await userEvent.click(button('Bulleted list'))

    await waitFor(() => {
      expect(onChange).toHaveBeenLastCalledWith(expect.stringContaining('<ul class="wp-block-list"'))
    }, settled)
    expect(onChange).toHaveBeenLastCalledWith(expect.not.stringContaining('data-list'))
  })

  it('reports a numbered list as an <ol>', async () => {
    const onChange = vi.fn()
    render(<QuillEditor onChange={onChange} />)

    await userEvent.click(editor())
    await userEvent.keyboard('one')
    await userEvent.click(button('Numbered list'))

    await waitFor(() => {
      expect(onChange).toHaveBeenLastCalledWith(expect.stringContaining('<ol class="wp-block-list"'))
    }, settled)
  })

  it('reports a code block as Gutenberg stores one', async () => {
    const onChange = vi.fn()
    render(<QuillEditor onChange={onChange} />)

    await userEvent.click(editor())
    await userEvent.keyboard('wp_die();')
    await userEvent.click(button('Code block'))

    await waitFor(() => {
      expect(onChange).toHaveBeenLastCalledWith(
        expect.stringContaining('<pre class="wp-block-code"><code>')
      )
    }, settled)
  })

  it('marks the active format so the button reads as pressed', async () => {
    render(<QuillEditor />)

    await userEvent.click(editor())
    await userEvent.keyboard('one')
    await userEvent.click(button('Bulleted list'))

    await waitFor(() => {
      expect(button('Bulleted list')).toHaveAttribute('aria-pressed', 'true')
    }, settled)
    expect(button('Numbered list')).toHaveAttribute('aria-pressed', 'false')
  })

  // Below md the block formats live behind ⋯ instead of on the toolbar. Both
  // copies are in the DOM at once — CSS decides which one is shown — so the
  // menu row has to reach the same handler and the same saved selection.
  it('applies a block format chosen from the overflow menu', async () => {
    const onChange = vi.fn()
    render(<QuillEditor onChange={onChange} />)

    await userEvent.click(editor())
    await userEvent.keyboard('one')
    await userEvent.click(button('More formatting'))

    // The menu renders into a portal, so its copy is the later of the two.
    const menuRow = screen.getAllByRole('button', { name: 'Bulleted list' }).at(-1)
    await userEvent.click(menuRow as HTMLElement)

    await waitFor(() => {
      expect(onChange).toHaveBeenLastCalledWith(expect.stringContaining('<ul class="wp-block-list"'))
    }, settled)
  })

  it('turns the list off when the same button is pressed again', async () => {
    const onChange = vi.fn()
    render(<QuillEditor onChange={onChange} />)

    await userEvent.click(editor())
    await userEvent.keyboard('one')
    await userEvent.click(button('Bulleted list'))
    await waitFor(
      () => expect(onChange).toHaveBeenLastCalledWith(expect.stringContaining('<ul')),
      settled
    )

    await userEvent.click(button('Bulleted list'))

    await waitFor(() => {
      expect(onChange).toHaveBeenLastCalledWith(expect.not.stringContaining('<ul'))
    }, settled)
  })
})

describe('QuillEditor submit', () => {
  afterEach(cleanup)

  it('keeps the text and spins until the server answers, then clears it', async () => {
    const answers: ((landed: boolean) => void)[] = []
    const onSubmit = vi.fn(() => new Promise<boolean>(resolve => answers.push(resolve)))
    render(<QuillEditor onSubmit={onSubmit} />)

    await userEvent.click(editor())
    await userEvent.keyboard('hello')
    await userEvent.click(submit())

    await waitFor(() => expect(submit()).toHaveClass('ant-btn-loading'), settled)
    expect(editor()).toHaveTextContent('hello')

    // A second click while the first is on its way must not post it twice.
    await userEvent.click(submit())
    expect(onSubmit).toHaveBeenCalledTimes(1)

    answers[0](true)
    await waitFor(() => expect(submit()).not.toHaveClass('ant-btn-loading'), settled)
    expect(editor()).not.toHaveTextContent('hello')
  })

  it('keeps the text when the comment did not land', async () => {
    const onSubmit = vi.fn(() => Promise.resolve(false))
    render(<QuillEditor onSubmit={onSubmit} />)

    await userEvent.click(editor())
    await userEvent.keyboard('hello')
    await userEvent.click(submit())

    await waitFor(() => expect(submit()).not.toHaveClass('ant-btn-loading'), settled)
    expect(onSubmit).toHaveBeenCalledTimes(1)
    expect(editor()).toHaveTextContent('hello')
  })

  // An edit that only changes the files below the comment sends the loaded
  // text without a key pressed.
  it('can send the text it was opened with, untouched', async () => {
    const onSubmit = vi.fn(() => Promise.resolve(false))
    render(<QuillEditor defaultValue="<p>first</p><p>second</p>" onSubmit={onSubmit} />)

    await waitFor(() => expect(submit()).toBeEnabled(), settled)
    await userEvent.click(submit())

    expect(onSubmit).toHaveBeenCalledWith('<p>first</p>\n<p>second</p>')
  })
})

describe('QuillEditor media delete button', () => {
  afterEach(cleanup)

  // The button is fixed to the viewport, so a scroll would leave it over
  // whatever slid under it — the modal title, in the composer.
  it('hides when a scroll container moves the image away', () => {
    render(<QuillEditor />)
    hoverImage()
    expect(deleteButton()?.style.display).toBe('flex')

    const modalBody = document.createElement('div')
    document.body.append(modalBody)
    modalBody.dispatchEvent(new Event('scroll'))

    expect(deleteButton()?.style.display).toBe('none')
    modalBody.remove()
  })

  it('hides when the window resizes', () => {
    render(<QuillEditor />)
    hoverImage()

    window.dispatchEvent(new Event('resize'))

    expect(deleteButton()?.style.display).toBe('none')
  })
})
