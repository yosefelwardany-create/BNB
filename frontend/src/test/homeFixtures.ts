import type {
  HomeAction,
  HomeAgent,
  HomeAttention,
  HomeDayView,
  HomeEntry,
  HomeFocus,
  HomeReply,
  HomeRoom,
  HomeSays,
  HomeTarget,
} from '@/api/home'

/**
 * Habitat Home as the server sends it. Invented names and places.
 */

export const TODAY = '2027-01-02'

export const TO_HABITAT: HomeFocus = { mode: 'habitat', property_ids: [], record: null }

export function homeAgent(overrides: Partial<HomeAgent> = {}): HomeAgent {
  return {
    property_id: 'prp_1',
    property_name: 'Alfama Terrace',
    city: 'Lisbon',
    agent_name: 'Alex',
    initial: 'A',
    avatar: null,
    avatar_url: null,
    photo_url: null,
    color: null,
    state: 'on',
    state_label: 'Ready',
    activity: null,
    since: null,
    says: homeSays(),
    needs: 0,
    ...overrides,
  }
}

export function homeSays(overrides: Partial<HomeSays> = {}): HomeSays {
  return { level: 'calm', text: 'All quiet', detail: null, key: null, deadline_at: null, ...overrides }
}

/** One of each: at work, needing a person, and quiet. */
export const ROOM_AGENTS: HomeAgent[] = [
  homeAgent({
    state: 'working',
    activity: 'typing',
    state_label: 'Writing to Maria G.',
    says: homeSays({ level: 'working', text: 'Writing to Maria G.' }),
  }),
  homeAgent({
    property_id: 'prp_2',
    property_name: 'Baixa Loft',
    agent_name: 'Bea',
    initial: 'B',
    state: 'needs_you',
    state_label: 'Kitchen photo needs you',
    says: homeSays({
      level: 'urgent',
      text: 'Kitchen photo still needs review',
      detail: 'The cleaner sent it at 11:20 and nobody has looked.',
      key: 'check:prp_2',
    }),
    needs: 1,
  }),
  homeAgent({
    property_id: 'prp_3',
    property_name: 'Graça Studio',
    agent_name: 'Cy',
    initial: 'C',
    state: 'paused',
    state_label: 'Off',
    says: homeSays({ text: 'Off. You answer the guests here' }),
  }),
]

export function attentionItem(overrides: Partial<HomeAttention> = {}): HomeAttention {
  return {
    key: 'check:prp_2',
    kind: 'unchecked_arrival',
    severity: 'interrupt',
    property_id: 'prp_2',
    property_name: 'Baixa Loft',
    agent_name: 'Bea',
    photo_url: null,
    title: 'Kitchen photo still needs review',
    explanation: 'The cleaner sent it at 11:20 and nobody has looked. The next guest arrives today.',
    deadline_at: null,
    deadline_local: null,
    since: null,
    count: 1,
    href: '/turnovers/photo-checks',
    ...overrides,
  }
}

export function homeRoom(overrides: Partial<HomeRoom> = {}): HomeRoom {
  return {
    workspace: { id: 'org_1', name: 'Demo Hospitality Group', timezone: 'Europe/Lisbon', timezone_label: 'WET' },
    today: TODAY,
    brief: {
      sentence: 'Two guests arrive today, and one apartment still needs you.',
      tone: 'needs_you',
      detail: null,
      glance: { properties: 3, arrivals: 2, departures: 1, staying: 2 },
      slip: null,
    },
    agents: ROOM_AGENTS,
    attention: [],
    since_last_visit: null,
    stale: [],
    live_ai: true,
    generated_at: '2027-01-02T10:00:00+00:00',
    ...overrides,
  }
}

export function homeEntry(overrides: Partial<HomeEntry> = {}): HomeEntry {
  return {
    id: 'ent_1',
    date: TODAY,
    role: 'habitat',
    author: { name: 'Habitat', property_id: null, property_name: null },
    mode: 'habitat',
    properties: [],
    body: 'All is well.',
    blocks: [],
    status: 'done',
    simulated: null,
    action: null,
    reply_to_id: null,
    carried_from: null,
    can_carry: false,
    hidden: null,
    created_at: '2027-01-02T10:00:00+00:00',
    ...overrides,
  }
}

export function operatorEntry(body: string, overrides: Partial<HomeEntry> = {}): HomeEntry {
  return homeEntry({
    id: 'ent_said',
    role: 'operator',
    author: { name: 'Ana Ferreira', property_id: null, property_name: null },
    body,
    ...overrides,
  })
}

/** An agent's own answer, from its own property. */
export function agentEntry(agent: HomeAgent, body: string, overrides: Partial<HomeEntry> = {}): HomeEntry {
  return homeEntry({
    id: `ent_${agent.property_id}`,
    role: 'agent',
    author: { name: agent.agent_name ?? 'Agent', property_id: agent.property_id, property_name: agent.property_name },
    mode: 'agent',
    properties: [{ id: agent.property_id, name: agent.property_name, agent_name: agent.agent_name }],
    body,
    ...overrides,
  })
}

export function homeTarget(overrides: Partial<HomeTarget> = {}): HomeTarget {
  return {
    id: 'tgt_1',
    property_id: 'prp_1',
    property_name: 'Alfama Terrace',
    agent_name: 'Alex',
    record_label: null,
    status: 'ready',
    before: 'Off',
    after: 'Draft for approval',
    reason: null,
    ...overrides,
  }
}

export function homeAction(overrides: Partial<HomeAction> = {}): HomeAction {
  return {
    id: 'act_1',
    tool: 'agent_setting',
    title: 'Review replies: draft for approval',
    effect: 'Each agent writes a reply to a new review and waits for somebody to approve it.',
    status: 'awaiting',
    consequence: 'setting',
    confirm_label: 'Change 1 agent',
    reason_prompt: null,
    acknowledge: null,
    message_preview: null,
    targets: [homeTarget()],
    can_confirm: true,
    can_cancel: true,
    can_retry: false,
    can_undo: false,
    undo_note: null,
    can_apply_elsewhere: false,
    expires_at: '2027-01-02T10:30:00+00:00',
    confirmed_at: null,
    confirmed_by: null,
    ...overrides,
  }
}

export function homeDay(overrides: Partial<HomeDayView> = {}): HomeDayView {
  return {
    date: TODAY,
    is_today: true,
    read_only: false,
    timezone: 'Europe/Lisbon',
    focus: TO_HABITAT,
    drafts: {},
    entries: [],
    ...overrides,
  }
}

export function homeReply(entries: HomeEntry[], focus: HomeFocus = TO_HABITAT, day = TODAY): HomeReply {
  return { data: entries, meta: { day, focus } }
}
