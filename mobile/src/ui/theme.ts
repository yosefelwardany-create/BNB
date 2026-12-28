/** Habitat's colours, from frontend/src/styles/tokens.css (light theme). */
export const colour = {
  forest: '#1e271b',
  forestLine: '#373f33',
  lime: '#c9d64b',
  paper: '#eef1e6',
  card: '#ffffff',
  line: '#c9cebb',
  text: '#1e271b',
  muted: '#5a6452',
  onForest: '#e7ecdd',
  onForestMuted: '#b3bda5',
  good: '#1b6b3a',
  goodSoft: '#dff2e4',
  bad: '#a8243a',
  badSoft: '#fbe4e7',
  wait: '#7a5200',
  waitSoft: '#fbeed2',
  plain: '#44513d',
  plainSoft: '#e8ecdd',
} as const

export type Tone = 'good' | 'bad' | 'wait' | 'plain'

export const TONES: Record<Tone, { ink: string; soft: string }> = {
  good: { ink: colour.good, soft: colour.goodSoft },
  bad: { ink: colour.bad, soft: colour.badSoft },
  wait: { ink: colour.wait, soft: colour.waitSoft },
  plain: { ink: colour.plain, soft: colour.plainSoft },
}
