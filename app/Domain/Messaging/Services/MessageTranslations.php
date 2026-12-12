<?php

declare(strict_types=1);

namespace App\Domain\Messaging\Services;

use App\Domain\Integrations\Contracts\AIProviderInterface;
use App\Domain\Integrations\Exceptions\AIProviderUnavailableException;
use App\Domain\Integrations\Registries\AIProviderRegistry;
use App\Domain\Messaging\Jobs\TranslateGuestMessages;
use App\Domain\Messaging\Models\Conversation;
use App\Domain\Messaging\Models\Message;
use App\Domain\Messaging\Support\AttachmentLines;
use App\Domain\Messaging\Support\LanguageGuess;
use App\Domain\Messaging\Support\Languages;
use App\Domain\Organization\Models\Organization;
use App\Support\Tenancy\TenantContext;
use Carbon\CarbonImmutable;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use Throwable;

/**
 * Guest messages in the account's own language, and replies in the guest's.
 *
 * ## Reading
 *
 * A guest message that is not in the account's language is translated once,
 * in the background, and the translation kept on the message as
 * `metadata.translation`:
 *
 * ```
 * {status: translated|same_language|failed, source_language, target_language,
 *  text (translated only), provider, model, translated_at|failed_at, body_hash}
 * ```
 *
 * The guest's own words are never replaced: the thread shows the translation
 * with the original a click away, and everything else that reads `body` —
 * the agent, the classifier, its highlights — keeps reading what the guest
 * wrote.
 *
 * Three things keep it cheap. What is plainly already in the account's
 * language is never sent anywhere ({@see LanguageGuess}). What is not is
 * asked about in one request that names the language *and* translates, or
 * says "same language" without writing the message out again. And it happens
 * once per message and language: a stored answer for the same words and the
 * same target is final, and a per-message lock stops two jobs asking at once.
 *
 * Fresh messages are queued as they land. History — a first import of months
 * of threads — is not: it is translated when somebody opens the thread, the
 * latest {@see THREAD_LIMIT} guest messages at a time, which is when anybody
 * needs it. An opt-in command (`messages:translate`) does the rest for
 * whoever wants it.
 *
 * ## Writing
 *
 * {@see translateReply()} turns what a person wrote into the guest's language
 * for them to read, edit and then send through the ordinary send. It sends
 * nothing itself.
 *
 * ## One chat at a time
 *
 * A conversation can differ from the account (`conversations.translation_mode`):
 * `on` translates that chat although the account does not, `off` hides the
 * translations of that chat although the account translates. Null, which is
 * every conversation until somebody flips the switch on it, follows the
 * account. {@see targetFor()} is the one place that answers.
 *
 * ## When there is no model
 *
 * Nothing is stored and nothing is faked. The local providers cannot
 * translate and say so, the thread says "Translation unavailable", and the
 * guest's words are shown as written.
 */
final class MessageTranslations
{
    /** How many of a thread's latest guest messages are translated when it is opened. */
    public const THREAD_LIMIT = 30;

    /**
     * How recent a message must be to be translated as it lands. Older ones
     * arriving now are history from an import, and wait to be opened.
     */
    public const FRESH_FOR_HOURS = 72;

    /** A translation that failed is asked for again after this long, when the thread is opened. */
    public const RETRY_AFTER_MINUTES = 30;

    /** The longest guest message sent for translation; the rest of a very long one is left out. */
    private const MAX_CHARACTERS = 6000;

    /** Where the account's choice is kept in `organizations.settings`. */
    public const SETTING = 'inbox.translate_into';

    /** The account chose not to translate guest messages. */
    public const OFF = 'off';

    /** One chat translated although the account does not translate. */
    public const CHAT_ON = 'on';

    /** One chat not translated although the account translates. */
    public const CHAT_OFF = 'off';

    public function __construct(
        private readonly AIProviderRegistry $providers,
        private readonly TenantContext $tenancy,
    ) {}

    // ------------------------------------------------------------------
    // The account's choice
    // ------------------------------------------------------------------

    /**
     * What the account chose: a language code, {@see OFF}, or null for "the
     * account's own language", which is where every account starts.
     */
    public function chosen(Organization $organization): ?string
    {
        $chosen = $organization->setting(self::SETTING);

        return is_string($chosen) && $chosen !== '' ? $chosen : null;
    }

    /** The account's own language: its locale's primary language. */
    public function accountLanguage(Organization $organization): string
    {
        return Languages::normalise((string) $organization->locale) ?? 'en';
    }

