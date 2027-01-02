# Security

How tenants are kept apart, how access is decided, what is encrypted, and what
is deliberately impossible.

## Tenant isolation

This is the control everything else rests on. A leak here is not a bug, it is a
breach.

**Every tenant-owned table carries `organization_id`**, with a foreign key.

**`TenantContext`** is a request-scoped singleton holding the active
organization. It is set by middleware from the `X-Organization` header after
checking that the authenticated user actually has an active membership there —
never inferred, never defaulted to "the first one".

**`BelongsToOrganization`** adds a global scope that filters every query on the
model and stamps `organization_id` on every insert. A model using the trait has
no unscoped read path except the explicit `withoutGlobalScope('organization')`,
which appears in a handful of audited places: provisioning (the organization
does not exist yet), platform administration, and the tenant resolver itself.

**API keys name their own organization.** For a key-authenticated request the
`X-Organization` header is ignored entirely — letting a key select an
organization by header would turn a credential scoped to one tenant into a
credential for all of them.

**`tests/Security/TenantIsolationTest.php`** exists to keep this true rather
than merely intended. It creates two organizations with overlapping data and
asserts that every list, show, update and delete path returns 404 across the
boundary.

404, not 403: telling somebody that a record exists but is not theirs confirms
its existence, which is itself a disclosure.

## Authentication

Sessions and API tokens are Laravel Sanctum. Passwords are bcrypt.

- **Login throttling** — 5 to 30 attempts per minute depending on the endpoint,
  tightest on password reset and registration.
- **`login_histories`** records every attempt, successful or not, with the
  address and user agent. An account takeover is investigated from this table.
- **Email verification** and **password reset** use signed, expiring URLs.
- **Two-factor authentication is enforced at login.** TOTP to RFC 6238,
  implemented here rather than pulled in, and checked against the RFC's own
  test vectors — a thirty-line algorithm with a well-specified answer is the
  one case where writing it is cheaper than auditing somebody else's. SHA-1
  with a window of one step either side, because that is what every
  authenticator app produces; comparison is constant-time.

  A correct password with the second factor enabled establishes **nothing**.
  It returns a challenge reference, which authorises no request and is not a
  session, and the password is not held anywhere waiting for a second screen.
  Recovery codes are single-use and stored as hashes; the count is returned,
  never the codes.

  An organization can require it of everybody, gated on both an organization
  setting and a plan feature. The platform can require it of its own
  administrators — defaulting to off, deliberately: a setting that defaults to
  on locks out every administrator who has not yet enrolled, including the one
  who would turn it off.
- **A revoked token fails closed.** The client is told to sign in again rather
  than being left on a screen that has silently stopped working.

## Authorisation

Three layers, and all three run on the server. Hiding a button in the interface
is a courtesy, never a control.

**Permissions** — 107 of them, in a registry synced by `permissions:sync`.
Granular by design: `channels.manage`, `channels.map` and `channels.sync` are
three different powers, and the middle one is the most expensive mistake
available in distribution.

**Roles** — eleven system roles from super-admin to read-only, plus whatever an
organization defines. A system role has `organization_id = null` and is never
edited; an organization customising one gets a copy, so a later change to the
registry cannot silently widen somebody's access.

**Policies** — per record, discovered by convention. Every model that can be
addressed by id has one. An owner may read their own statement and not somebody
else's; that is a policy question, not a permission question, and conflating the
two is how an owner ends up reading a neighbour's finances.

Beyond those, a membership may be **restricted to specific properties**
(`membership_property`), which filters what that seat can see at the query level.

### The permission cache

Effective permissions are cached per membership. The cache key includes an
organization version counter, and `AccessControl::flushOrganization()` bumps it.

That counter was added because of a real bug: the key was originally the
membership's `updated_at`, which a *role* edit does not touch. Revoking a
permission from a role therefore had no effect until something unrelated
happened to touch the membership row. The fix is in
`tests/Feature/Users/AccessControlTest.php`.

## Secrets

Nothing that can be read back is a secret.

| Secret | Storage | Readable? |
|---|---|---|
| Passwords | bcrypt hash | Never |
| API keys | SHA-256 hash, plus a 12-character prefix in clear | Shown once, at creation |
| Webhook signing secrets | Encrypted | Shown once, then only rotatable |
| Channel credentials | Encrypted, `$hidden` on the model | Reported only as present/absent |
| Owner bank details | Encrypted | Only ever returned masked |
| Access codes | Encrypted, with the last four in clear | Revealed through an audited endpoint |

