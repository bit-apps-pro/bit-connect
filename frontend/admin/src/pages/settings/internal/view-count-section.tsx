import { __ } from '@common/helpers/i18nWrap'
import { Select, Typography } from 'antd'
import { useMemo } from 'react'

import { type ViewCountVisibility } from '../shared/types'
import SectionCard from './section-card'

const { Text } = Typography

interface ViewCountSectionProps {
  disabled?: boolean
  onChange: (value: ViewCountVisibility) => void
  value: ViewCountVisibility
}

/**
 * Who sees how many times a post was read.
 *
 * Three choices, not a switch: an author can want to know how many people read
 * their post when the forum does not want to rank posts by it in public. The
 * forum counts views with every choice, so a count shown later is complete.
 */
export default function ViewCountSection({ disabled = false, onChange, value }: ViewCountSectionProps) {
  // Built here rather than at module scope: WordPress loads the translations
  // after the bundle.
  const options = useMemo(
    () => [
      { label: __('Everyone'), value: 'everyone' },
      { label: __('Author and moderators'), value: 'staff' },
      { label: __('Nobody'), value: 'nobody' }
    ],
    []
  )

  const descriptions: Record<ViewCountVisibility, string> = {
    everyone: __('All readers see the view count on each post.'),
    nobody: __('Nobody sees the view counts. The forum continues to count views.'),
    staff: __('Only the author of a post and the moderators see its view count.')
  }

  return (
    <SectionCard
      subtitle={__('A view is one person who opens a post. The forum counts each person one time each day.')}
      title={__('View counts')}
    >
      <div className="bc-rounded-md bc-border bc-border-solid bc-border-line bc-px-4 bc-py-3.5">
        {/* A select, not a segmented control as in the topic-form rows: the
            three labels are too long to sit beside this one at common widths,
            and a wrapped control broke the row's label-left, control-right
            line. */}
        <div className="bc-flex bc-items-center bc-justify-between bc-gap-4">
          <Text className="bc-min-w-0 bc-text-sm bc-font-medium bc-text-ink">{__('Show view counts to')}</Text>
          <Select
            aria-label={__('Show view counts to')}
            className="bc-w-52 bc-shrink-0"
            disabled={disabled}
            onChange={next => onChange(next)}
            options={options}
            popupMatchSelectWidth={false}
            value={value}
          />
        </div>
        <Text className="bc-mt-1.5 bc-block bc-text-sm" type="secondary">
          {descriptions[value]}
        </Text>
      </div>
    </SectionCard>
  )
}
