# Integrations

The single most important thing in this document: **nothing here pretends a
real integration is active when it is not.**

No commercial partner agreements exist for this platform, and no third-party API
credentials ship with it. Rather than stub out the integration points and leave
buttons that do nothing, every one of them is a proper provider abstraction with
a working local implementation behind it. The whole path — request, response,
error handling, retry, ledger posting, audit trail — runs for real against a
local stand-in.

And every one of those stand-ins says so, in a field the API returns and the
interface displays.

## The pattern

Each integration point is a contract in `app/Domain/Integrations/Contracts/`,
with implementations in `Providers/` and a registry in `Registries/`:

```
ChannelAdapterInterface   → DirectBookingAdapter, IcalChannelAdapter, SimulatedOtaAdapter
PaymentProviderInterface  → MockPaymentProvider
LockProviderInterface     → MockLockProvider
MessageTransportInterface → EmailTransport, LocalTransport
AIProviderInterface       → EchoAIProvider, NullAIProvider
StorageDriverInterface    → Laravel's filesystem disks
```

Every contract declares two methods that exist solely for honesty:

```php
public function isLive(): bool;
public function simulationReason(): ?string;
```

`simulationReason()` is written for a human and says what is missing and how to
fix it — "the mailer is set to `log`, which records messages instead of sending
them; set `MAIL_MAILER` to a real transport" — not "not implemented".

Adding a real provider means writing one class, registering it, and setting an
environment variable. No calling code changes, because no calling code knows
which provider it has.

## Channels

`ChannelAdapterRegistry::KNOWN_CHANNELS` lists what the platform can connect to:
Airbnb, Booking.com, Vrbo, Expedia, Google Vacation Rentals, iCal feeds and
direct bookings.

| Channel | Adapter | Live? |
|---|---|---|
| Direct | `DirectBookingAdapter` | Yes — our own booking engine, no external system |
| iCal | `IcalChannelAdapter` | Yes — a real fetch and parse of a real URL |
| **Hostex** | `HostexChannelAdapter` | **Yes** — see below |
| Airbnb, Booking.com, Vrbo, Expedia, Google | `SimulatedOtaAdapter` | **No** |

`GET /api/v1/channels/available` returns this, per channel, and is deliberately
not filtered down to the live ones. An operator choosing a channel is entitled
to know that connecting Airbnb here exercises the whole synchronisation path
against a local simulation rather than against Airbnb. The Channels screen shows
a **Simulated** chip on the connection itself, with the reason underneath.

The simulated adapter is not a no-op. It keeps state, accepts and rejects rate
pushes, produces reservations to import, and fails in the ways a real channel
fails — so the synchronisation logic, the dirty-flag handling, the retry
policy and the error surfaces are all genuinely exercised. Every `sync_jobs` row
it produces carries `is_simulated = true`, and the sync health endpoint reports
simulated counts separately from real ones.

Two commercial facts are modelled per account and matter more than the adapter:

- **`collects_payment`** — whether the channel takes the guest's money. Airbnb
  does and remits later, so a booking from there is a receivable; Booking.com's
  usual model is that the guest pays the property and the channel invoices its
  commission. Getting this wrong misstates the bank balance by every booking
  that channel sends.
- **`commission_basis_points`** — integer basis points, not a percentage, so a
  commission cannot drift by a rounding.

### Channex: Airbnb inquiries, requests and webhooks

Channex relays Airbnb's three kinds of request as live-feed events: an
**inquiry** (a guest asking about dates), a **request to book**, and a
guest's **change request** on a confirmed booking. Habitat subscribes to
Channex's `inquiry`, `reservation_request` and `alteration_request` webhooks
alongside `booking`, `message` and `message_thread_booking_assigned`, and to
`review` and `updated_review`, which read that review from Channex at once
(the hourly reviews stage catches anything a webhook missed).

- **Answering an inquiry from Habitat.** On an inquiry's thread, a person
  with `messages.send` can **Pre-approve** the guest or **Send special
  offer**, each only after a confirmation dialog. Both call
  `POST live_feed/{event_id}/resolve` with
  `{"resolution":{"type":"preapproval","block_instant_booking":true}}` or
  `{"resolution":{"type":"special_offer","total_price":450}}`, where the
  price is the whole stay (nights and cleaning, not taxes) as a whole number
  in the listing's currency. Channex has **no decline** (an unanswered
  inquiry lapses) and an offer **cannot be withdrawn or changed**; the
  dialog says so. What was sent, by whom and when is kept on the inquiry
  only after Channex accepts it; a refusal is shown and nothing is recorded.
  An inquiry known only from its thread's system line has no live-feed event
  id and must be answered on Airbnb. The inquiry card shows until the guest
  is pre-approved; **Special offer** is in the thread header's actions.