    /**
     * The language guest messages are translated into, or null when the
     * account switched translation off.
     */
    public function target(Organization $organization): ?string
    {
        $chosen = $this->chosen($organization);

        if ($chosen === self::OFF) {
            return null;
        }

        return Languages::normalise($chosen) ?? $this->accountLanguage($organization);
    }

    /**
     * The language one chat's guest messages are translated into, or null
     * when that chat is not translated: the account's choice, unless somebody
     * turned translation on or off for this chat alone.
     */
    public function targetFor(Organization $organization, ?Conversation $conversation): ?string
    {
        $mode = $conversation?->getAttribute('translation_mode');
        $target = $this->target($organization);

        if ($mode === self::CHAT_OFF) {
            return null;
        }

        if ($mode === self::CHAT_ON && $target === null) {
            return $this->accountLanguage($organization);
        }

        return $target;
    }

    /**
     * What to store on the conversation for "translate this chat" being
     * switched on or off: only how it differs from the account, so a chat
     * that agrees with the account goes back to following it.
     */
    public function chatModeFor(Organization $organization, bool $enabled): ?string
    {
        $accountTranslates = $this->target($organization) !== null;

        if ($enabled === $accountTranslates) {
            return null;
        }

        return $enabled ? self::CHAT_ON : self::CHAT_OFF;
    }

    /**
     * The account's AI provider: the deployment's, never a property's own
     * bot. A bot answers guest questions; it has no way to translate, and
     * translating is not answering anybody.
     */
    public function provider(): AIProviderInterface
    {
        return $this->providers->default();
    }

    public function available(): bool
    {
        return $this->provider()->isLive();
    }

    /** Why there are no translations, phrased for a person; null when there are. */
    public function unavailableReason(): ?string
    {
        $provider = $this->provider();

        if ($provider->isLive()) {
            return null;
        }

        return $provider->simulationReason() ?? 'No language model is configured, so messages are shown as written.';
    }

    // ------------------------------------------------------------------
    // Reading
    // ------------------------------------------------------------------

    /**
     * Whether a message is a guest's, has words in it, is not plainly in the
     * target language already, and has no answer for those words and that
     * language yet. A failed attempt counts as an answer unless
     * `$retryFailed` is set and it failed long enough ago.
     */
    public function needs(Message $message, string $target, bool $retryFailed = false): bool
    {
        if ($message->direction !== Message::INBOUND || $message->is_internal_note || $message->author_type !== 'guest') {
            return false;
        }

        $body = $this->words($message);

        if ($body === '' || LanguageGuess::hasNoWords($body) || LanguageGuess::isPlainly($body, $target)) {
            return false;
        }

        $done = $message->metadata['translation'] ?? null;

        if (! is_array($done) || ($done['target_language'] ?? null) !== $target || ($done['body_hash'] ?? null) !== $this->hash($body)) {
            return true;
        }

        if (($done['status'] ?? null) !== 'failed') {
            return false;
        }

        $failedAt = is_string($done['failed_at'] ?? null) ? CarbonImmutable::parse($done['failed_at']) : null;

        return $retryFailed && ($failedAt === null || $failedAt->lessThan(now()->subMinutes(self::RETRY_AFTER_MINUTES)));
    }

    /**
     * A message that just arrived: queued for translation after the write
     * commits, if it is one to translate. Never in the request or the
     * channel pull that recorded it.
     */
    public function afterInbound(Message $message): void
    {
        $organization = $this->tenancy->organization();

        if ($organization === null || $organization->getKey() !== $message->organization_id) {
            $organization = $this->tenancy->withoutScope(
                fn (): ?Organization => Organization::query()->find($message->organization_id),
            );
        }

        if ($organization === null) {
            return;
        }

        $target = $this->targetFor($organization, $this->conversationOf($message));

        if ($target === null || ! $this->available()) {
            return;
        }

        $written = $message->sent_at ?? $message->created_at ?? now();

        if ($written->lessThan(now()->subHours(self::FRESH_FOR_HOURS)) || ! $this->needs($message, $target)) {
            return;
        }

        TranslateGuestMessages::dispatch((string) $organization->getKey(), (string) $message->conversation_id, [(string) $message->getKey()])
            ->afterCommit();
    }

