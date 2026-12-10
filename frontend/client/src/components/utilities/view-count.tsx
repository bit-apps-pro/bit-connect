import { cn } from '@common/helpers/globalHelpers'
import { __ } from '@common/helpers/i18nWrap'
import { Flex } from 'antd'
import { LuEye } from 'react-icons/lu'

const compact = new Intl.NumberFormat(undefined, { maximumFractionDigits: 1, notation: 'compact' })
const full = new Intl.NumberFormat()

/** "1.2K" for a list, where the exact number does not matter. */
export const formatViews = (views: number) => compact.format(views)

/**
 * How many times a topic was read, as an eye and a short number.
 *
 * Draws nothing when `views` is null or absent: the server sends null to a
 * reader the forum does not show view counts to. The exact number and the word
 * are in the hover and for screen readers, as for the comment count beside it.
 */
export default function ViewCount({ className, views }: { className?: string; views?: null | number }) {
  if (typeof views !== 'number') return

  const label = views === 1 ? __('View') : __('Views')

  return (
    <Flex
      align="center"
      className={cn(['bc-shrink-0 bc-text-ink-muted', className])}
      gap={4}
      title={`${full.format(views)} ${label}`}
    >
      <LuEye aria-hidden className="bc-shrink-0" size="1.15em" />
      <span className="bc-whitespace-nowrap">
        {formatViews(views)}
        <span className="bc-sr-only"> {label}</span>
      </span>
    </Flex>
  )
}
