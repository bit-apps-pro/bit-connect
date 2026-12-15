import { __ } from '@common/helpers/i18nWrap'
import { type Topic } from '@features/topic-modal/shared/type'
import { type ReactNode } from 'react'
import { LuEyeOff } from 'react-icons/lu'

/**
 * The chip's shape. On a phone it is a 20px circle, the height of the other
 * chips on the card and the size of the author's avatar beside it. From sm it
 * is a pill that holds the word.
 */
const CHIP_SHAPE =
  'bc-inline-flex bc-h-5 bc-w-5 bc-shrink-0 bc-items-center bc-justify-center bc-gap-1 bc-whitespace-nowrap bc-rounded-full bc-text-xs bc-font-medium sm:bc-h-auto sm:bc-w-auto sm:bc-px-2 sm:bc-py-0.5'

/**
 * The chip's colours. Neutral for a state that limits who sees the topic.
 * Primary for a state that only marks the topic, in the colours of the
 * other blue chips on the card.
 */
const CHIP_TONE = {
  neutral: 'bc-bg-surface-sunken bc-text-ink',
  primary: 'bc-bg-primary/10 bc-text-primary'
} as const

/**
 * One state chip: an icon and a word.
 *
 * On a phone the chip shows the icon only. The meta row does not wrap there,
 * so the word would push the items after it out of the card. The word stays
 * for screen readers and in the hover. From sm, where the row wraps, the word
 * shows.
 */
export function TopicCardStateChip({
  icon,
  label,
  tone = 'neutral'
}: {
  icon: ReactNode
  label: string
  tone?: keyof typeof CHIP_TONE
}): ReactNode {
  return (
    <span className={`${CHIP_SHAPE} ${CHIP_TONE[tone]}`} title={label}>
      {icon}
      <span className="bc-sr-only sm:bc-not-sr-only">{label}</span>
    </span>
  )
}

/**
 * Marks a card whose topic is out of public view.
 *
 * Only its author and the moderators are ever served such a topic in a list,
 * and both need to tell it apart from the rest at a glance: the author, that
 * nobody else can see it yet; a moderator, that it is waiting on them. The
 * topic page says why.
 */
export default function TopicCardState({ topic }: { topic: Topic }): ReactNode {
  if (!topic.hidden) return

  return <TopicCardStateChip icon={<LuEyeOff aria-hidden size={13} />} label={__('Hidden')} />
}
