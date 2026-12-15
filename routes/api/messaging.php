<?php

declare(strict_types=1);

use App\Http\Controllers\Api\V1\Agents\ConversationAgentController;
use App\Http\Controllers\Api\V1\Agents\ConversationAgentPauseController;
use App\Http\Controllers\Api\V1\Messaging\AutomationRuleController;
use App\Http\Controllers\Api\V1\Messaging\ComposerTemplateController;
use App\Http\Controllers\Api\V1\Messaging\ConversationController;
use App\Http\Controllers\Api\V1\Messaging\HeldDraftController;
use App\Http\Controllers\Api\V1\Messaging\ManualMessageController;
use App\Http\Controllers\Api\V1\Messaging\MessageAttachmentController;
use App\Http\Controllers\Api\V1\Messaging\MessageTemplateController;
use App\Http\Controllers\Api\V1\Messaging\NotificationActionController;
use App\Http\Controllers\Api\V1\Messaging\NotificationController;
use App\Http\Controllers\Api\V1\Messaging\ReplyLearningController;
use App\Http\Controllers\Api\V1\Messaging\ReplySuggestionController;
use App\Http\Controllers\Api\V1\Messaging\SavedReplyController;
use App\Http\Controllers\Api\V1\Messaging\ScheduledMessageController;
use App\Http\Controllers\Api\V1\Messaging\ScheduledTemplateController;
use App\Http\Controllers\Api\V1\Messaging\TranslationController;
use Illuminate\Support\Facades\Route;

/*
|--------------------------------------------------------------------------
| Messaging, automation and notifications
|--------------------------------------------------------------------------
|
| Reading a thread and writing to one are separate permissions throughout:
| `messages.view` opens the inbox, `messages.send` is what actually reaches a
| guest in the company's name.
|
*/

