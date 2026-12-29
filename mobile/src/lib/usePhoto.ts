import { useMutation, useQueryClient } from '@tanstack/react-query'
import { useRef } from 'react'
import { ApiError, type Shot } from './api'
import type { Pose } from './pose'
import { useSigned } from './session'

type Target = { mode: 'check'; checkId: string; angleId: string } | { mode: 'reference'; standardId: string; angleId: string }

/** A photo just taken, and how the phone was held for it, if known. */
export interface Taken {
  uri: string
  pose: Pose | null
}

/**
 * Sends one live photo. A photo for a check needs the server's leave first,
 * asked for when the camera opens: it is good for one photo and ten minutes.
 * Answers what to say when the photo cannot be used, or null once accepted.
 */
export function usePhoto(target: Target) {
  const { api } = useSigned()
  const queries = useQueryClient()
  const leave = useRef<Promise<Shot> | null>(null)

  const ask = () => {
    if (target.mode === 'check' && leave.current === null) {
      leave.current = api.requestShot(target.checkId, target.angleId)
      leave.current.catch(() => {
        leave.current = null
      })
    }

    return leave.current
  }

  const send = useMutation({
    mutationFn: async ({ uri, pose }: Taken): Promise<string | null> => {
      if (target.mode === 'reference') {
        await api.sendReference(target.angleId, uri, pose)

        return null
      }
      const shot = await ask()
      if (shot === null) return null

      let answer: Shot
      try {
        answer = await api.sendShot(shot.id, uri)
      } catch (error) {
        // A lost connection may be tried again with the same leave; a
        // refusal has used it up.
        if (error instanceof ApiError && error.status > 0 && error.status < 500) leave.current = null
        throw error
      }
      leave.current = null

      return answer.status === 'retake' ? (answer.reason ?? 'This photo cannot be used. Take it again.') : null
    },
    onSuccess: (problem) => {
      if (problem !== null) return
      const key = target.mode === 'check' ? ['check', target.checkId] : ['standard', target.standardId]
      void queries.invalidateQueries({ queryKey: key })
      void queries.invalidateQueries({ queryKey: ['places'] })
    },
  })

  return { ask, send }
}
