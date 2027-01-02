# Habitat Home: design

Date: 2 January 2027. Base: `claude/wizardly-clarke-ixyxs2` at `91f6e6a`, later `b53dd23`.

## Why

Opening Habitat should feel like walking into a room where the team has already
been working. Within five seconds an operator knows how the properties are doing,
who needs them, and what to do next, and can run the day from one conversation.

## Goals

- A signed-in homepage: the agents, a short line from each, and a composer that
  works at once. How it looks is under "The look" below.
- One private conversation per person, workspace and workspace day, kept on the
  server. Past days are read-only.
- Three ways to talk: Habitat (everything I may see), one agent, or a chosen
  group of agents.
- Every change goes: preview, confirm, re-check, run, result per property, audit.
- Nothing reaches a guest unless the person explicitly sends a guest message.

## Anti-goals

- Invented activity. An agent is only shown typing, reading or reviewing when a
  record says so.
- A second set of rules. Home calls the services behind the existing screens.
- Claims without evidence: simulated, disconnected or unverified integrations
  are named as such.

## Approaches considered

1. **Extend the Dashboard with a chat box.** Cheapest, but the conversation stays
   a side panel and the day has no history.
2. **Let a language model drive everything with tools.** Flexible, but the live
   model is optional in Habitat, its answers vary, and the five daily questions
   must always work. Rejected as the only road.
3. **A rule-based reader with typed tools; a model only to understand wording and
   to answer open questions.** Chosen. The daily questions never depend on a
   model; a model can pick a tool, never run one, and its choice goes through the
   same validation and confirmation.

## Parts

Backend, `app/Domain/Home`:

| Part | Does |
| --- | --- |
| `HomeDays` | finds or makes today's day in the workspace timezone; history; drafts; last visit |
| `HomeScope` | who the message is for; validated against the person's properties now |
| `HomeReader` | turns the operator's own words into tool calls; asks when unclear |
| `HomeTools` | registry of typed tools, each naming its permission |
| `HomeActions` | preview, confirm, re-check, run, retry, undo, apply elsewhere |
| `HomeAttention` | what needs a person, from live records, stable keys, grouped |
| `HomeRoom` | agents' honest state, brief, what changed since the last visit |
| `HomePresenter` | entries as the screen needs them; hides what the person may no longer see |

Tables (additive only): `home_days`, `home_entries`, `home_drafts`,
`home_actions`, `home_action_targets`.

### Rules

- Every lookup is narrowed to the person's properties and each tool's permission
  is checked on the server, both when asked and when run.
- Guest messages, photos and names are data. Only the operator's typed text is
  read for instructions.
- Guest words and photos are stored in the day by reference and read again each
  time, behind the permission that guards them today. If access goes, so does the
  evidence.
- In agent focus, "here", "this guest" and "turn it off" mean the visible property
  and the selected record. With no clear record Home asks. Naming another
  property asks before widening.
- In a group, each agent answers from its own property only. Habitat adds a
  summary over the chosen properties.
- An action belongs to one person and one day, expires after 30 minutes, and runs
  once however many times Confirm is pressed. At confirmation each target's state
  is read again; a target that changed since the preview is not touched.
- Undo is offered only for settings that can truly be set back, and only while
  the value is still the one Home set. It is itself previewed.
- Imported threads from before go-live never raise an alert.

### The look

Settled with the owner on 2 January 2027, after a first version with a live scene:

- Only Home is drawn this way. Every other page keeps the design it has.
- Plain and quiet: no top bar, no backdrop, no green. The menu is folded to its
  icons, comes out while it is pointed at, and can be kept open in Settings.
- An agent is the logo's robot in the agent's own colour, flat and light. They
  float in a row over the chat: glowing when all is well, flashing orange for
  something to look at, red for something urgent. Pointing at one shows a
  picture of its property.
- The edge of the screen has the colour of the agent being spoken to, or the
  colours of several, blended evenly. Speaking to Habitat, it has none.
- One line from each agent, in its colour. No summary in paragraphs.
- The box starts in the middle and goes to the bottom once somebody writes.
- What needs somebody, the agents and the earlier days open from the left, and
  only when they are asked for.

### Rollout

`HABITAT_HOME` is `on` (default: Home is the homepage), `available` (Dashboard
stays the homepage, Home is in the menu) or `off`. The Dashboard stays at
`/dashboard` in every mode. Read-only client accounts and cleaner-only accounts
keep their own homepages.

## API contract (all under `/api/v1/home`)

`auth/me` gains `home: 'on' | 'available' | 'off'` for the signed-in person.

| Method and path | Body | Returns |
| --- | --- | --- |
| `GET room` | | `{data: HomeRoom}` |
| `POST visit` | | `{data: {ok: true}}`: marks the visit as seen |
| `GET today` | | `{data: HomeDayView}` |
| `GET days` | | `{data: HomeDaySummary[]}`, newest first |
| `GET days/{YYYY-MM-DD}` | | `{data: HomeDayView}` |
| `PUT focus` | `{mode, property_ids, record}` | `{data: HomeFocus}` |
| `PUT drafts` | `{scope_key, body}` | `{data: {scope_key, body, updated_at}}` |
| `POST messages` | `{body, mode, property_ids, record?, client_key}` | `201 {data: HomeEntry[], meta: {day, focus}}` |
| `POST open` | `{attention_key}` | `201 {data: HomeEntry[], meta: {day, focus}}` |
| `POST carry` | `{entry_id}` | `201 {data: HomeEntry[], meta: {day, focus}}` |
| `POST actions` | `{tool, arguments, property_ids, client_key}` | `201 {data: HomeEntry[], meta}`: a preview |
| `POST actions/{id}/confirm` | `{reason?, acknowledged?}` | `{data: HomeEntry}` |
| `POST actions/{id}/cancel` | | `{data: HomeEntry}` |
| `POST actions/{id}/retry` | | `{data: HomeEntry}` |
| `POST actions/{id}/undo` | | `201 {data: HomeEntry[], meta}`: a preview |
| `POST actions/{id}/elsewhere` | `{property_ids}` | `201 {data: HomeEntry[], meta}`: a preview |

Scope keys for drafts: `habitat`, `agent:{property_id}`, `group`.

The TypeScript in `frontend/src/api/home.ts` is the exact shape of every payload.