    /**
     * A thread somebody opened: its latest guest messages that still need
     * translating are queued, at most {@see THREAD_LIMIT}. Returns how many.
     */
    public function queueForThread(Conversation $conversation): int
    {
        $organization = $this->tenancy->organization();
        $target = $organization === null ? null : $this->targetFor($organization, $conversation);

        if ($organization === null || $target === null || ! $this->available()) {
            return 0;
        }

        $ids = $this->recentGuestMessages($conversation)
            ->filter(fn (Message $message): bool => $this->needs($message, $target, retryFailed: true))
            ->map(fn (Message $message): string => (string) $message->getKey())
            ->values()
            ->all();

        if ($ids !== []) {
            TranslateGuestMessages::dispatch((string) $organization->getKey(), (string) $conversation->getKey(), $ids);
        }

        return count($ids);
    }

    /**
     * Translate one message, once, and keep the answer on it.
     *
     * Returns the status stored, or null when nothing was: no model, already
     * answered, another job holding the message, or a chat somebody turned
     * translation off for. Pass the conversation when it is at hand; it is
     * read otherwise.
     */
    public function translate(Message $message, ?Conversation $conversation = null): ?string
    {
        $organization = $this->tenancy->organization();
        $target = $organization === null ? null : $this->targetFor($organization, $conversation ?? $this->conversationOf($message));
        $provider = $this->provider();

        if ($target === null || ! $provider->isLive()) {
            return null;
        }

        $lock = Cache::lock('message-translation:'.$message->getKey(), 120);

        if (! $lock->get()) {
            return null;
        }

        try {
            $message->refresh();

            if (! $this->needs($message, $target, retryFailed: true)) {
                return null;
            }

            $body = $this->words($message);
            $record = ['target_language' => $target, 'provider' => $provider->key(), 'body_hash' => $this->hash($body)];

            try {
                $result = $provider->translateGuestMessage(Str::limit($body, self::MAX_CHARACTERS, ''), $target);
            } catch (Throwable $exception) {
                // The reason stays in the log; the thread only says the
                // translation is unavailable, and asks again later.
                Log::info('A guest message could not be translated.', [
                    'message_id' => $message->getKey(),
                    'exception_type' => $exception::class,
                ]);

                $this->store($message, ['status' => 'failed', 'failed_at' => now()->toIso8601String()] + $record);

                return 'failed';
            }

            $source = Languages::normalise($result->sourceLanguage);
            $text = trim($result->text);
            $same = $result->sameLanguage || $source === $target || $text === '' || $text === $body;

            $this->store($message, ($same
                ? ['status' => 'same_language', 'source_language' => $source ?? $target]
                : [
                    'status' => 'translated',
                    'source_language' => $source,
                    'source_language_name' => Languages::name($source, $result->sourceLanguageName),
                    'text' => $text,
                ]) + $record + ['model' => $result->model, 'translated_at' => now()->toIso8601String()]);

            return $same ? 'same_language' : 'translated';
        } finally {
            $lock->release();
        }
    }

    /**
     * The opened thread's translation state, for the screen.
     *
     * `pending` counts the guest messages the thread is waiting on, so the
     * screen knows to look again shortly; `guest_language` is the language
     * the guest last wrote in, which is what a reply is offered in.
     *
     * @param  Collection<int, Message>  $messages
     * @return array<string, mixed>
     */
    public function threadState(Conversation $conversation, Collection $messages): array
    {
        $organization = $this->tenancy->organization();
        $target = $organization === null ? null : $this->targetFor($organization, $conversation);
        $accountTarget = $organization === null ? null : $this->target($organization);
        $available = $target !== null && $this->available();

        $guest = $target === null ? null : $this->guestLanguage($messages, $target);

        $pending = ! $available ? 0 : $messages
            ->filter(fn (Message $message): bool => $message->direction === Message::INBOUND && ! $message->is_internal_note)
            ->sortByDesc(fn (Message $message): string => (string) $message->created_at?->toIso8601String())
            ->take(self::THREAD_LIMIT)
            ->filter(fn (Message $message): bool => $this->needs($message, $target, retryFailed: true))
            ->count();

        return [
            'available' => $available,
            'reason' => $target === null ? null : $this->unavailableReason(),
            'target_language' => $target,
            'target_language_name' => Languages::name($target),
            'guest_language' => $guest,
            'guest_language_name' => $guest === null ? null : $this->guestLanguageName($messages, $guest),
            'pending' => $pending,
            // The per-chat switch: whether this chat is translated, whether
            // the account translates, and how this chat differs (null when
            // it follows the account).
            'enabled' => $target !== null,
            'account_enabled' => $accountTarget !== null,
            'chat_mode' => $conversation->getAttribute('translation_mode'),
            'model_available' => $this->available(),
            'model_reason' => $this->unavailableReason(),
        ];
    }

