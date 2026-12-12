import type { AgentBulkSetting, AgentHubEntry } from '@/api/types'

/**
 * Agents as the hub sends them, for the tests of the multi-select bar, the
 * stage's quick actions, groups and sharing. Invented names and places.
 */
export function agent(overrides: Partial<AgentHubEntry> = {}): AgentHubEntry {
  const none = { count: 0, items: [] }

  return {
    property_id: 'prp_1',
    property: { id: 'prp_1', name: 'Alfama Terrace', city: 'Lisbon', status: 'active' },
    name: 'Alex',
    initial: 'A',
    avatar: null,
    avatar_url: null,
    enabled: true,
    automatic_replies: false,
    auto_send: ['amenity'],
    replies_on_its_own: false,
    auto_reply_blocker: null,
    provider: { key: 'echo', name: 'Echo', is_default: true },
    status: 'drafting_only',
    notable: { held: none, errors: none, handoffs: none, approvals: none, total: 0 },
    inquiry_preapproval: { enabled: false, supported: true, unsupported_reason: null },
    learning: { enabled: false },
    review_replies: { mode: 'off' },
    ...overrides,
  }
}

export const HOSTEX_REASON =
  'This property’s Airbnb inquiries come through Hostex, which cannot pre-approve from Habitat. Answer them on Airbnb.'

/** Alex on Channex, Bea on Hostex, Cy switched off. */
export const TRIO: AgentHubEntry[] = [
  agent(),
  agent({
    property_id: 'prp_2',
    property: { id: 'prp_2', name: 'Baixa Loft', city: 'Lisbon', status: 'active' },
    name: 'Bea',
    initial: 'B',
    inquiry_preapproval: { enabled: false, supported: false, unsupported_reason: HOSTEX_REASON },
    review_replies: { mode: 'draft' },
  }),
  agent({
    property_id: 'prp_3',
    property: { id: 'prp_3', name: 'Graça Studio', city: null, status: 'active' },
    name: 'Cy',
    initial: 'C',
    enabled: false,
    status: 'off',
  }),
]

export const SWITCHES: { key: 'enabled' | 'automatic_guest_replies'; label: string }[] = [
  { key: 'enabled', label: 'The agent itself' },
  { key: 'automatic_guest_replies', label: 'Automatic replies' },
]

export function bulkSettings(overrides: Partial<Record<string, Partial<AgentBulkSetting>>> = {}): AgentBulkSetting[] {
  const all: AgentBulkSetting[] = [
    { key: 'enabled', label: 'The agent itself', kind: 'switch', allowed: true, why_not: null },
    { key: 'automatic_guest_replies', label: 'Automatic replies', kind: 'switch', allowed: true, why_not: null },
    { key: 'inquiry_preapproval', label: 'Auto-approve inquiries', kind: 'switch', allowed: true, why_not: null },
    { key: 'learning', label: 'Learning from finished conversations', kind: 'switch', allowed: true, why_not: null },
    {
      key: 'review_replies',
      label: 'Review replies',
      kind: 'mode',
      modes: [
        { key: 'off', label: 'Off' },
        { key: 'draft', label: 'Draft for approval' },
        { key: 'automatic', label: 'Automatic' },
      ],
      allowed: true,
      why_not: null,
    },
  ]

  return all.map((setting) => ({ ...setting, ...(overrides[setting.key] ?? {}) }))
}