Route::prefix('conversations')->name('conversations.')->group(function (): void {
    Route::get('/', [ConversationController::class, 'index'])
        ->middleware('permission:messages.view')->name('index');

    // Counts for the inbox's own navigation, in one call.
    Route::get('summary', [ConversationController::class, 'summary'])
        ->middleware('permission:messages.view')->name('summary');

    // What needs a person now, for the dashboard.
    Route::get('attention', [ConversationController::class, 'attention'])
        ->middleware('permission:messages.view')->name('attention');

    Route::post('/', [ConversationController::class, 'store'])
        ->middleware('permission:messages.send')->name('store');

    Route::get('{conversation}', [ConversationController::class, 'show'])
        ->middleware('permission:messages.view')->name('show');

    Route::post('{conversation}/messages', [ConversationController::class, 'sendMessage'])
        ->middleware('permission:messages.send')->name('messages.store');

    // A note never leaves the building, so reading the thread is enough.
    Route::post('{conversation}/notes', [ConversationController::class, 'addNote'])
        ->middleware('permission:messages.view')->name('notes.store');

    /*
     * Photos and files on the thread's messages. Reading one is reading the
     * thread, and is the only way to: nothing about a file has a public link.
     * Attaching one (kept until the send that carries it) is part of sending.
     */
    Route::post('{conversation}/attachments', [MessageAttachmentController::class, 'store'])
        ->middleware(['permission:messages.send', 'throttle:60,1'])->name('attachments.store');
    Route::delete('{conversation}/attachments/{attachment}', [MessageAttachmentController::class, 'destroy'])
        ->middleware('permission:messages.send')->name('attachments.destroy');
    Route::get('{conversation}/attachments/{attachment}/details', [MessageAttachmentController::class, 'details'])
        ->middleware('permission:messages.view')->name('attachments.details');
    Route::get('{conversation}/attachments/{attachment}', [MessageAttachmentController::class, 'show'])
        ->middleware('permission:messages.view')->name('attachments.show');

    Route::post('{conversation}/preview', [ConversationController::class, 'previewTemplate'])
        ->middleware('permission:messages.view')->name('preview');

    // Round 8: a snippet or template filled in for this conversation, for
    // the composer, with what could not be filled and why. Sends nothing.
    Route::post('{conversation}/render-template', [ComposerTemplateController::class, 'render'])
        ->middleware(['permission:messages.view', 'throttle:120,1'])->name('render-template');

    // Drafting only. Putting the draft in front of the guest is the send
    // endpoint above, and still needs `messages.send`.
    Route::post('{conversation}/agent-draft', [ConversationAgentController::class, 'draft'])
        ->middleware(['permission:messages.view', 'throttle:30,1'])->name('agent-draft');

    /*
     * Messages that travelled outside this platform, logged by hand.
     *
     * `received` is data entry about something that already happened, so
     * reading the inbox is enough. `delivered` asserts that a guest was
     * contacted in the company's name — nothing leaves here, but the thread and
     * every response-time figure drawn from it will believe it, so it takes the
     * same permission as actually sending.
     */
    Route::post('{conversation}/received', [ManualMessageController::class, 'received'])
        ->middleware('permission:messages.view')->name('received');
    Route::post('{conversation}/delivered', [ManualMessageController::class, 'delivered'])
        ->middleware('permission:messages.send')->name('delivered');

    // Messages queued for a set time. Queuing one is sending, later, so it
    // takes the same permission; seeing them only takes reading the thread.
    Route::get('{conversation}/scheduled', [ScheduledMessageController::class, 'index'])
        ->middleware('permission:messages.view')->name('scheduled.index');
    Route::post('{conversation}/scheduled', [ScheduledMessageController::class, 'store'])
        ->middleware('permission:messages.send')->name('scheduled.store');
    Route::get('{conversation}/schedule-options', [ScheduledMessageController::class, 'options'])
        ->middleware('permission:messages.view')->name('scheduled.options');
    Route::post('{conversation}/schedule-preview', [ScheduledMessageController::class, 'preview'])
        ->middleware('permission:messages.view')->name('scheduled.preview');

    /*
     * Three replies the agent prepared when it held or handed over the latest
     * guest message. Reading them is reading the inbox. Asking again spends a
     * model call, so it is throttled and takes the permission that answers
     * guests; none of these sends anything — the send endpoint above does,
     * after a person clicks.
     */
    Route::get('{conversation}/reply-suggestions', [ReplySuggestionController::class, 'show'])
        ->middleware('permission:messages.view')->name('reply-suggestions.show');
    Route::post('{conversation}/reply-suggestions/regenerate', [ReplySuggestionController::class, 'regenerate'])
        ->middleware(['permission:messages.send', 'throttle:6,1'])->name('reply-suggestions.regenerate');
    Route::post('{conversation}/reply-suggestions/{suggestion}/dismiss', [ReplySuggestionController::class, 'dismiss'])
        ->middleware('permission:messages.send')->name('reply-suggestions.dismiss');

    /*
     * The reply the agent held for review. Sending it is the send endpoint
     * above with `held_draft_id`; putting it away keeps the note, marked, and
     * takes the same permission as sending, since it decides what the guest
     * does not get.
     */
    Route::post('{conversation}/held-drafts/{message}/discard', [HeldDraftController::class, 'discard'])
        ->middleware('permission:messages.send')->name('held-drafts.discard');
    // Its X: folded off the thread for good (a waiting draft is discarded
    // with it), so the same permission as discarding.
    Route::post('{conversation}/held-drafts/{message}/dismiss', [HeldDraftController::class, 'dismiss'])
        ->middleware('permission:messages.send')->name('held-drafts.dismiss');

    /*
     * What the agent might learn from a reply a person just sent: a
     * suggested knowledge entry, or nothing. Spends a model call, so it is
     * throttled; writes nothing — saving is the knowledge base's own
     * endpoint, after a click — and is for those who may change it.
     */
    Route::post('{conversation}/messages/{message}/learning', [ReplyLearningController::class, 'suggest'])
        ->middleware(['permission:properties.update', 'throttle:20,1'])->name('messages.learning');

    /*
     * A reply, in the guest's language, for the person who wrote it to read
     * and edit. Sends nothing — the send endpoint above does, after they
     * confirm — but it is the first half of answering a guest, so it takes
     * that permission, and it spends a model call, so it is throttled.
     */
    Route::post('{conversation}/translate-reply', [TranslationController::class, 'translateReply'])
        ->middleware(['permission:messages.send', 'throttle:30,1'])->name('translate-reply');

    // Why the bot did or did not answer the latest guest message. Read-only.
    Route::get('{conversation}/bot-status', [ConversationController::class, 'botStatus'])
        ->middleware('permission:messages.view')->name('bot-status');

    /*
     * The agent, paused for one guest. Pausing only makes it more careful, so
     * answering the guest yourself is enough. Letting it answer again sends
     * messages nobody reads first: it also takes managing this property's
     * agent, checked against the property in the controller.
     */
    Route::post('{conversation}/agent-pause', [ConversationAgentPauseController::class, 'pause'])
        ->middleware(['permission:messages.send', 'throttle:30,1'])->name('agent-pause');
    Route::post('{conversation}/agent-resume', [ConversationAgentPauseController::class, 'resume'])
        ->middleware(['permission:messages.send', 'permission:properties.update', 'throttle:30,1'])->name('agent-resume');

    // A conversation the channel could not put on a room is put on one by a
    // person.
    Route::post('{conversation}/room', [ConversationController::class, 'chooseRoom'])
        ->middleware('permission:messages.send')->name('room');

    Route::post('{conversation}/assign', [ConversationController::class, 'assign'])
        ->middleware('permission:messages.assign')->name('assign');

    Route::post('{conversation}/{action}', [ConversationController::class, 'transition'])
        ->whereIn('action', ['snooze', 'archive', 'close', 'reopen', 'read', 'handled'])
        ->middleware('permission:messages.view')->name('transition');
});

