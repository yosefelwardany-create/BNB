<?php

declare(strict_types=1);

/*
|--------------------------------------------------------------------------
| What's New: the changelog people see in the app
|--------------------------------------------------------------------------
|
| Every release a person should hear about gets one entry here. The first
| time somebody opens Habitat after a deploy that adds a `public` entry for
| their role, a "What's New" popup shows it once; afterwards it stays under
| "What's New" in the sidebar. Served by GET /api/v1/changelog.
|
| ADDING A RELEASE (about 30 seconds)
|
|   1. Copy the template below to the TOP of `releases` (newest first).
|   2. Give it a new `id`: the date and a short slug, e.g. 2026-12-20-round-10.
|      Never reuse or rename an id once it has shipped: people's "seen" marker
|      points at it.
|   3. Choose `visibility` and `audience` (below), write the items, deploy.
|
|   [
|       'id' => '2026-12-20-round-10',
|       'date' => '2026-12-20',
|       'title' => 'A short headline people will read',
|       'visibility' => 'public',
|       'audience' => ['host'],
|       'items' => [
|           ['category' => 'new', 'title' => '…', 'description' => '…'],
|           ['category' => 'improved', 'title' => '…', 'description' => '…'],
|           ['category' => 'fixed', 'title' => '…', 'description' => '…'],
|       ],
|   ],
|
| VISIBILITY: PUBLIC OR INTERNAL
|
|   'public'    Something people will notice: a new screen, a change to how
|               something works, a fix they ran into. Shown in the popup and
|               the history to everybody in its audience.
|
|   'internal'  Anything else: refactors, indexes, migrations, dependency
|               bumps, test or tooling work, a fix nobody saw. Kept here as a
|               record for the team, and never sent to the browser: it is not
|               in the API's answer, never opens the popup and never lights the
|               sidebar dot. A deploy with only internal entries is silent.
|
|   An entry with no visibility, or one spelt any other way, is treated as
|   internal. Forgetting the field can never pop something up by accident.
|
| AUDIENCE: WHO IT IS FOR
|
|   A list; somebody sees the entry if any one of these describes them in the
|   account they are signed in to.
|
|   'all'       Everybody who signs in: the host team, cleaners and clients.
|   'host'      The host team in the management workspace: admins, managers,
|               agents, accountants, staff, read-only members, and the
|               platform owner.
|   'client'    Clients of the managed service, in their read-only portal.
|   'platform-admin'
|               The platform owner only.
|   <role slug> Exactly one role, as App\Domain\Users\Support\RoleRegistry
|               names it: 'cleaner', 'maintenance', 'organization-admin',
|               'property-manager', 'operations-manager',
|               'reservations-agent', 'accountant', 'staff', 'read-only',
|               'super-admin'.
|
|   Careful with 'owner': in Habitat it is the slug of the *client* role, not
|   the host. Write 'client' (or 'host') rather than 'owner'.
|
|   Cleaners see the cleaner portal, so host-only news (the inbox, pricing,
|   the schedule) should say ['host'], and news for cleaners ['cleaner'].
|
| ITEMS
|
|   `category` is 'new' (✨), 'improved' (🔧) or 'fixed' (🐛). `title` is a few
|   words; `description` one or two plain sentences about what the person can
|   now do. Write for the person using the screen, not for the team.
|
| tests/Feature/Users/ChangelogTest.php checks every entry here (unique ids,
| real dates, known categories and audiences, newest first), so a mistake
| fails CI instead of reaching anybody.
|
*/

