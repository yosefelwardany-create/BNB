import { createContext, useContext } from 'react'
import type { HomeAgent, HomeButton, HomeEntry, HomeReply } from '@/api/home'

/** What an entry needs from the page around it. */
export interface HomeTools {
  timezone: string
  agents: HomeAgent[]
  /** An earlier day: it can be read, and nothing in it can be pressed. */
  readOnly: boolean
  /** A question is on its way, so another one waits. */
  asking: boolean
  /** Preview a change, ask a question. Nothing runs on this alone. */
  press: (button: HomeButton) => Promise<void>
  prepare: (tool: string, args: Record<string, unknown>, propertyIds: string[]) => Promise<void>
  keepEntry: (entry: HomeEntry) => Promise<void>
  keepReply: (reply: HomeReply) => Promise<void>
  openDay: (date: string) => void
}

export const HomeContext = createContext<HomeTools | null>(null)

export function useHomeTools(): HomeTools {
  const tools = useContext(HomeContext)
  if (tools === null) throw new Error('Entries are drawn inside the home page.')

  return tools
}
