<?php

declare(strict_types=1);

namespace App\Domain\WhatsApp\Services;

use App\Domain\Channels\Models\ChannelAccount;
use App\Domain\Messaging\Models\Conversation;
use App\Domain\Messaging\Models\Message;
use App\Domain\Messaging\Services\ConversationService;
use App\Domain\WhatsApp\Exceptions\WhatsAppNotConnected;
use App\Domain\WhatsApp\Exceptions\WhatsAppRequestException;
use App\Domain\WhatsApp\Support\WhatsApp;
use Illuminate\Support\Facades\Cache;
use Illuminate\Validation\ValidationException;

/**
 * The number's approved message templates, the only messages WhatsApp lets
 * a business start, or send once the 24-hour window has closed.
 *
 * Read from Meta (GET /{business account}/message_templates) and kept for
 * five minutes per account. Only templates whose variable parts are all in
 * the body are offered: the composer fills body values, and a template that
 * also needs a header picture or a button value could not be sent from it.
 */
class WhatsAppTemplates
{
    private const CACHE_SECONDS = 300;

    /** Pages of a hundred read at most: more templates than anyone keeps. */
    private const PAGES = 5;

    /** Buttons that need nothing filled in to be sent. */
    private const STATIC_BUTTONS = ['QUICK_REPLY', 'PHONE_NUMBER', 'URL'];

    public function __construct(
        private readonly WhatsAppClient $client,
        private readonly WhatsAppConnections $connections,
        private readonly ConversationService $conversations,
    ) {}

    public static function forget(ChannelAccount $account): void
    {
        Cache::forget(self::cacheKey($account));
    }

    /**
     * The approved templates, as the API gives them.
     *
     * @return list<array{name: string, language: string, category: string, header: string|null, body: string, footer: string|null, parameters: int}>
     *
     * @throws WhatsAppNotConnected
     * @throws WhatsAppRequestException
     */
    public function list(ChannelAccount $account): array
    {
        return array_map(static fn (array $template): array => [
            'name' => $template['name'],
            'language' => $template['language'],
            'category' => $template['category'],
            'header' => $template['header'],
            'body' => $template['body'],
            'footer' => $template['footer'],
            'parameters' => count($template['placeholders']),
        ], $this->approved($account));
    }

    /**
     * Send an approved template on a WhatsApp conversation, open window or
     * not. Recorded as an ordinary outbound message whose words are the
     * template's, filled in.
     *
     * @param  list<string>  $parameters  the values for the placeholders, in order
     *
     * @throws ValidationException
     * @throws WhatsAppNotConnected
     */
    public function send(Conversation $conversation, string $name, string $language, array $parameters): Message
    {
        if ($conversation->channel !== WhatsApp::CHANNEL) {
            throw ValidationException::withMessages(['name' => 'Templates are sent on WhatsApp conversations only.']);
        }

        $account = $this->connections->forConversation($conversation);

        if (! $this->connections->canSend($account)) {
            throw new WhatsAppNotConnected;
        }

        $template = null;

        foreach ($this->approved($account) as $candidate) {
            if ($candidate['name'] === $name && $candidate['language'] === $language) {
                $template = $candidate;

                break;
            }
        }

        if ($template === null) {
            throw ValidationException::withMessages(['name' => 'That is not one of this number\'s approved templates. Choose one from the list.']);
        }

        $expected = count($template['placeholders']);

        if (count($parameters) !== $expected) {
            throw ValidationException::withMessages(['parameters' => [sprintf(
                'This template takes %d %s; %d %s given.',
                $expected,
                $expected === 1 ? 'value' : 'values',
                count($parameters),
                count($parameters) === 1 ? 'was' : 'were',
            )]]);
        }

        $parameters = array_values(array_map(static fn (mixed $value): string => trim((string) $value), $parameters));

        return $this->conversations->send($conversation, [
            'body' => $this->render($template, $parameters),
            'transport' => WhatsApp::TRANSPORT,
            'metadata' => ['whatsapp_template' => [
                'name' => $template['name'],
                'language' => $template['language'],
                'parameters' => $parameters,
                'placeholders' => $template['placeholders'],
                'named' => $template['named'],
            ]],
        ]);
    }

    /**
     * The template as the guest reads it: its header, body and footer, the
     * body's placeholders filled in.
     *
     * @param  array{header: string|null, body: string, footer: string|null, placeholders: list<string>}  $template
     * @param  list<string>  $parameters
     */
    public function render(array $template, array $parameters): string
    {
        $values = [];

        foreach ($template['placeholders'] as $index => $placeholder) {
            $values[$placeholder] = $parameters[$index] ?? '';
        }

        $body = (string) preg_replace_callback(
            '/\{\{\s*([A-Za-z0-9_]+)\s*\}\}/',
            static fn (array $match): string => $values[$match[1]] ?? $match[0],
            $template['body'],
        );

        return implode("\n\n", array_filter([$template['header'], $body, $template['footer']], static fn (?string $part): bool => $part !== null && trim($part) !== ''));
    }

