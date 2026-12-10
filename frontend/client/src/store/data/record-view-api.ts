import postRequest from '@utils/request/post'

/** How long one reader's view of a topic lasts before another one counts. */
const VIEW_WINDOW_MS = 24 * 60 * 60 * 1000

const storageKey = (postId: number) => `bc_viewed:${postId}`

/**
 * Whether this browser already sent a view for the topic in the last day.
 *
 * Only to save a request: the server keeps its own list per reader and is what
 * decides (TopicViewService::markSeen). Storage that is full or blocked reads
 * as "not seen", and the server then refuses the repeat.
 */
function seenRecently(postId: number): boolean {
  try {
    const at = Number(window.localStorage.getItem(storageKey(postId)))
    return at > 0 && Date.now() - at < VIEW_WINDOW_MS
  } catch {
    return false
  }
}

function markSeen(postId: number) {
  try {
    window.localStorage.setItem(storageKey(postId), String(Date.now()))
  } catch {
    // Private mode or a full store: the server's own list still holds.
  }
}

/**
 * Tells the server a reader opened the topic.
 *
 * Fire and forget. A view that fails to send costs one count, and nothing on
 * the page waits for it or reports it.
 */
export function recordViewApi(postId: number): void {
  if (!postId || seenRecently(postId)) return

  markSeen(postId)

  postRequest<Record<string, never>, { recorded: boolean }>(`posts/${postId}/view`, {
    body: {},
    keepalive: true
  }).catch(() => {
    // Nothing to tell the reader: the page does not depend on it.
  })
}