return [

    'releases' => [

        // Habitat Home.
        [
            'id' => '2027-01-02-habitat-home',
            'date' => '2027-01-02',
            'title' => 'Habitat Home: run the day from one conversation',
            'visibility' => 'public',
            'audience' => ['host'],
            'items' => [
                [
                    'category' => 'new',
                    'title' => 'A new first screen',
                    'description' => 'Habitat now opens on your agents, one short line from each of them and a place to type. Each agent has its own colour: it glows when all is well, flashes orange for something to look at and red when it is urgent. Point at one to see its property. The Dashboard is still in the menu.',
                ],
                [
                    'category' => 'new',
                    'title' => 'Ask Habitat, one agent, or several at once',
                    'description' => 'Ask about all your properties, press one agent to talk about that property only, or select several and speak to them together. The edge of the screen takes their colours, and each answer says which agent and property it comes from.',
                ],
                [
                    'category' => 'new',
                    'title' => 'Change things by asking',
                    'description' => 'Pause replies for a guest, switch a setting, block nights, create a task and more. You always see exactly what will change and confirm it first, and you get a result for each property. Nothing goes to a guest unless you press send on that message.',
                ],
                [
                    'category' => 'new',
                    'title' => 'One conversation a day, kept for you',
                    'description' => 'Today opens by itself on any device. Earlier days are in the date picker, and an open question can be brought into today with its status checked again.',
                ],
                [
                    'category' => 'new',
                    'title' => 'A menu that gets out of the way',
                    'description' => 'On Home the menu shows only its icons and comes out while you point at it. To keep it open there, go to Settings > Display. Every other page looks as it did.',
                ],
            ],
        ],

        // The warning before an arrival.
        [
            'id' => '2026-12-30-unchecked-arrivals',
            'date' => '2026-12-30',
            'title' => 'A warning before a guest arrives to an unchecked apartment',
            'visibility' => 'public',
            'audience' => ['host'],
            'items' => [
                [
                    'category' => 'new',
                    'title' => 'Not checked, and a guest on the way',
                    'description' => 'When an apartment with photo checks on has not passed since the last guest left, managers and supervisors get an alert in the bell: two hours before arrival on a same-day turnover, six hours before when it has been empty, and again if the guest may already come in.',
                ],
            ],
        ],

        // Round 12: photo checks.
        [
            'id' => '2026-12-28-photo-checks',
            'date' => '2026-12-28',
            'title' => 'Photo checks: see that every clean is right',
            'visibility' => 'public',
            'audience' => ['host'],
            'items' => [
                [
                    'category' => 'new',
                    'title' => 'A supervisor app with live photos',
                    'description' => 'Your supervisors photograph each apartment from the same angles every time, with the camera only and never from the gallery. A blurry photo has to be taken again. Give them the new Supervisor role under Team.',
                ],
                [
                    'category' => 'new',
                    'title' => 'Every clean compared with your standard',
                    'description' => 'The AI compares the photos with how the apartment should look and says what to fix. Turn the check on for an apartment under Turnovers > Photo checks, and a clean there closes only once it passes or a manager approves it.',
                ],
                [
                    'category' => 'new',
                    'title' => 'Damage after checkout',
                    'description' => 'Photos taken after a guest leaves are compared with the last ones that passed. Possible damage appears under Photo checks > Damage, with both photos, and becomes a ticket or a claim in one press.',
                ],
            ],
        ],

        // Round 11, for the host team.
        [
            'id' => '2026-12-18-round-11',
            'date' => '2026-12-18',
            'title' => 'WhatsApp, a pricing bot and Habitat on your phone',
            'visibility' => 'public',
            'audience' => ['host'],
            'items' => [
                [
                    'category' => 'fixed',
                    'title' => 'No more zooming in on a phone',
                    'description' => 'Typing a reply on an iPhone no longer zooms the page in and cuts off the conversation. The reply box stays just above the keyboard, pages fit the screen, buttons are easier to tap, and nothing hides under the notch or the home bar.',
                ],
                [
                    'category' => 'new',
                    'title' => 'WhatsApp Inbox',
                    'description' => 'Connect your WhatsApp Business number under WhatsApp Inbox and answer guests there the way you do in the Inbox, with notes, drafts and your agents under the same rules. Outside WhatsApp\'s 24-hour window, Habitat says so and offers your approved templates.',
                ],
                [
                    'category' => 'new',
                    'title' => 'A pricing bot for every property',
                    'description' => 'Open Pricing > Pricing bot to chat about one property or all of them. It suggests price, weekend, last-minute, gap-night and minimum-stay changes from your own bookings, and explains each one. Tick the ones you want, press Accept, and undo any accepted batch from its history.',
                ],
                [
                    'category' => 'new',
                    'title' => 'Operations, kept up by your agents',
                    'description' => 'Agents add, move and label cards and set deadlines from guest messages and bookings, and each change says why, with a link to where it came from. Their faces show on the cards they look after: hover or tap one to ask about that card. Undo a change or bring back a removed card at any time.',
                ],
                [
                    'category' => 'improved',
                    'title' => 'Agent choices are buttons',
                    'description' => 'Who answers, the settings you change for several agents at once, and review replies for every property are now buttons that light up when on, instead of dropdowns.',
                ],
                [
                    'category' => 'improved',
                    'title' => 'Drafts clear once a message is sent',
                    'description' => 'When a message goes to a guest, typed by you, sent from a draft or sent by an agent, the other drafts in that conversation are cleared on every device.',
                ],
                [
                    'category' => 'improved',
                    'title' => 'The Airbnb logo in the inbox',
                    'description' => 'Airbnb conversations show the Airbnb logo in a dark red circle instead of the word, and Booking.com conversations are labelled Booking.com.',
                ],
            ],
        ],

        // Round 10, for the host team.
        [
            'id' => '2026-12-15-round-10',
            'date' => '2026-12-15',
            'title' => 'Bookings that stay in sync, and an inbox you can tune',
            'visibility' => 'public',
            'audience' => ['host'],
            'items' => [
                [
                    'category' => 'fixed',
                    'title' => 'Confirmed bookings no longer show as Inquiry',
                    'description' => 'When a guest books after asking, the booking now takes over the inquiry and its conversation, even on other dates. Habitat re-checks open inquiries on every message, every channel update and once an hour, and the ones left behind earlier were put right.',
                ],
                [
                    'category' => 'new',
                    'title' => 'Property and room colours',
                    'description' => 'Give each property or room a colour under Properties > Colours. It shows as a dot in the inbox, the calendar and on reservations, so the grey room is easy to spot.',
                ],
                [
                    'category' => 'new',
                    'title' => 'Hide or dismiss held auto-replies',
                    'description' => 'Hide the agent\'s held, unsent replies in a chat, or everywhere from Settings > Display. Dismiss one with its X and it is gone for good.',
                ],
                [
                    'category' => 'improved',
                    'title' => 'A cleaner thread header and reservation sidebar',
                    'description' => 'The header keeps to the essentials, and you choose which extra details always show under Settings > Display. The sidebar is grouped into Stay, Booking, Cancellation, Arrival and Guest. Airbnb chips are dark red now; bright red is only for urgent.',
                ],
                [
                    'category' => 'new',
                    'title' => 'Edit prices right in the table',
                    'description' => 'Click a night\'s price on Pricing to change it, for the next 30 nights or any dates after. Click, shift-click or drag across nights to set a price or minimum stay for all of them at once.',
                ],
                [
                    'category' => 'new',
                    'title' => 'Put a turned-down learning right',
                    'description' => 'After turning a learning down, edit its text or tell the agent what to change, review the result and save it to the knowledge base.',
                ],
                [
                    'category' => 'new',
                    'title' => 'What each agent sent, day by day',
                    'description' => 'The agent activity log now counts the messages each agent sent per day and lists each one with what it answered, the thread and the property.',
                ],
                [
                    'category' => 'improved',
                    'title' => 'Choose agents with toggle buttons',
                    'description' => 'Picking several agents is now a row of buttons that light up when chosen.',
                ],
                [
                    'category' => 'improved',
                    'title' => 'Calendar photos and display options',
                    'description' => 'Every property shows a photo now, or its initials when it has none. The new gear button chooses what the calendar shows and which currencies it offers.',
                ],
                [
                    'category' => 'improved',
                    'title' => 'A lighter dark mode',
                    'description' => 'Dark mode is a little lighter, and Settings > Display has a slider to make it brighter or darker.',
                ],
                [
                    'category' => 'fixed',
                    'title' => '"The agent may tell guests this" works again',
                    'description' => 'On the Agents page the switch was covered by the Save bar, so clicks missed it. It switches every time now.',
                ],
            ],
        ],

        // Round 9, for the host team.
        [
            'id' => '2026-12-13-round-9',
            'date' => '2026-12-13',
            'title' => 'Turnovers, cleaners and a calmer inbox',
            'visibility' => 'public',
            'audience' => ['host'],
            'items' => [
                [
                    'category' => 'new',
                    'title' => 'Turnovers and cleaner operations',
                    'description' => 'Add cleaners by invitation link or with a password, choose who cleans where with a primary and backups for each listing, and let new turnovers assign themselves. Build room-by-room checklists under Turnovers > Checklists, with photo or video proof where you want it.',
                ],
                [
                    'category' => 'new',
                    'title' => 'Turnover schedule and drawer',
                    'description' => 'See every turnover by month, week or agenda, filtered by property, cleaner or state. Open one to read its checklist, photos, videos, reports and low supplies, reassign it, or send it back for a re-clean.',
                ],
                [
                    'category' => 'new',
                    'title' => 'A phone-first portal for your cleaners',
                    'description' => 'Your cleaners get their own portal for today, the next two weeks and a calendar. Use "View as cleaner" on Turnovers to see exactly what one of them sees.',
                ],
                [
                    'category' => 'new',
                    'title' => '"Currently hosting" in the Inbox',
                    'description' => 'One tap shows only the guests staying with you right now, checked in and not yet checked out, on each property\'s own day. It works together with Unread, Needs reply, the topics, the property filter and the search.',
                ],
                [
                    'category' => 'improved',
                    'title' => 'Compact reservation bar and guest sidebar',
                    'description' => 'The reservation line above a conversation stays on one line. Press it to open the guest sidebar, which now holds every detail of the stay, beside the chat or as a drawer on a small screen.',
                ],
                [
                    'category' => 'improved',
                    'title' => 'Save a learning to several listings',
                    'description' => 'The learning card has "Apply to listings": pick other listings or all of them, and see how many took it.',
                ],
                [
                    'category' => 'fixed',
                    'title' => 'Save to knowledge base',
                    'description' => 'Pressing Save to knowledge base on a learning card sometimes scrolled the conversation and saved nothing. It saves every time now.',
                ],
            ],
        ],

        // Round 9, for cleaners. Their portal is new, so this is their welcome.
        [
            'id' => '2026-12-13-round-9-cleaners',
            'date' => '2026-12-13',
            'title' => 'Your new cleaning portal',
            'visibility' => 'public',
            'audience' => ['cleaner'],
            'items' => [
                [
                    'category' => 'new',
                    'title' => 'Today, schedule and calendar',
                    'description' => 'Your turnovers for today, the next 14 days and the month, built for your phone.',
                ],
                [
                    'category' => 'new',
                    'title' => 'Everything for the clean in one place',
                    'description' => 'Open a turnover for the address with Open in Maps, the access notes, checkout and the next check-in, then Accept, Start and Mark unit ready.',
                ],
                [
                    'category' => 'new',
                    'title' => 'Room-by-room checklist',
                    'description' => 'Each tap saves straight away, even with a weak signal: it is sent when your phone is back online. Take the photo or video a step asks for right there.',
                ],
                [
                    'category' => 'new',
                    'title' => 'Supplies and reports',
                    'description' => 'Flag a low supply in one tap, and report an issue, damage or something left behind with photos or a video.',
                ],
            ],
        ],

        // Round 9, internal. Never shown to anybody: an example of an entry
        // kept for the team's own record.
        [
            'id' => '2026-12-13-round-9-internal',
            'date' => '2026-12-13',
            'title' => 'Round 9 plumbing',
            'visibility' => 'internal',
            'audience' => ['all'],
            'items' => [
                [
                    'category' => 'improved',
                    'title' => 'Turnover lifecycle columns and media byte ranges',
                    'description' => 'One turnover state across host and cleaner screens; media served with byte ranges; cleaner profiles, supply flags and report tables.',
                ],
            ],
        ],

    ],

];