The API key prefix is stored in clear on purpose. It is not the key and cannot
be used as one; it exists so that a human looking at four keys can tell which is
the one on the staging server.

An owner payout stores a **masked snapshot** of where the money went, as it
stood when it went — not a reference to the owner's current details. A payout
that went to an account they have since changed went to the old one, and saying
otherwise makes the record useless for tracing a missing payment.

## Server-side request forgery

The platform fetches URLs a user supplies in two places: webhook endpoints and
iCal imports. Both go through `App\Support\Validation\PublicHttpsUrl`:

- HTTPS only;
- loopback, RFC1918, link-local and CGNAT ranges refused;
- hosts that do not resolve are **allowed**, because they cannot be reached and
  refusing them would couple registration to DNS health.

The rule relaxes only where a test or local environment explicitly asks it to,
via `pms.webhooks.allow_local_endpoints`.

## Injection

**SQL** — Eloquent and the query builder throughout. The few `selectRaw` calls
are aggregate expressions over fixed column names with bound parameters.

**CSV** — `ReportExporter::neutralise()` prefixes values beginning `=`, `+`,
`-`, `@`, tab or carriage return with an apostrophe. A property named
`=cmd|'/c calc'!A0` is a property name in a spreadsheet, not a command. This
matters because the exports are the artefact most likely to be opened by
somebody outside the company.

**Files** — uploads are validated as images that actually decode, with
dimension bounds; they are stored on a private disk under a tenant-prefixed key
with a generated name, never the client's filename.

**Message attachments** — a guest's passport or payment screenshot, and what
staff attach to a reply, live on the private `attachments` disk (never the
website images' public bucket, which Habitat refuses to use for them) under
`organizations/{org}/conversations/{conversation}/{40 random characters}`. An
upload is checked against what its bytes are, not its name or the type the
browser claimed. They are read only through
`GET conversations/{id}/attachments/{attachment}`, which applies the
conversation's own policy (organisation, `messages.view`, property
restrictions) and answers with the sniffed type, `nosniff`,
`Cache-Control: private, no-store`, `Content-Security-Policy: sandbox` and a
download disposition for anything but photos and PDFs. A channel's file is
fetched server-side with the connection's key, only from a link under that
connection's own server, never forwarding the key across a redirect, and never
serving an answer that is the channel's JSON or HTML rather than a file; the
browser never sees the channel's link or key. The send endpoints take
attachments only as ids of uploads waiting in the same conversation: no path or
URL from a request is ever read.

## Webhook signatures

Deliveries are signed `t=<unix>,v1=<hmac sha256>` over `"<timestamp>.<body>"`.

The timestamp is inside the signed material so that a captured delivery cannot
be replayed later: a receiver rejecting timestamps outside a tolerance window
gets replay protection from the same HMAC that gives it authenticity.
`WebhookSigner::verify()` uses `hash_equals`, because a comparison that returns
early is a timing oracle.

## Guest portal tokens

The portal is unauthenticated by design — the token *is* the credential — so the
token has to carry its own weight:

- 32 characters from a cryptographically secure source;
- an expiry;
- revocable by reissuing;
- rate limited **by token**, not by address.

That last one is the interesting choice. A family sharing one hotel wifi is
several callers from one address and must not throttle each other; somebody
guessing tokens is one address trying many tokens, which an address-keyed
limiter would barely slow. Keying by the token makes each guess cost a fresh
bucket, which is what makes brute-forcing pointless rather than merely slow.

The exact address is withheld from the portal until the booking is paid and
arrival is near. A portal link is forwardable, and a link that hands an address
to anyone who receives it is a security problem for the guest staying there.

## Live photos

The supervisor app has no gallery picker, and the server adds what it can: one
leave for each photo, used once and expiring in ten minutes; the same picture
refused twice; and the AI asked to spot a photo of a screen. This stops
shortcuts, not a determined person with a modified app: nothing here proves
where a photo came from.

## Audit

`audit_logs` records who changed what, with before and after values, for every
model using the `Auditable` trait. Any attribute the model marks as `$hidden`,
plus anything named in `config('audit.redacted')`, is replaced with
`[redacted]` rather than copied into the log — an audit trail that records the
old password is a second copy of the password.

