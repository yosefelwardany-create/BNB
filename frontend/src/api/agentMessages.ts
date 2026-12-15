/**
 * The agents' activity log: messages each agent sent, per day, and each one
 * with what it was answering. Read-only; see `GET agents/sent-messages`.
 */

/** What a message was answering: the other side's message, or the event that sent it. */
export interface AgentMessageContext {
  kind: 'message' | 'event'
  text: string
  at: string | null
}

export interface AgentSentMessage {
  id: string
  sent_at: string | null
  property: { id: string; name: string } | null
  /** What its operator calls the agent; null until somebody names it. */
  agent_name: string | null
  conversation: { id: string; title: string; participant_type: string; url: string } | null
  preview: string
  /** `simulated`: written, but nothing left Habitat. */
  delivery: 'sent' | 'simulated' | 'failed'
  /** On its own, a person sent its draft, or an approved proposal sent it. */
  how: 'on_its_own' | 'approved' | 'action'
  approved_by: string | null
  answering: AgentMessageContext | null
}

export interface AgentSentMessagesDay {
  /** A calendar day on the account's clock, YYYY-MM-DD. */
  date: string
  total: number
  /** Property id to count; agents that sent nothing that day are absent. */
  by_agent: Record<string, number>
}

export interface AgentSentMessagesAgent {
  property_id: string
  property_name: string
  agent_name: string | null
  total: number
}

export interface AgentSentMessagesResponse {
  data: AgentSentMessage[]
  meta: {
    from: string
    to: string
    timezone: string
    total: number
    current_page: number
    last_page: number
    per_page: number
    days: AgentSentMessagesDay[]
    agents: AgentSentMessagesAgent[]
  }
}