    /**
     * The translation of a thread's latest message, for the inbox list, if it
     * is still the latest and still in the language the account reads.
     *
     * @return array{text: string, source_language: string|null, source_language_name: string|null}|null
     */
    public function listPreview(Conversation $conversation): ?array
    {
        $stored = $conversation->metadata['last_message_translation'] ?? null;
        $organization = $this->tenancy->organization();

        if (! is_array($stored) || $organization === null || $conversation->last_message_at === null) {
            return null;
        }

        if (($stored['at'] ?? null) !== $conversation->last_message_at->toIso8601String()
            || ($stored['target_language'] ?? null) !== $this->targetFor($organization, $conversation)) {
            return null;
        }

        return [
            'text' => (string) ($stored['text'] ?? ''),
            'source_language' => $stored['source_language'] ?? null,
            'source_language_name' => Languages::name($stored['source_language'] ?? null, $stored['source_language_name'] ?? null),
        ];
    }

    // ------------------------------------------------------------------
    // Writing
    // ------------------------------------------------------------------

    /**
     * A reply a person wrote, in the guest's language, for them to read and
     * edit before anything is sent. Sends nothing.
     *
     * @return array{data: array<string, string>|null, reason: string|null}
     */
    public function translateReply(Conversation $conversation, string $text, ?string $language = null): array
    {
        $organization = $this->tenancy->organizationOrFail();
        $source = $this->target($organization) ?? $this->accountLanguage($organization);
        $target = Languages::normalise($language) ?? $this->latestGuestLanguage($conversation, $source);

        if ($target === null) {
            return ['data' => null, 'reason' => 'This guest’s language is not known yet, so there is nothing to translate into.'];
        }

        if ($target === $source) {
            return ['data' => null, 'reason' => sprintf('The guest writes in %s, the language you write in.', Languages::name($target))];
        }

        $provider = $this->provider();

        if (! $provider->isLive()) {
            return ['data' => null, 'reason' => 'Translation unavailable. '.$this->unavailableReason()];
        }

        try {
            $completion = $provider->translate($text, (string) Languages::name($target), Languages::name($source));
        } catch (AIProviderUnavailableException $exception) {
            return ['data' => null, 'reason' => 'Translation unavailable. '.$exception->getMessage()];
        } catch (Throwable $exception) {
            Log::warning('A reply could not be translated.', [
                'conversation_id' => $conversation->getKey(),
                'exception_type' => $exception::class,
            ]);

            return ['data' => null, 'reason' => 'Translation unavailable. Please try again shortly.'];
        }

        $translated = trim($completion->text);

        if ($translated === '') {
            return ['data' => null, 'reason' => 'Translation unavailable. Nothing came back to show you.'];
        }

        return ['data' => [
            'text' => $translated,
            'source_language' => $source,
            'source_language_name' => (string) Languages::name($source),
            'target_language' => $target,
            'target_language_name' => (string) Languages::name($target),
            'provider' => $completion->provider,
        ], 'reason' => null];
    }

    /**
     * What a reply sent in the guest's language keeps: the words the person
     * wrote, in which language, and whether they changed the translation.
     *
     * @param  array<string, mixed>  $translation
     * @return array<string, mixed>
     */
    public static function sentRecord(array $translation, ?string $byUserId): array
    {
        $source = Languages::normalise((string) ($translation['source_language'] ?? ''));
        $target = Languages::normalise((string) ($translation['target_language'] ?? ''));

        return array_filter([
            'original' => (string) ($translation['original'] ?? ''),
            'source_language' => $source,
            'target_language' => $target,
            'provider' => isset($translation['provider']) ? (string) $translation['provider'] : null,
            'edited' => (bool) ($translation['edited'] ?? false),
            'confirmed_by_id' => $byUserId,
            'confirmed_at' => now()->toIso8601String(),
        ], fn (mixed $value): bool => $value !== null);
    }

    // ------------------------------------------------------------------
    // Internals
    // ------------------------------------------------------------------