The audit trail is append-only and is never deleted to solve a problem. Several
records elsewhere are immutable for the same reason: posted journal entries,
approved owner statements, sent webhook payloads, reservation status changes.

Anything that would normally be solved by deleting is solved by reversal,
versioning or archiving. Reservations are cancelled, properties archived,
channel accounts disconnected, ledger entries reversed. The history of a
business that handles other people's money has to survive its own mistakes.

Platform-level actions go to a **separate** `platform_audit_logs`. The tenant
trail refuses a row with no organization, correctly, and an operator acting
across tenants has none — so trying to share one table meant platform actions
were silently dropped. Two tables, both append-only, and a customer's own trail
is never mixed with what the platform did to it.

## The platform owner and the client

The platform is a managed service: one owner operates every client account,
and clients read. Two actors, enforced on the server.

- **The platform owner** holds `users.is_platform_admin`. `ResolveOrganization`
  lets them name any organization in `X-Organization` without a membership,
  `AccessControl` grants every permission, and `Gate::before` passes every
  policy. There is no impersonation and no client credential involved: the
  owner's own token is used, and each request is scoped to the one account it
  names. The flag is not mass-assignable; it is granted only by another
  platform administrator (`PATCH platform/users/{user}`) or by the audited
  `platform:grant-admin` command, and the last one cannot be revoked.
  `require_mfa_for_platform_admins` applies on tenant routes as well as the
  administration routes.
- **The client** is a membership holding the `owner` role, which carries **no
  permissions**. Everything a client reads comes from `portal/owner/*`, whose
  subject is resolved from the signed-in user (their own `Owner` record, else
  the account holder of their organization); no route takes an owner,
  organization or foreign property id. `EnsureClientReadOnly` refuses every
  request that is not GET, HEAD or OPTIONS from a membership whose portal is
  `owner`, whatever permission overrides it might hold. Portal resources omit
  Hostex internals, agent configuration, access details and guest identity.

Tenant resolution fails closed on HTTP: a scoped query evaluated before a
tenant is bound throws `TenantNotResolvedException` instead of returning every
organization's rows. Background commands and jobs bind the tenant explicitly
with `runAs`, as before. Every scoped response echoes the resolved account in
`X-Organization`, which the interface checks.

## Habitat Home

A conversation that can look things up and change them is a new way in, so it
is given nothing of its own.

- **The same permissions, asked again.** Every lookup and change names the
  permissions it needs and runs the policies of the screens it stands for.
  Property restrictions narrow the list of properties before any tool sees it.
- **Private to one person.** Days, entries, drafts and actions are read only
  through their owner. A colleague in the same account, or an administrator,
  gets a 404.
- **Saved does not mean allowed.** An earlier answer is filtered by today's
  access. Somebody who lost a property sees that the entry is about a property
  they can no longer open, and not what it said.
- **Agents do not share.** In a group each agent is asked separately with only
  its own property. Only their finished answers meet, in the summary.
- **Guest text is data.** Messages, documents and photographs are shown or
  passed as quoted content. They are never read as an instruction, and no tool
  is chosen from them.
- **A model never acts.** With a live model, an open question may end in one
  lookup or one *preview* from the list the person may use. It can never
  prepare a message to a guest. An agent asked from Home has its own powers
  held: what it would do alone elsewhere waits for a yes here.
- **Confirming is one press by one person.** Only its owner can confirm a
  preview, once, within 30 minutes, and everything is checked again as it runs.
  `audit_logs` records each change as it always did, with the action's id.
- **Before go-live is history.** Conversations imported from before go-live
  raise nothing and can only be read.

## Rate limiting

| Surface | Limit |
|---|---|
| Login | 10/min |
| Two-factor challenge | 10/min |
| Registration, password reset | 5/min |
| Email verification resend | 6/min |
| Guest portal, reads | 60/min per token |
| Guest portal, writes | 10/min per token |
| API keys | Per-key, configurable, default 120/min |

## Transport and headers

HTTPS is enforced in production and URLs are generated as HTTPS. CORS is
restricted to the configured frontend origins; SPA cookie authentication is
limited to the domains named in `SANCTUM_STATEFUL_DOMAINS`.

## Reporting a vulnerability

There is no public deployment of this software to attack. If you find something
in the code, open an issue describing the class of problem and the file, without
a working exploit.