/*
 * Which language the inbox translates guest messages into, or none. Read by
 * whoever reads the inbox or the account's settings; an account setting to
 * change. Translations themselves come with the thread (`messages.view`).
 */
Route::get('translation', [TranslationController::class, 'show'])
    ->middleware('permission:organization.view,messages.view')->name('translation.show');
Route::patch('translation', [TranslationController::class, 'update'])
    ->middleware('permission:organization.update')->name('translation.update');

Route::prefix('scheduled-messages')->name('scheduled-messages.')->group(function (): void {
    Route::patch('{scheduledMessage}', [ScheduledMessageController::class, 'update'])
        ->middleware('permission:messages.send')->name('update');
    Route::post('{scheduledMessage}/cancel', [ScheduledMessageController::class, 'cancel'])
        ->middleware('permission:messages.send')->name('cancel');
});

Route::prefix('message-templates')->name('message-templates.')->group(function (): void {
    Route::get('/', [MessageTemplateController::class, 'index'])
        ->middleware('permission:templates.manage,messages.send,messages.view')->name('index');

    // The complete placeholder vocabulary, for the editor's picker. Nothing
    // outside it resolves, so this list is the whole contract.
    Route::get('vocabulary', [MessageTemplateController::class, 'vocabulary'])
        ->middleware('permission:templates.manage,messages.send,messages.view')->name('vocabulary');

    Route::post('validate', [MessageTemplateController::class, 'validateBody'])
        ->middleware('permission:templates.manage,messages.send,messages.view')->name('validate');

    Route::post('/', [MessageTemplateController::class, 'store'])
        ->middleware('permission:templates.manage')->name('store');

    Route::get('{messageTemplate}', [MessageTemplateController::class, 'show'])
        ->middleware('permission:templates.manage,messages.send,messages.view')->name('show');

    Route::patch('{messageTemplate}', [MessageTemplateController::class, 'update'])
        ->middleware('permission:templates.manage')->name('update');

    Route::delete('{messageTemplate}', [MessageTemplateController::class, 'destroy'])
        ->middleware('permission:templates.manage')->name('destroy');
});

Route::prefix('saved-replies')->name('saved-replies.')->group(function (): void {
    Route::get('/', [SavedReplyController::class, 'index'])
        ->middleware('permission:messages.view,messages.send')->name('index');

    Route::post('/', [SavedReplyController::class, 'store'])
        ->middleware('permission:messages.send')->name('store');

    Route::patch('{savedReply}', [SavedReplyController::class, 'update'])
        ->middleware('permission:messages.send,templates.manage')->name('update');

    Route::delete('{savedReply}', [SavedReplyController::class, 'destroy'])
        ->middleware('permission:messages.send,templates.manage')->name('destroy');
});

