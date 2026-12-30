<?php

declare(strict_types=1);

use Illuminate\Console\Scheduling\Schedule;

/**
 * The platform's scheduled work.
 *
 * Anything that fires "at a time of day" for a property must run frequently
 * and then filter by the *property's* timezone inside the job — a portfolio
 * routinely spans several timezones, so a single nightly run at server
 * midnight would be wrong for most of the estate.
 */
return function (Schedule $schedule): void {
    // Automation: time-based triggers ("3 days before arrival") are evaluated
    // every fifteen minutes against each property's local clock.
    $schedule->command('automation:dispatch-scheduled')
        ->everyFifteenMinutes()
        ->withoutOverlapping()
        ->onOneServer();

    // Reservation lifecycle housekeeping: expire stale holds, mark no-shows,
    // and roll reservations into checked-out.
    $schedule->command('reservations:advance-lifecycle')
        ->everyFifteenMinutes()
        ->withoutOverlapping()
        ->onOneServer();

    // Website holds nobody paid for give their nights back. Every minute: a
    // hold lasts half an hour, and a lapsed one is a home off the market.
    $schedule->command('websites:release-expired-holds')
        ->everyMinute()
        ->withoutOverlapping()
        ->onOneServer();

    // Messages staff queued for a set time. Every minute, so one queued for
    // 9:00 goes at 9:00 and not at a quarter past.
    $schedule->command('messages:send-scheduled')
        ->everyMinute()
        ->withoutOverlapping()
        ->onOneServer();

    // Scheduled templates somebody switched on for a property: queued for new
    // bookings, and kept true to changed or cancelled ones. Every five
    // minutes; with none switched on it reads two empty lists.
    $schedule->command('messages:apply-scheduled-templates')
        ->everyFiveMinutes()
        ->withoutOverlapping()
        ->onOneServer();

    // Guests who paid a deposit on a client's Shopify store are asked for the
    // rest when it falls due: there is no saved card to take it from.
    $schedule->command('websites:remind-shopify-balances')
        ->dailyAt('09:13')
        ->withoutOverlapping()
        ->onOneServer();

    // Automatic pricing: each Automatic property is recomputed once a day,
    // just after its own local midnight. Every fifteen minutes because
    // midnight is a different instant in every timezone; the command claims
    // the property's local date, so the extra ticks do nothing. Off and
    // Suggest only properties are never touched.
    $schedule->command('pricing:recompute-automatic')
        ->everyFifteenMinutes()
        ->withoutOverlapping()
        ->onOneServer();

    // Channel synchronisation: push any availability/pricing changes that were
    // queued, and pull remote changes for channels without webhooks.
    $schedule->command('channels:push-pending')
        ->everyFiveMinutes()
        ->withoutOverlapping()
        ->onOneServer();

    // `channels:poll` was named here for months and never existed, so nothing
    // was ever pulled on a timer: a connection produced a row in a table and no
    // data, which is the worst kind of integration — it looks connected.
    // Proposals nobody decided on. Hourly rather than nightly because the queue
    // is read during the day and a badge that over-counts by eighteen hours is a
    // badge people learn to ignore.
    $schedule->command('agents:expire-actions')
        ->hourly()
        ->withoutOverlapping()
        ->onOneServer();

    // Agents learning from finished threads, twice a week per property in its
    // own timezone (Monday and Thursday early morning unless a property chose
    // otherwise). Every fifteen minutes so each property's local slot is met;
    // a slot runs once. Off for every property until a person switches it on,
    // and even then it only proposes: nothing reaches the knowledge base
    // without an approval.
    $schedule->command('agents:learn')
        ->everyFifteenMinutes()
        ->withoutOverlapping()
        ->onOneServer();

    /*
     * The whole picture, on a slow clock.
     *
     * The inbox does not depend on this. Inbound runs on its own dedicated
     * clock — `channels:watch`, a one-minute loop inside the worker, which
     * calls `channels:pull --automatic` and lets {@see ImportCadence} decide
     * which stages are due: reservations and messages every five minutes,
     * availability and transactions hourly, property details and photographs
     * every six hours.
     *
     * I added a five-minute `--automatic` entry here and then removed it. It
     * duplicated that loop at a worse cadence, and two clocks on one account is
     * how a cadence quietly becomes whichever of them ran last.
     */
    $schedule->command('channels:pull')
        ->hourly()
        ->withoutOverlapping()
        ->onOneServer();

    // Open inquiries and requests to book, asked about again: one the guest
    // booked, declined or let expire on the channel is brought in line here,
    // even when no message or webhook said so. Queued per connection.
    $schedule->command('reservations:sync-statuses --queue')
        ->hourlyAt(23)
        ->withoutOverlapping()
        ->onOneServer();

    // Operations: create the cleaning and preparation tasks implied by
    // upcoming departures.
    $schedule->command('operations:generate-turnover-tasks')
        ->hourly()
        ->withoutOverlapping()
        ->onOneServer();

    // Operations board: the property agents move deadlines, mark overdue
    // cards and label arrival and checkout days, and pick up anything an
    // event missed. Changes Habitat's own board only.
    $schedule->command('operations:bots-sweep')
        ->everyFifteenMinutes()
        ->withoutOverlapping()
        ->onOneServer();

    // Photo checks: warn while there is still time when a guest is about to
    // arrive at an apartment that has not passed. Reads nothing further when
    // no apartment has the check on.
    $schedule->command('photo-checks:warn-arrivals')
        ->everyFiveMinutes()
        ->withoutOverlapping()
        ->onOneServer();

    // Finance: retry failed payments that are due, and advance payment
    // schedules whose instalment date has arrived.
    $schedule->command('payments:process-due-schedules')
        ->hourly()
        ->withoutOverlapping()
        ->onOneServer();

    // Exchange rates: each account's daily rates from its chosen source (Bank
    // of Canada or the ECB), after both publish (about 21:30 and 15:00 UTC).
    // The morning run is a retry: the fetch is idempotent, and one that failed
    // overnight kept the last good rates and said so in Settings > Currencies.
    $schedule->command('currencies:fetch-rates')
        ->twiceDailyAt(10, 22, 17)
        ->withoutOverlapping()
        ->onOneServer();

    // Owner accounting: generate draft statements for periods that have closed.
    $schedule->command('owner-statements:generate-due')
        ->dailyAt('02:00')
        ->withoutOverlapping()
        ->onOneServer();

    // Outbound webhooks: re-queue attempts whose backoff has elapsed. The
    // schedule lives in the delivery rows rather than as delayed jobs, so it
    // survives a worker restart or a drained queue — and this is what picks it
    // back up.
    $schedule->command('webhooks:retry-due')
        ->everyFiveMinutes()
        ->withoutOverlapping()
        ->onOneServer();

    // Reporting: run scheduled report deliveries.
    $schedule->command('reports:run-scheduled')
        ->hourly()
        ->withoutOverlapping()
        ->onOneServer();

    // Agent questions waiting on a bot that answers later: close the ones
    // nobody answered. Frequent, because a pending ask holds a live callback
    // token and a screen that says "waiting" should stop saying it promptly.
    $schedule->command('agents:expire-asks')
        ->everyFiveMinutes()
        ->withoutOverlapping()
        ->onOneServer();

    // Property knowledge: re-read the documents agents answer from. The
    // document lives where its authors maintain it, and somebody correcting a
    // check-in time has no reason to come here and press a button.
    $schedule->command('properties:refresh-knowledge')
        ->hourly()
        ->withoutOverlapping()
        ->onOneServer();

    // Housekeeping.
    $schedule->command('platform:prune-idempotency-keys')->daily();

    // Old audit rows written by the automatic import's own bookkeeping, kept
    // 30 days. Nothing a person did is touched; see the command.
    $schedule->command('audit:prune-import-noise')
        ->dailyAt('03:30')
        ->withoutOverlapping()
        ->onOneServer();

    // Files attached in the inbox composer and never sent (a guest's
    // passport, thought better of) are removed after a day.
    $schedule->command('messages:prune-attachment-uploads')
        ->dailyAt('03:50')
        ->withoutOverlapping()
        ->onOneServer();

    $schedule->command('locks:sync-access-codes')->hourly();
    $schedule->command('queue:prune-failed --hours=720')->daily();
    $schedule->command('sanctum:prune-expired --hours=24')->daily();
};
