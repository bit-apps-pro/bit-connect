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

const READER_KEY = 'bc_reader'

/**
 * A random ID for this browser, made on the first view and kept.
 *
 * Guests who share one address (a proxy, a CDN, an office network) are then
 * separate readers on the server. It is not a login and it is not trusted
 * alone: the server pairs it with the address and caps what one address can
 * add each day. With storage blocked, it is a new ID on each page, and the
 * address cap still holds.
 */
export function readerId(): string {
  try {
    const stored = window.localStorage.getItem(READER_KEY)
    if (stored && /^[a-f0-9]{32}$/.test(stored)) return stored
  } catch {
    // Storage blocked: fall through to a new ID.
  }

  const bytes = new Uint8Array(16)
  window.crypto.getRandomValues(bytes)
  const id = Array.from(bytes, byte => byte.toString(16).padStart(2, '0')).join('')

  try {
    window.localStorage.setItem(READER_KEY, id)
  } catch {
    // Private mode or a full store: this page uses the ID once.
  }

  return id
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

  postRequest<{ reader: string }, { recorded: boolean }>(`posts/${postId}/view`, {
    body: { reader: readerId() },
    keepalive: true
  }).catch(() => {
    // Nothing to tell the reader: the page does not depend on it.
  })
}
