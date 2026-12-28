import { createApi, serverAddress, type Check, type CheckAngle, type Shot } from '../src/lib/api'
import { fixNotes, nextStep, queueAfter } from '../src/lib/checks'

const shot = (status: Shot['status'], findings: Shot['findings'] = []): Shot => ({
  id: 's', angle_id: 'a', status, photo: null, compared_with: null, reason: null, can_recheck: false, findings,
})
const angle = (id: string, now: Shot | null): CheckAngle => ({ id, room: id, name: 'From the door', guidance: null, reference: null, shot: now })
const check = (status: Check['status'], angles: CheckAngle[], over: Partial<Check> = {}): Check => ({
  id: 'c', kind: 'cleaning', status, status_label: '', finished_at: null, property: { id: 'p', name: 'Apartment 33' }, unit: null,
  task: { id: 't', reference: 'TSK-1', status: 'in_progress', checklist_open: [], blocked_reason: null }, angles, ...over,
})
const dirty = { id: 'f', kind: 'cleanliness', note: 'Crumbs', fix: 'Wipe the worktop', location: 'left', status: 'open' } as const

describe('the address of Habitat', () => {
  it.each([
    ['app.example.com', 'https://app.example.com'],
    [' https://App.Example.com/ ', 'https://app.example.com'],
    ['https://app.example.com/api/v1', 'https://app.example.com'],
    ['192.168.1.20:8000', 'http://192.168.1.20:8000'],
    ['http://localhost:8000', 'http://localhost:8000'],
    ['http://app.example.com', null],
    ['not an address', null],
    ['habitat', null],
  ])('%s', (typed, expected) => expect(serverAddress(typed)).toBe(expected))
})

describe('what comes next in a check', () => {
  it('walks through every photo not taken yet', () => {
    expect(nextStep(check('in_progress', [angle('Kitchen', shot('pass')), angle('Bath', null), angle('Hall', shot('retake'))]))).toMatchObject({ queue: ['Bath', 'Hall'], action: 'Continue' })
    expect(queueAfter(['Bath', 'Hall'], 'Bath')).toEqual(['Hall'])
    expect(queueAfter(['Hall'], 'Hall')).toEqual([])
  })

  it('waits for answers before it asks for anything to be fixed', () => {
    expect(nextStep(check('in_progress', [angle('Kitchen', shot('fail')), angle('Bath', shot('checking'))]))).toMatchObject({ tone: 'wait', queue: [] })
    expect(nextStep(check('needs_fix', [angle('Kitchen', shot('fail')), angle('Bath', shot('pass'))]))).toMatchObject({ tone: 'bad', queue: ['Kitchen'] })
  })

  it('says the clean is closed only when it is', () => {
    const passed = [angle('Kitchen', shot('pass'))]
    expect(nextStep(check('passed', passed, { task: { id: 't', reference: 'T', status: 'in_progress', checklist_open: ['1 step is open.'], blocked_reason: null } })).body).toContain('1 step is open.')
    expect(nextStep(check('passed', passed, { task: { id: 't', reference: 'T', status: 'completed', checklist_open: [], blocked_reason: null } })).body).toBe('The clean is closed.')
  })

  it('never calls a photo nobody checked a pass', () => {
    expect(nextStep(check('needs_review', [angle('Kitchen', shot('unchecked'))])).title).toBe('Waiting for a manager')
  })

  it('writes the notes for the cleaner, without the damage', () => {
    const failed = shot('fail', [dirty, { ...dirty, id: 'g', kind: 'damage', note: 'Cracked hob', fix: null }, { ...dirty, id: 'h', fix: 'Old', status: 'dismissed' }])
    expect(fixNotes(check('needs_fix', [angle('Kitchen', failed)]))).toBe('Apartment 33: to fix\n\nKitchen (From the door)\n- Wipe the worktop (left)')
  })
})

describe('asking Habitat', () => {
  const answer = (status: number, body: unknown) => {
    const fetched = jest.fn().mockResolvedValue({ ok: status < 400, status, json: async () => body })
    globalThis.fetch = fetched as unknown as typeof fetch

    return fetched
  }

  it('sends who is asking and for which account', async () => {
    const fetched = answer(200, { data: [], meta: {} })
    await createApi({ server: 'https://h.test', token: 'tok', organizationId: 'org' }).places()
    expect(fetched).toHaveBeenCalledWith('https://h.test/api/v1/photo-checks/places', expect.objectContaining({ headers: expect.objectContaining({ Authorization: 'Bearer tok', 'X-Organization': 'org' }) }))
  })

  it('signs out when the server no longer knows the sign-in', async () => {
    answer(401, { message: 'Unauthenticated.' })
    const onSignedOut = jest.fn()
    await expect(createApi({ server: 'https://h.test', token: 'tok', onSignedOut }).places()).rejects.toMatchObject({ status: 401 })
    expect(onSignedOut).toHaveBeenCalledTimes(1)
  })

  it('shows the reason it was given, and hides server faults', async () => {
    answer(422, { message: 'Invalid.', errors: { photo: ['This photo is blurry.'] } })
    await expect(createApi({ server: 'https://h.test' }).places()).rejects.toThrow('This photo is blurry.')
    answer(500, { message: 'SQLSTATE secret' })
    await expect(createApi({ server: 'https://h.test' }).places()).rejects.toThrow('Habitat could not do that just now')
  })

  it('says so when it cannot be reached', async () => {
    globalThis.fetch = jest.fn().mockRejectedValue(new TypeError('Network request failed')) as unknown as typeof fetch
    await expect(createApi({ server: 'https://h.test' }).places()).rejects.toMatchObject({ status: 0 })
  })
})