- **The agent may pre-approve**, per property, only where a person switched
  "Let the agent pre-approve inquiries" on (Agents page, off by default;
  who and when are recorded in `settings.agent.auto_preapprove_*`), with the
  agent itself on. It pre-approves only Channex inquiries that arrived after
  the switch and after go-live, never sends a special offer, and leaves for
  a person (with why, in the card, the agent's activity and the bell) any
  inquiry whose nights Habitat's calendar cannot sell (booked, blocked,
  closed, minimum or maximum stay, guests). One answer per inquiry, under a
  lock and a row claim. Hostex cannot pre-approve, so the switch stays off
  and says so for a Hostex property.
- An inquiry is imported from its webhook at once (status Inquiry or
  Pre-approved), then its conversation is read. The five-minute pull also
  reads the live feed, newest first, and reads past the first page of 50
  while the page is full of inquiries not seen here yet (at most ten pages).
- The payout of an inquiry is read from `payout_amount` (live feed) or
  `expected_payout_amount_accurate` (the thread's system line).
- A thread whose room cannot be named (several rooms linked from the
  Channex property, no readable live-feed event, no room in the system
  line) is no longer dropped. It is kept on its property with a
  "Which room is this about?" line, handed to a person (Needs help, one
  notification), and not answered by the bot until a room is chosen. A
  later pull that can place it puts it on its room. Threads for a Channex
  property not linked here are still counted as `unmapped_threads`.
- New threads quiet for 60 days or more are history and are not imported;
  the pull reports how many (`quiet_threads_skipped`).
- Before go-live nothing changes: older threads are shown, never answered,
  flagged or notified.
- "Why no bot reply?" on a conversation names the first thing that stopped
  the bot, read the way the reply path reads it. It changes no setting.
- **Paused for one guest.** While a thread has an open hand-off, or is
  flagged Review risk, Complaint or Money claim, or a person paused it by
  hand, the agent still drafts but holds its reply (the held-draft card
  offers Send, Edit, Discard). The bar under the thread's header says why
  and since when. "Let the agent answer this guest again" (needs
  `properties.update` for the property) lifts the reasons standing then; a
  new hand-off or newly flagged words pause it again. "Pause the agent for
  this guest" needs `messages.send`. No property setting changes.

### "Open on Airbnb" from a guest or a thread

Guests and Airbnb threads carry an **Open on Airbnb** link, worked out when
the thread is imported and kept in the conversation's metadata
(`airbnb_link`), and labelled with what it opens:

- **Airbnb conversation**, `https://www.airbnb.com/hosting/inbox/folder/all/thread/{id}`,
  only when a thread brings Airbnb's own thread id. Channex documents no
  such field on a message thread; Habitat reads one from the thread's meta
  if it is ever there, and otherwise does not guess.
- **Airbnb reservation**, `https://www.airbnb.com/hosting/reservations/details/{code}`,
  by the booking's Airbnb confirmation code (`ota_reservation_code`).
- **Airbnb inbox**, for an inquiry with no booking and so no code.

**Message guest** always opens the guest's thread in Habitat's own inbox,
opening one if the guest has none yet.

### Channex: adjusting a booking, its history and guests' change requests

"Adjust reservation" (on a booking in Reservations, and from its thread in
the Inbox) works out a change to an Airbnb booking: new dates, guests or a
price. It never changes the booking itself and never places anything on
Airbnb by itself.

- **Booked nightly rate.** (total − cleaning − other fees − taxes) ÷ nights,
  or the nightly prices (`reservation_nights`) ÷ nights where they are stored
  and differ, with the working shown as a sentence
  ("(1,240.00 − 120.00 cleaning − 35.00 fees) ÷ 7 nights = 155.00"). Rounded
  half up to the currency's minor unit, in the booking's currency
  (`BookedRate`). The **Airbnb payout** is the payout the channel reported,
  else the latest Channex revision's `amount − ota_commission`, else the
  total less the commission recorded here, else "not stored".
- **Live price.** As staff pick dates or type a price, the new total, the
  difference and the new nightly rate are worked out in the browser with the
  same maths; the server (`POST …/adjustments/preview`) is the source of
  truth when the adjustment is saved. Only new dates or guests keep the
  booked nightly rate; a new total gives the nightly rate; a new nightly
  rate gives the total. Cleaning, fees and taxes are carried over.
- **History.** `reservation_revisions` keeps the booking as it was each
  time Channex changed it: the date of the change, old and new dates,
  guests, total and nightly rate, the payout, and who or what changed it
  ("Airbnb, through Channex", with "the change proposed in Habitat by …" or
  "the guest's change request, accepted in Habitat by …" when one of those
  explains it). The importer writes the row before it applies a
  modification, idempotent on Channex's revision id. Opening the screen
  reads `booking_revisions?filter[booking_id]=…` for that booking at most
  once every 10 minutes and stores what is missing. The importer still
  updates the booking in place exactly as before; Channex's booking id is
  now also kept in `source_metadata.channex_booking_id`. A booking that did
  not come through Channex shows only what Habitat recorded, and says so.
- **Sending a change: not supported by Channex.** Channex documents no
  host-initiated alteration (only a guest's `alteration_request`, which the
  host resolves), so Habitat cannot place a change request on Airbnb. The
  adjustment is saved as a draft or as proposed (`reservation_adjustments`);
  "Request change on Airbnb" copies the exact numbers and opens
  `https://www.airbnb.com/hosting/reservations/details/{confirmation code}`,
  where the host sends the change request, and Airbnb sends it to the guest.
  When the confirmation code is not stored, the screen says so instead of
  linking. Staff may then post a courteous message in the guest's Channex
  thread saying a change request is coming and what it contains: the text is
  shown in a confirmation dialog, can be edited, and goes only when a person
  with `messages.send` confirms it, through the inbox's ordinary send path.
  The UI says "Airbnb sends the change request to the guest; Habitat cannot
  place it for you." For a booking that is not an Airbnb booking through
  Channex (Hostex, Booking.com, direct, …) it says "Sending a change request
  is not supported for this channel" and keeps the draft and the
  copy-numbers fallback. Staff record the guest's answer on Airbnb
  themselves (Accepted, Declined, Withdrawn); a later Channex revision with
  the proposed dates marks it accepted.
- **A guest's change request.** The `alteration_request` webhook (or, when
  the webhook does not name its event, the live feed) records the request in
  `reservation_alteration_requests`, once per live-feed event, on its
  booking and conversation, with the dates, guests and price asked for,
  pending. The bookings import also reads
  `live_feed?filter[event]=alteration_request` so a missed webhook is still
  recorded. Staff holding `messages.view` get one notification; one from
  before go-live is kept as history and not notified. The thread and the
  booking show it with **Accept** and **Decline**: each asks for
  confirmation, then calls `POST live_feed/{id}/resolve` with
  `{"resolution": {"accept": "accept"}}` or `"decline"`, and needs
  `reservations.update` and `messages.send`. A Channex error is shown and the
  request stays pending; otherwise who answered and when is recorded.
  Nothing is ever resolved automatically. One answered on Airbnb or in
  Channex is closed here when the feed says so. A request that did not come
  through Channex can only be answered on Airbnb.