Route::prefix('automation')->name('automation.')->group(function (): void {
    Route::get('rules', [AutomationRuleController::class, 'index'])
        ->middleware('permission:automations.view,automations.manage')->name('rules.index');

    // Every trigger, operator and action a rule may be built from.
    Route::get('vocabulary', [AutomationRuleController::class, 'vocabulary'])
        ->middleware('permission:automations.view,automations.manage')->name('vocabulary');

    // The activity screen: what every rule did, not just one.
    Route::get('runs', [AutomationRuleController::class, 'allRuns'])
        ->middleware('permission:automations.view,automations.manage')->name('runs');

    Route::post('rules', [AutomationRuleController::class, 'store'])
        ->middleware('permission:automations.manage')->name('rules.store');

    Route::get('rules/{automationRule}', [AutomationRuleController::class, 'show'])
        ->middleware('permission:automations.view,automations.manage')->name('rules.show');

    Route::patch('rules/{automationRule}', [AutomationRuleController::class, 'update'])
        ->middleware('permission:automations.manage')->name('rules.update');

    Route::get('rules/{automationRule}/runs', [AutomationRuleController::class, 'runs'])
        ->middleware('permission:automations.view,automations.manage')->name('rules.runs');

    // Evaluate a rule against a real booking without doing anything.
    Route::post('rules/{automationRule}/test', [AutomationRuleController::class, 'test'])
        ->middleware('permission:automations.view,automations.manage')->name('rules.test');

    Route::delete('rules/{automationRule}', [AutomationRuleController::class, 'destroy'])
        ->middleware('permission:automations.manage')->name('rules.destroy');
});

/*
 * Templates sent at a point of every stay. Reading them is part of reading
 * the inbox; writing them is managing templates; switching one on also needs
 * the right to send, checked in the controller.
 */
Route::prefix('scheduled-templates')->name('scheduled-templates.')->group(function (): void {
    Route::get('/', [ScheduledTemplateController::class, 'index'])
        ->middleware('permission:templates.manage,messages.view')->name('index');
    Route::post('/', [ScheduledTemplateController::class, 'store'])
        ->middleware('permission:templates.manage')->name('store');
    // Round 8: one of the ready-made stay messages, created switched off.
    Route::post('from-preset', [ScheduledTemplateController::class, 'fromPreset'])
        ->middleware('permission:templates.manage')->name('from-preset');
    Route::patch('{messageTemplate}', [ScheduledTemplateController::class, 'update'])
        ->middleware('permission:templates.manage')->name('update');
    Route::post('{messageTemplate}/preview', [ScheduledTemplateController::class, 'preview'])
        ->middleware('permission:templates.manage')->name('preview');
    Route::post('{messageTemplate}/activate', [ScheduledTemplateController::class, 'activate'])
        ->middleware('permission:templates.manage')->name('activate');
    Route::post('{messageTemplate}/deactivate', [ScheduledTemplateController::class, 'deactivate'])
        ->middleware('permission:templates.manage')->name('deactivate');
});

/*
 * Notifications are addressed to one person, so these are scoped to the
 * authenticated user rather than gated on a permission: no permission makes
 * somebody else's bell yours to read or clear.
 */
Route::prefix('notifications')->name('notifications.')->group(function (): void {
    Route::get('/', [NotificationController::class, 'index'])->name('index');
    Route::get('unread-count', [NotificationController::class, 'unreadCount'])->name('unread-count');
    Route::get('preferences', [NotificationController::class, 'preferences'])->name('preferences');
    Route::put('preferences', [NotificationController::class, 'updatePreferences'])->name('preferences.update');
    Route::post('read-all', [NotificationController::class, 'markAllRead'])->name('read-all');
    Route::post('{notification}/read', [NotificationController::class, 'markRead'])->name('read');
    // What can be done about it from the bell now (a change request, a held
    // reply). Acting goes through the thread's own endpoints.
    Route::get('{notification}/action', [NotificationActionController::class, 'show'])->name('action');
});