    /**
     * The message's conversation, for its per-chat translation choice: the
     * loaded one when there is one, otherwise only the column that matters,
     * read across accounts because a channel pull can run outside one.
     */
    private function conversationOf(Message $message): ?Conversation
    {
        if ($message->relationLoaded('conversation')) {
            return $message->getRelation('conversation');
        }

        if ($message->conversation_id === null) {
            return null;
        }

        return $this->tenancy->withoutScope(fn (): ?Conversation => Conversation::query()
            ->where('organization_id', $message->organization_id)
            ->whereKey($message->conversation_id)
            ->first(['id', 'organization_id', 'translation_mode']));
    }

    /**
     * The thread's latest guest messages, newest first.
     *
     * @return Collection<int, Message>
     */
    private function recentGuestMessages(Conversation $conversation): Collection
    {
        return Message::query()
            ->where('conversation_id', $conversation->getKey())
            ->where('direction', Message::INBOUND)
            ->where('is_internal_note', false)
            ->orderByDesc('created_at')
            ->orderByDesc('id')
            ->limit(self::THREAD_LIMIT)
            ->get(['id', 'organization_id', 'conversation_id', 'direction', 'author_type', 'is_internal_note', 'channel', 'body', 'metadata', 'created_at']);
    }

    /**
     * The language the guest last wrote in, as their latest message with an
     * answer for this target says.
     *
     * @param  Collection<int, Message>  $messages
     */
    private function guestLanguage(Collection $messages, string $target): ?string
    {
        $latest = $messages
            ->filter(fn (Message $message): bool => $message->direction === Message::INBOUND
                && ! $message->is_internal_note
                && in_array($message->metadata['translation']['status'] ?? null, ['translated', 'same_language'], true)
                && ($message->metadata['translation']['target_language'] ?? null) === $target)
            ->sortByDesc(fn (Message $message): string => (string) $message->created_at?->toIso8601String())
            ->first();

        return $latest === null ? null : Languages::normalise($latest->metadata['translation']['source_language'] ?? null);
    }

    /** @param  Collection<int, Message>  $messages */
    private function guestLanguageName(Collection $messages, string $language): ?string
    {
        $named = $messages->first(fn (Message $message): bool => ($message->metadata['translation']['source_language'] ?? null) === $language);

        return Languages::name($language, $named?->metadata['translation']['source_language_name'] ?? null);
    }

    private function latestGuestLanguage(Conversation $conversation, string $target): ?string
    {
        return $this->guestLanguage($this->recentGuestMessages($conversation), $target);
    }

    /**
     * Written under a row lock, so a delivery status or an agent's note
     * landing on the same message at the same moment is not lost.
     *
     * @param  array<string, mixed>  $record
     */
    private function store(Message $message, array $record): void
    {
        DB::transaction(function () use ($message, $record): void {
            $fresh = Message::query()->whereKey($message->getKey())->lockForUpdate()->first();

            if ($fresh === null) {
                return;
            }

            $metadata = $fresh->metadata ?? [];
            $metadata['translation'] = $record;
            $fresh->metadata = $metadata;
            $fresh->save();

            $message->setRawAttributes($fresh->getAttributes(), true);

            if ($record['status'] === 'translated') {
                $this->rememberForList($fresh, $record);
            }
        });
    }

    /**
     * Kept on the thread when the message is its latest, so the inbox list
     * can show the translated line without reading a single message.
     *
     * @param  array<string, mixed>  $record
     */
    private function rememberForList(Message $message, array $record): void
    {
        $conversation = Conversation::query()->whereKey($message->conversation_id)->lockForUpdate()->first();
        $at = $message->created_at?->toIso8601String();

        if ($conversation === null || $at === null || $conversation->last_message_at?->toIso8601String() !== $at) {
            return;
        }

        $metadata = $conversation->metadata ?? [];
        $metadata['last_message_translation'] = [
            'message_id' => $message->getKey(),
            'at' => $at,
            'text' => Str::limit(trim(strip_tags((string) $record['text'])), 250),
            'source_language' => $record['source_language'] ?? null,
            'source_language_name' => $record['source_language_name'] ?? null,
            'target_language' => $record['target_language'],
        ];
        $conversation->metadata = $metadata;
        $conversation->save();
    }

    /**
     * The guest's own words: a Channex message's trailing lines naming its
     * photos and files are shown as files, so they are neither sent to the
     * model nor repeated in the translation.
     */
    private function words(Message $message): string
    {
        $body = (string) $message->body;

        if (AttachmentLines::appliesTo($message->channel, (bool) $message->is_internal_note)) {
            $body = AttachmentLines::split($body)['text'];
        }

        return trim($body);
    }

    private function hash(string $body): string
    {
        return sha1($body);
    }
}