### Hostex

The one OTA path that genuinely reaches a guest. Every direct OTA adapter here
simulates, because Airbnb, Booking.com and Vrbo each require a signed partner
agreement before their APIs can be used; Hostex already holds those, so a message
sent through this adapter arrives in a guest's Airbnb inbox.

Per **company**, not per platform. Each organization connects its own Hostex
account with its own token, stored in the account's `encrypted:array` credentials
column, and `HostexMultiTenancyTest` covers the isolation — including that one
company's webhook secret does not open another's endpoint.

**One rule shapes the client.** Hostex answers errors with **HTTP 200 and an
`error_code` in the body**, rate limiting included. A client written the usual way
reads 200, calls it done, and loses a guest's reply without anybody noticing. So
`HostexClient` treats success as *2xx **and** no error code in the body*, and a
429 inside a 200 is a retryable failure with its `Retry-After` honoured.

**Mapping is never guessed.** The mapping decides which calendar a booking lands
on: a wrong one double-books a property and empties another, and nobody finds out
until a guest is at the door. Exactly one unambiguous name match links; two
candidates is not a near miss to break by ordering, it is where a person chooses.
Everything else imports visibly unmapped, and re-running never moves a mapping
somebody made.

```
php artisan hostex:probe --account=...     # what the real API returns, field by field
```

