<?php

declare(strict_types=1);

namespace App\Domain\Messaging\Support;

use App\Domain\Messaging\Models\MessageAttachment;
use Illuminate\Support\Collection;

/**
 * The `Attachment: <link>` lines a Channex message carries, read as the
 * attachments they stand for.
 *
 * Channex gives a message's files as links under its API, and the import has
 * always written one line per file after the guest's words. Those lines stay
 * in what is stored, deliberately: the inbox's search, the classifier, the
 * agent and the round-five marks (character positions into the stored words)
 * all read the body as it is, and a message that is only a photo would
 * otherwise have no words at all and not be imported. So they are kept, and
 * every screen reads them through here instead of showing them.
 *
 * Only the lines at the very end are taken, and only on a channel message:
 * the guest's own words above them are left exactly as they are (so a
 * position into them is still right), and a guest who types "Attachment:"
 * into a sentence, or staff in a note, is not turned into a file.
 */
final class AttachmentLines
{
    public const PREFIX = 'Attachment: ';

    /** The channels whose imported messages carry these lines. */
    public const CHANNELS = ['channex'];

    private const LINE = '/^Attachment: (https?:\/\/\S+)$/';

    /** Whether a message on this channel can carry the lines at all. */
    public static function appliesTo(?string $channel, bool $isInternalNote = false): bool
    {
        return ! $isInternalNote && in_array($channel, self::CHANNELS, true);
    }

    /**
     * The words before the lines, unchanged, and the links in order.
     *
     * @return array{text: string, links: list<string>}
     */
    public static function split(string $body): array
    {
        $lines = explode("\n", $body);
        $links = [];

        while ($lines !== [] && preg_match(self::LINE, rtrim((string) end($lines), "\r"), $match) === 1) {
            array_unshift($links, $match[1]);
            array_pop($lines);
        }

        return ['text' => implode("\n", $lines), 'links' => $links];
    }

    /**
     * A file's name, as far as its link tells: the last part of the path when
     * it looks like a file name, else null.
     */
    public static function nameFromLink(string $link): ?string
    {
        $path = parse_url($link, PHP_URL_PATH);

        if (! is_string($path) || $path === '') {
            return null;
        }

        $name = rawurldecode(basename($path));

        return AttachmentTypes::extensionOf($name) !== null && mb_strlen($name) <= 120 ? $name : null;
    }

    /**
     * A message as one line in a list: its words, then what came with them.
     *
     * @param  Collection<int, MessageAttachment>|null  $files  loaded rows, when there are
     */
    public static function preview(string $body, ?string $channel, ?Collection $files = null, bool $isInternalNote = false): string
    {
        $text = $body;
        $items = [];

        if (self::appliesTo($channel, $isInternalNote)) {
            $split = self::split($body);
            $text = $split['text'];

            foreach ($split['links'] as $link) {
                $row = $files?->first(fn (MessageAttachment $file): bool => $file->external_reference === $link);
                $name = $row?->name ?? self::nameFromLink($link);
                $items[] = [$row?->kind ?? AttachmentTypes::kindOf(null, $name), $name];
            }
        }

        foreach ($files ?? [] as $file) {
            if ($file->source === MessageAttachment::SOURCE_UPLOAD) {
                $items[] = [$file->kind, $file->name];
            }
        }

        return self::join(trim($text), self::label($items));
    }

    /**
     * A preview already stored on a conversation, written before previews
     * knew about files: its `Attachment:` lines, the last perhaps cut short
     * by the preview's length, become "Photo" or "File: name.pdf".
     */
    public static function storedPreview(?string $preview, ?string $channel): ?string
    {
        if ($preview === null || ! self::appliesTo($channel) || ! str_contains($preview, 'Attach')) {
            return $preview;
        }

        $lines = explode("\n", $preview);
        $items = [];

        while ($lines !== []) {
            $line = rtrim((string) end($lines), "\r");
            $cut = str_ends_with($line, '...') ? mb_substr($line, 0, -3) : null;

            if (preg_match('/^Attachment: (https?:\/\/\S+)$/', $line, $match) === 1 && $cut === null) {
                $name = self::nameFromLink($match[1]);
                array_unshift($items, [AttachmentTypes::kindOf(null, $name), $name]);
            } elseif ($cut !== null && self::isCutShort($cut)) {
                // Cut short: its link is not all there, so what it is is not known.
                array_unshift($items, [MessageAttachment::KIND_UNKNOWN, null]);
            } else {
                break;
            }

            array_pop($lines);
        }

        return $items === [] ? $preview : self::join(trim(implode("\n", $lines)), self::label($items));
    }

    /**
     * "Photo", "3 photos", "File: menu.pdf", "2 files", "Attachment", in that
     * order, joined.
     *
     * @param  list<array{0: string, 1: ?string}>  $items  kind and name
     */
    public static function label(array $items): string
    {
        $images = array_values(array_filter($items, static fn (array $item): bool => $item[0] === MessageAttachment::KIND_IMAGE));
        $files = array_values(array_filter($items, static fn (array $item): bool => $item[0] === MessageAttachment::KIND_FILE));
        $unknown = count($items) - count($images) - count($files);

        $parts = [];

        if ($images !== []) {
            $parts[] = count($images) === 1 ? 'Photo' : count($images).' photos';
        }

        if ($files !== []) {
            $parts[] = count($files) === 1 ? 'File: '.($files[0][1] ?? 'file') : count($files).' files';
        }

        if ($unknown > 0) {
            $parts[] = $unknown === 1 ? 'Attachment' : $unknown.' attachments';
        }

        return implode(', ', $parts);
    }

    /**
     * A line the preview's length cut off, with its "..." taken away: the
     * start of a link, or (at least "Attach") of the word before it.
     */
    private static function isCutShort(string $cut): bool
    {
        if (str_starts_with($cut, self::PREFIX)) {
            return preg_match('/^\S*$/', mb_substr($cut, mb_strlen(self::PREFIX))) === 1;
        }

        return mb_strlen($cut) >= 6 && str_starts_with(self::PREFIX, $cut);
    }

    private static function join(string $text, string $label): string
    {
        if ($label === '') {
            return $text;
        }

        return $text === '' ? $label : $text.' · '.$label;
    }
}