    /**
     * @return list<array{name: string, language: string, category: string, header: string|null, body: string, footer: string|null, placeholders: list<string>, named: bool}>
     *
     * @throws WhatsAppNotConnected
     * @throws WhatsAppRequestException
     */
    private function approved(?ChannelAccount $account): array
    {
        if (! $this->connections->canSend($account) || ! is_string($account->settings['business_account_id'] ?? null)) {
            throw new WhatsAppNotConnected;
        }

        return Cache::remember(self::cacheKey($account), self::CACHE_SECONDS, fn (): array => $this->read($account));
    }

    /**
     * @return list<array{name: string, language: string, category: string, header: string|null, body: string, footer: string|null, placeholders: list<string>, named: bool}>
     *
     * @throws WhatsAppRequestException
     */
    private function read(ChannelAccount $account): array
    {
        $token = (string) $account->credential('access_token');
        $path = $account->settings['business_account_id'].'/message_templates';
        $templates = [];
        $after = null;

        for ($page = 0; $page < self::PAGES; $page++) {
            $answer = $this->client->get($token, $path, array_filter([
                'fields' => 'name,language,status,category,components',
                'status' => 'APPROVED',
                'limit' => 100,
                'after' => $after,
            ], static fn (mixed $value): bool => $value !== null));

            foreach (is_array($answer['data'] ?? null) ? $answer['data'] : [] as $row) {
                $template = is_array($row) ? $this->parse($row) : null;

                if ($template !== null) {
                    $templates[] = $template;
                }
            }

            $after = $answer['paging']['cursors']['after'] ?? null;

            if (empty($answer['paging']['next']) || ! is_string($after) || $after === '') {
                break;
            }
        }

        usort($templates, static fn (array $a, array $b): int => [$a['name'], $a['language']] <=> [$b['name'], $b['language']]);

        return $templates;
    }

    /**
     * One template from Meta's list, or null when it is not approved or needs
     * more than body values to be sent.
     *
     * @param  array<string, mixed>  $row
     * @return array{name: string, language: string, category: string, header: string|null, body: string, footer: string|null, placeholders: list<string>, named: bool}|null
     */
    private function parse(array $row): ?array
    {
        if (($row['status'] ?? 'APPROVED') !== 'APPROVED' || ! is_string($row['name'] ?? null) || ! is_string($row['language'] ?? null)) {
            return null;
        }

        $header = null;
        $body = null;
        $footer = null;

        foreach (is_array($row['components'] ?? null) ? $row['components'] : [] as $component) {
            $type = is_array($component) ? mb_strtoupper((string) ($component['type'] ?? '')) : '';

            switch ($type) {
                case 'HEADER':
                    if (mb_strtoupper((string) ($component['format'] ?? 'TEXT')) !== 'TEXT' || $this->placeholders((string) ($component['text'] ?? '')) !== []) {
                        return null;
                    }

                    $header = (string) ($component['text'] ?? '');

                    break;
                case 'BODY':
                    $body = (string) ($component['text'] ?? '');

                    break;
                case 'FOOTER':
                    $footer = (string) ($component['text'] ?? '');

                    break;
                case 'BUTTONS':
                    foreach (is_array($component['buttons'] ?? null) ? $component['buttons'] : [] as $button) {
                        $kind = is_array($button) ? mb_strtoupper((string) ($button['type'] ?? '')) : '';

                        if (! in_array($kind, self::STATIC_BUTTONS, true) || str_contains((string) ($button['url'] ?? ''), '{{')) {
                            return null;
                        }
                    }

                    break;
                default:
                    // A carousel, a limited-time offer or anything newer:
                    // not something the composer can fill in.
                    return null;
            }
        }

        if ($body === null || trim($body) === '') {
            return null;
        }

        $placeholders = $this->placeholders($body);
        $named = $placeholders !== [] && ! ctype_digit(implode('', $placeholders));

        if (! $named) {
            sort($placeholders, SORT_NUMERIC);
        }

        return [
            'name' => $row['name'],
            'language' => $row['language'],
            'category' => is_string($row['category'] ?? null) ? $row['category'] : 'UTILITY',
            'header' => $header === null || trim($header) === '' ? null : $header,
            'body' => $body,
            'footer' => $footer === null || trim($footer) === '' ? null : $footer,
            'placeholders' => array_values($placeholders),
            'named' => $named,
        ];
    }

    /**
     * The placeholders in a text, each once, in the order they first appear.
     *
     * @return list<string>
     */
    private function placeholders(string $text): array
    {
        preg_match_all('/\{\{\s*([A-Za-z0-9_]+)\s*\}\}/', $text, $matches);

        return array_values(array_unique($matches[1]));
    }

    /** Where an account's approved templates are kept between reads. */
    public static function cacheKey(ChannelAccount $account): string
    {
        return 'whatsapp:templates:'.$account->getKey();
    }
}