The field names are read defensively with fallbacks, because this container cannot
reach `api-doc.hostex.io` to confirm them. `hostex:probe` is how they get corrected
against a real account rather than assumed.

### Connecting a channel has to actually bring data in

Every piece of this existed before and nothing called any of it. The scheduler
named `channels:poll`, which was never written; `ChannelListingImporter::importFor`
had no caller, partly because `channel_listings.listing_id` was `NOT NULL` and so
forbade the unmapped row its own result needed. A connection produced a row in a
table and no data, which is the worst kind of integration: it looks connected.

`ChannelPuller` is that caller.

```
php artisan channels:pull [--account=...] [--full]
```

Hourly on the schedule, across every tenant, each account inside its own.
**Listings, then reservations, then messages** — the order is the design: a booking
arrives naming a listing and the mapping is what says which of ours that is, so
pulling bookings first produces a log full of unmapped-listing warnings and no
bookings. Threads come last because a thread attaches to a booking where there is
one.

Three properties worth knowing:

- **A failing stage does not end the pull.** A channel that cannot serve its inbox
  still served the bookings. Each stage reports its own failure and whether it is
  worth retrying — the difference between a rate limit and a revoked token.
- **`last_synced_at` is set to when the pull *started*.** Anything that changed
  while it was running is picked up next time rather than skipped as already seen.
  An incremental pull then reaches back one extra day, because a channel's
  `changed_at` clock and ours are not the same clock.
- **Skipped and empty are kept apart.** A connection with messages switched off
  reports *not set to import messages*, not zero — the two look the same in a count
  and are nothing alike on a screen claiming the inbox is empty.

`POST /api/v1/channels/{account}/pull` is the same thing on demand, which is what
an operator wants immediately after connecting rather than an hour later. The
Channels screen has **Pull now** beside **Push now**, and reports what each stage
found.

Pulling does not push. Availability and rates go out through `ChannelSynchroniser`,
which has its own dirty tracking and backoff; running both from one place would
mean a slow pull delaying every price change.

### Reviews

Guests' reviews come in through the import's **`reviews` stage**, hourly
(`ImportCadence::INTERVALS['reviews']`), for every adapter that declares
`CAPABILITY_REVIEWS` — Channex and Hostex today. `ChannelReviewImporter` does the
work, for the stage and for anything that wants one property's or one review's
reviews now. Only the properties chosen under **Which properties** on the
Reviews screen are imported (none chosen is every property); the choice is kept
per account in `review_preferences`.

**Channex.** Reviews come from Channex's Reviews API, which only answers for a
property with Channex's **Messages & Reviews** app installed (Channex, under
Applications). Without it Channex answers 403: the stage is reported as
*skipped*, naming the app, and the rest of the pull stands; where only some
properties lack it, those are named in the stage's `issues` and the others
still come in. The endpoints used:

| Request | Used for |
|---|---|
| `GET /reviews?filter[property_id]=…&order[received_at]=desc&pagination[page]=…&pagination[limit]=100` | The hourly read, one Channex property at a time, newest first, back to a month before the last pull |
| `GET /reviews/:id` | One review a webhook names, and the check before every reply |
| `POST /reviews/:id/reply` with `{"reply": {"reply": "…"}}` | Posting the host's reply |

