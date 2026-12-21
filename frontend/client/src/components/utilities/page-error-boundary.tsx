import { __ } from '@common/helpers/i18nWrap'
import { Button } from 'antd'
import { Component, type ReactNode } from 'react'

/** When the last reload for a missing file was tried. */
const RELOAD_FLAG = 'bit-connect-portal-chunk-reload'

/** Long enough for a slow connection to reach the same miss again. */
const RETRY_WINDOW_MS = 60_000

/**
 * A page's script or style file could not be loaded: a plugin update replaced
 * the build behind an open tab, or the network dropped. The first three are
 * Chrome's and Firefox's, Safari's, and Vite's own for a style file.
 */
function isMissingFileError(error: unknown): boolean {
  const message = error instanceof Error ? error.message : String(error)

  return /dynamically imported module|Importing a module script failed|Unable to preload CSS|ChunkLoadError/i.test(
    message
  )
}

interface Props {
  children: ReactNode
  /** The current path. A move to another one clears the message. */
  path: string
}

interface State {
  failed: boolean
}

/**
 * Catches a page that fails to load or render. Without it, one failed lazy
 * import blanked the whole portal until the reader reloaded it.
 *
 * A missing file is retried with a reload, which fetches the current build at
 * the address the reader was going to. Anything else, or a miss soon after a
 * reload, shows a message. Offline shows it too: a reload there would replace
 * the portal with the browser's own error page.
 */
export default class PageErrorBoundary extends Component<Props, State> {
  state: State = { failed: false }

  static getDerivedStateFromError(): State {
    return { failed: true }
  }

  componentDidCatch(error: unknown) {
    if (!isMissingFileError(error) || !navigator.onLine) return

    // A time, not a flag: the boundary mounts before the lazy page settles, so
    // nothing here can tell a reload that worked from one that did not.
    try {
      const last = Number(sessionStorage.getItem(RELOAD_FLAG) ?? 0)
      if (Date.now() - last < RETRY_WINDOW_MS) return
      sessionStorage.setItem(RELOAD_FLAG, String(Date.now()))
    } catch {
      // No storage, so nothing would stop a reload loop.
      return
    }

    window.location.reload()
  }

  componentDidUpdate(previous: Props) {
    if (this.state.failed && previous.path !== this.props.path) this.setState({ failed: false })
  }

  render() {
    if (!this.state.failed) return this.props.children

    return (
      <div
        className="bc-flex bc-w-full bc-flex-col bc-items-center bc-gap-4 bc-px-4 bc-py-20 bc-text-center"
        role="alert"
      >
        <h1 className="bc-m-0 bc-text-xl bc-font-semibold">{__('This screen could not be loaded')}</h1>
        <p className="bc-m-0">{__('Reloading the page usually fixes this.')}</p>
        <Button onClick={() => window.location.reload()} type="primary">
          {__('Reload')}
        </Button>
      </div>
    )
  }
}
