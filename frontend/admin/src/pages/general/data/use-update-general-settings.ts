import { type Response } from '@common/helpers/request'
import { request } from '@common/request'
import { useMutation, useQueryClient } from '@tanstack/react-query'

import { type GeneralSettings, type GeneralSettingsFormData } from '../shared/types'

interface ErrorResponse {
  errors: { message: string }
}

export default function useUpdateGeneralSettings() {
  const queryClient = useQueryClient()
  const { error, isError, isPending, mutateAsync } = useMutation<
    Response<GeneralSettings>,
    ErrorResponse,
    GeneralSettingsFormData
  >({
    mutationFn: data =>
      request<GeneralSettingsFormData, GeneralSettings>('general-settings/update', {
        body: data,
        method: 'POST'
      }),
    mutationKey: ['general-settings', 'update'],
    onSuccess: response => {
      // The answer holds what was stored, in the same shape the screen reads.
      // Put it in the cache first: the refetch below is cancelled if the
      // screen closes before it ends (the onboarding step closes at once), and
      // a cancelled fetch puts the old values back.
      queryClient.setQueryData(['general-settings'], response)
      queryClient.invalidateQueries({ queryKey: ['general-settings'] })
    }
  })

  return {
    error,
    isError,
    isUpdatingGeneralSettings: isPending,
    updateGeneralSettings: mutateAsync
  }
}