Channex scores out of ten (`overall_score`; decimals are kept in
`reviews.rating_value`, so Booking.com's 8.8 stays 8.8) with category `scores`.
A review is placed on its booking through `ota_reservation_id` (the OTA's code
the booking was imported under), or else on the property its Channex property is
linked to. `is_replied` with `reply` becomes the response. Dedupe is on the
channel's review id. Channex's documentation does not spell out the list
endpoint's filter and paging parameters, so each row is also checked for the
property it belongs to.

**Airbnb hides a review until the host has reviewed the guest.** Channex marks
those `is_hidden`. They are stored (`reviews.hidden_on_channel`), shown as
*Hidden on Airbnb until you review the guest*, and nothing here replies to one,
by hand or by the bot. The host's review of the guest
(`POST /reviews/:id/guest_review`) is **not** sent from Habitat; it is done on
Airbnb.

**Replies go to the channel, once.** `ReviewService::respond()` posts through
the adapter's `replyToReview()` (`CAPABILITY_REVIEW_REPLIES`) and marks the
review responded only after the channel accepts. A refusal is kept with the
channel's reason (`reply_status` *failed*, `reply_error`) and may be tried
again. A second reply, a reply while one is posting, and a reply to a review
the channel already shows a reply on are refused before anything is sent; the
Channex adapter reads the review first and refuses if Channex says it is hidden
or already replied.

**Channels that cannot post replies:** Hostex (no reply endpoint is used),
iCal, direct bookings and the simulated OTA adapters. A reply to one of their
reviews is saved in Habitat only, and the screen says so in the channel's
name: *Saved here only, not on Airbnb*.

**The bot.** Each property is *Off* (the default; only a person with
`reviews.auto_reply` turns it on), *Draft for approval* or *Automatic*, and only
reviews left after it was switched on are answered. In Automatic the bot posts
on its own only when nothing about the stay looks wrong (`ReviewIssues`): a
score below 4.5/5 or 9/10; wording read as negative or a complaint (the
configured AI's `analyseReview()` and the inbox's complaint word lists); a
conversation handed to a person, or a bot reply held or failed; a `money_claim`
or `complaint` topic; a refund, a cancellation by the host, or a booking or
conversation tagged *incident* (staff notes have no incident flag of their
own). Anything else waits as an agent proposal (`reply_to_review`) with the
reasons on it, and the people who can reply to reviews are notified. Approving
posts exactly the text shown. With no live AI the draft is a plain template and
always waits.

**Webhooks.** `App\Domain\Reviews\Jobs\ImportChannelReviews($channelAccountId,
$externalReviewId = null, $externalPropertyId = null)` brings one review, one
Channex property's reviews, or a connection's reviews in now. It is what a
Channex `review` or `updated_review` webhook should dispatch, with the review id
from `payload.id` and Channex's `property_id`.

## Payments

`MockPaymentProvider` is the only provider, and `isLive()` is false.

It is a working payment system: authorisations are held and expire, captures are
bounded by what was authorised, refunds are bounded by what was captured, and
declines are produced deterministically so the failure paths can be tested. Its
state lives in `simulated_payment_transactions`.

Every payment it processes is stored with `is_simulated = true`. The API returns
it, and the Financials screen shows a **Simulated** chip. A second, independent
flag is shown beside it:

| Flags | Means |
|---|---|
| `is_simulated: true` | No real money moved anywhere |
| `is_collected_by_us: false` | Real money moved, into somebody else's account |

Both are shown, always, because they are different facts. A simulated payment
moved nothing; a channel-collected one moved real money that never reached this
bank account. The ledger treats them differently too — the second posts a
receivable rather than cash.

`recordExternalPayment()` exists precisely so that money collected elsewhere is
never routed through a "provider". Simulating a capture that never happened
would be a lie, and it would fail outright for a "provider" like Airbnb, which
is a distribution channel and not a processor.

Configure a real provider with `PAYMENTS_DEFAULT_PROVIDER`.

## Messaging

Three transports:

- **`EmailTransport`** — genuinely sends, through Laravel's mail stack.
  `isLive()` is *derived from the configured mailer* rather than hard-coded:
  with `MAIL_MAILER=log` or `array` it reports itself as not live and explains
  why. So the same code is honest in development and in production without
  anybody remembering to change a flag.
- **`ChannelThreadTransport`** — replies into the channel's own inbox, through
  the adapter that owns the connection. A guest who wrote through Airbnb
  expects the answer in Airbnb: most OTAs forward nothing, several relay
  through an alias that expires, and a reply outside the thread is one the
  channel's own support cannot see when the guest disputes what they were told.

  Four things must hold before a message goes into a thread — the conversation
  carries a thread id, a connected account still exists, the channel carries
  messages at all, and the listing is mapped — and a refusal names which one
  failed, because "could not address this recipient" sends somebody looking at
  the guest's email address when the answer is a missing mapping. Whether the
  adapter behind it is real is a separate question, answered per message on the
  delivery record.
- **`LocalTransport`** — records deliveries to `simulated_message_deliveries`
  and always reports `isLive() === false`.

Messages carry their delivery result, and `delivery.simulated` travels to the
inbox, where the bubble shows a **Simulated delivery** chip. An operator reading
a thread can tell what a guest actually received from what was merely recorded.

Configure with `MESSAGING_DEFAULT_TRANSPORT` and `MAIL_MAILER`.

### Photos and files in messages

Guests send passports and payment screenshots, so a message's file is only
ever read through Habitat's own endpoint, by somebody who may open the
conversation (`messages.view`, the organisation, and the member's property
restrictions, exactly as the thread itself). No file has a link of its own,
public or signed, and a channel's link and key never reach the browser.

- **Stored as rows.** `message_attachments` holds one row per file: the
  message it belongs to, kind (`image`, `file`, `unknown` until read), name,
  type, size, and either a key on the private `attachments` disk or the
  channel's reference. Keys are
  `organizations/{org}/conversations/{conversation}/{40 random characters}`.
- **A guest's file through Channex.** Channex gives a message's
  `attachments` as links under its API, read with the connection's
  `user-api-key`. The pull records a row per link (with Channex's name and
  type when it gives them) and keeps writing the `Attachment: <link>` line
  after the guest's words, as before: search, the classifier, the agent and
  the round-five marks read the stored words, and a message that is only a
  photo needs words to be imported. The API leaves those trailing lines out of
  `body` and lists them as `attachments` instead (only trailing lines, only on
  Channex messages that are not notes, so character positions into the words
  stay right). Messages imported before rows existed are read the same way
  from their lines; `php artisan messages:backfill-attachments` records rows
  for them without fetching anything (opt in; `--dry-run` counts).
- **Opening one.** `GET conversations/{id}/attachments/{attachment}` reads a
  channel file on first view with the connection's key, only from a link
  under that connection's own server (a guest cannot type a line that sends
  the key elsewhere), refuses an answer that is Channex data rather than a
  file, follows a redirect elsewhere without the key, and keeps a private
  copy so the next view does not go back to Channex. When that copy was on
  the container's own disk and a deploy replaced it, the file is read from
  Channex again; a file sent from here gets its Channex link from the pull
  that brings it back, so it is read again the same way. A file with no
  channel copy (a note's, an email's) answers `410` with the reason. It answers with the
  type the bytes are (never the type a name claims), `Content-Disposition`
  inline only for photos and PDFs, `X-Content-Type-Options: nosniff`,
  `Cache-Control: private, no-store`, `Content-Security-Policy: sandbox` and
  no referrer. `?variant=thumb` serves a small JPEG of a large photo;
  `?download=1` forces a download. `.../details` reads a file whose link said
  nothing about it and returns what it turned out to be.
- **Attaching from the composer.** `POST conversations/{id}/attachments`
  (`messages.send`) takes one file: photos (JPEG, PNG, GIF, WebP, HEIC),
  PDFs, text/CSV and office documents, up to 10 MB each and five waiting per
  person per conversation, checked against the bytes rather than the name.
  It waits unsent; `DELETE` removes it. The send (`POST .../messages` or
  `.../notes`) names them in `attachment_ids`, and words become optional. A
  file left unsent is removed after a day
  (`messages:prune-attachment-uploads`, scheduled daily).
- **What a reply can carry** is on the conversation as
  `attachments_support`: a note always takes files; a reply only through a
  transport that carries them. Email carries any allowed file. A channel
  thread carries files only when its adapter declares
  `message_attachments` and implements `CarriesMessageFiles`: today
  **Channex**, which carries **JPEG, PNG and PDF**. **Hostex** and the
  simulated OTAs do not, and the composer says so ("Hostex does not carry
  files in a reply…") instead of offering the button; the API refuses
  `attachment_ids` there with the same words, and nothing is sent.
- **Sending through Channex.** Every file is uploaded first with
  `POST /attachments`
  `{"attachment":{"file":"<base64>","file_name":"…","file_type":"image/jpeg"}}`
  (Channex answers `{"data":{"id":…}}`), so a refused upload stops the reply
  before the guest reads any of it ("menu.pdf could not be uploaded to
  Channex, so nothing was sent…"; 403 means the Messages app is missing).
  Then the words go as `{"message":{"message":"…"}}`, then each file as its own
  `{"message":{"attachment_id":"…"}}`, because Channex ignores a file on a
  message that has words. Each id Channex returns is kept on the row, so the
  copies the next pull brings back are known as sent from here. A file that
  fails after the words went is marked on the file and the send says "The
  message was sent, but menu.pdf did not reach the guest". Channex documents
  the upload and `attachment_id` for message threads but not a size limit or
  which types each OTA passes on; JPEG, PNG and PDF is the set kept to until
  that is confirmed on staging.
- Automatic replies and the agent never attach files: only a person pressing
  send does.

## Smart locks

`MockLockProvider` keeps real state: locks have battery levels that drain as
codes are issued, codes occupy a finite number of slots, and a lock refuses a
code whose window has already passed. That is enough to exercise the scheduling,
revocation and low-battery workflows without hardware.

`AccessCodeManager` never marks a code active unless the provider accepted it.
A code row is written *before* the attempt, so a provider that times out leaves
a record explaining what was tried rather than nothing at all.

Two fields carry the truth to the interface: `is_simulated` on the code and
`opens_a_real_door` where a code is displayed. This is the flag with the highest
consequence in the product — a guest given a code that opens nothing is stranded
outside a building at midnight.

Configure with `LOCKS_DEFAULT_PROVIDER`.

## AI

- **`ClaudeAIProvider`** — genuinely live, through the official Anthropic SDK.
  The first integration here that needs no partner agreement: an API key is
  self-serve. `isLive()` is derived from whether `ANTHROPIC_API_KEY` is set, so
  the same code is honest in development and in production without anybody
  remembering to flip a flag. Classification uses structured output with a JSON
  schema whose `intent` enum is the agent's own category list; the property's
  facts go in a cached system block so a long thread pays for them once. A
  transport failure raises `AIProviderUnavailableException` rather than returning
  an empty draft, because a blank reply that looks considered is the worst
  available outcome.
- **`EchoAIProvider`** — produces a deterministic draft from the prompt and the
  conversation, so the drafting workflow, the review step and the audit trail
  all work. `isLive()` is false.
- **`NullAIProvider`** — refuses, for deployments that want the feature off.

Any message a model drafted is flagged `is_ai_generated`, and the inbox shows an
**AI drafted** chip. Nothing is sent to a guest without a person approving it,
unless a property's own agent brief allows it for a named subject — see
[agents.md](agents.md).

Configure with `AI_DEFAULT_PROVIDER` (`claude`, `echo` or `null`),
`ANTHROPIC_API_KEY` and `ANTHROPIC_MODEL` (default `claude-haiku-4-5`), plus
`ANTHROPIC_WORKSPACE_ID` when the key is an organization-level one rather than
a workspace-scoped one.

`php artisan ai:check` sends one real request and reports the model, the tokens
and what it cost — the only way to confirm a key works, as distinct from being
set, and to see whether the cached prompt prefix actually took effect.

### Photo checks

`ComparesPhotos` sends two photos, before and now, and gets structured findings
back. Claude does it for real, with the model in `ANTHROPIC_INSPECTION_MODEL`;
the echo and null providers answer "not checked", so a check waits for a
manager. Comparisons run on the `ai` queue: without a worker, photos stay on
"Checking". The photos show the inside of guests' apartments and leave for the
AI provider, without EXIF or location.

The default inspection model needs 30-day data retention on the Anthropic
account. Under zero data retention, set `claude-opus-5-5`.

## Outbound webhooks

The one integration that is fully real, because it requires nothing from a
partner: you supply the URL, and this platform signs and delivers to it. See
[api.md](api.md#webhooks) for the signature scheme.

Endpoint URLs are validated by `App\Support\Validation\PublicHttpsUrl`: HTTPS
only, and no address inside the infrastructure — loopback, RFC1918, link-local
and CGNAT ranges are refused. A webhook URL is supplied by a user and fetched by
our server, which is the exact shape of a server-side request forgery.

Hosts that do not resolve are allowed. They cannot be reached, so they are not a
forgery risk, and refusing them would couple endpoint registration to DNS health
— an outage would start rejecting perfectly good configuration.

## Exchange rates

`StoredRateProvider` reads rates from `exchange_rates` by pair and date, and
derives the inverse rather than storing both halves, which would eventually
drift apart. A conversion never waits on a market feed: it reads the stored
rate for its date, and the index endpoint says so (`is_live` false).

What fills the table is the daily fetch (`currencies:fetch-rates`, twice a day,
`ExchangeRateFetcher`). Each account picks its source in Settings > Currencies:

- **Bank of Canada** (Valet API, free, no key). Every series is a currency in
  Canadian dollars (`FXUSDCAD`); a pair without CAD is crossed through it.
- **European Central Bank**, read through Frankfurter (`api.frankfurter.dev`,
  free, no key). About thirty currencies.
- **Manual**: nothing is fetched.

Each rate is stored with its source and the date the source published it for,
one row per pair per day. A failed fetch keeps every stored rate and records
the error on the account, shown in Settings with the last updated time. A rate
already recorded for that day by hand or by another source is never
overwritten; when two accounts choose different sources for the same pair, the
day's first rate is kept and labelled with its source.

Staff can also type a rate for a pair. It wins over the fetched one for that
account's display until cleared, and is labelled manual. It is display only:
the accounting keeps converting at the dated, stored rate. The calendar's
"Show prices in" converts for the screen only ("≈", rate and date); listings
are priced, saved and pushed to channels in their own currency.

The behaviour that matters is the refusal. A rate that is not known returns
null, and a conversion against it fails with a message naming the pair and the
date. Falling back to 1.0 would be the worst available answer: plausible,
silently wrong, and wrong by exactly the amount nobody notices until an audit.

## Identity verification

`LocalIdentityVerifier` performs the checks it honestly can — expiry, document
number shape, minimum age, passport format — and **never returns verified**. It
cannot confirm the document exists or that the person presenting it is its
holder, which is the whole of what a real provider is for, so everything that
passes comes back as `manual_review` and only a named person recording a reason
can mark a guest verified.

Four outcomes rather than a boolean, because a system that cannot say "we could
not tell" will be made to say "verified" instead. `unavailable` is kept
distinct from `rejected` so an outage of ours is never recorded as a failure of
the guest's.

## Storage

Files (property photos, task photos, guest documents, report runs) go to a
Laravel disk under a tenant-prefixed key. The disk is private; where it cannot produce signed URLs,
the application streams the file after running the authorisation check. Nothing
is served from a guessable public path.

Messages' photos and files have a disk of their own, `attachments`, separate
from the website images' `media` disk (whose R2 bucket is public by URL and is
not changed). Set `ATTACHMENTS_DISK=r2` (or `s3`) and `ATTACHMENTS_BUCKET` to a
**private** bucket that is not `R2_BUCKET`; the keys default to the `R2_*`
ones and can be given as `ATTACHMENTS_ACCESS_KEY_ID`,
`ATTACHMENTS_SECRET_ACCESS_KEY`, `ATTACHMENTS_ENDPOINT` and
`ATTACHMENTS_REGION`. The disk has no URL at all. Unset, files go to
`storage/app/private/message-attachments` on the server, which a deploy
replaces: the composer says so under the attach button. Pointed at the
website images' bucket, attaching is refused and says why.

## Summary

| Integration | Real today | Stand-in | Flag surfaced |
|---|---|---|---|
| Direct booking | Yes | — | — |
| iCal | Yes | — | — |
| Hostex | Yes | — | — |
| Other OTA channels | No | `SimulatedOtaAdapter` | `is_live`, `simulation_reason`, `sync_jobs.is_simulated` |
| Payments | No | `MockPaymentProvider` | `is_simulated`, `is_collected_by_us` |
| Email | Depends on `MAIL_MAILER` | `LocalTransport` | `delivery.simulated` |
| Smart locks | No | `MockLockProvider` | `is_simulated`, `opens_a_real_door` |
| AI drafting | No | `EchoAIProvider` | `is_ai_generated` |
| Channel replies | Through Hostex only | `SimulatedOtaAdapter` elsewhere | `delivery.simulated`, `delivery.reason` |
| Review replies | Through Channex (Messages & Reviews app) | Saved here only elsewhere | `reply_status`, `reply_note`, `posts_to_channel` |
| Agent actions | Yes, through a connected channel | — | `was_autonomous`, `status`, `outcome` |
| Booking change requests | A guest's request answered through Channex, after a person confirms; a host-initiated one is not supported by Channex | Saved adjustment, copied numbers and a link to the booking on Airbnb | `channel.supported`, `channel.notice`, `can_resolve` |
| Exchange rates | Daily from the Bank of Canada or the ECB, or recorded by hand | — | source and date per rate, last error per account |
| Identity verification | No | `LocalIdentityVerifier` | `is_simulated`, `requires_a_person` |
| Webhooks | Yes | — | — |
| Report webhooks | Yes | — | — |
| File storage | Yes | — | — |
| Message photos and files | A guest's through Channex (read with the connection's key); staff's by email, in notes, and through Channex (JPEG, PNG, PDF) | Hostex and simulated OTAs carry none: the composer says so | `attachments_support.reply.allowed`, `.reason`, `attachments[].failure_reason` |

`tests/Feature/Platform/DemoSeederTest.php` asserts that no record in the demo
portfolio violates any row of this table.
