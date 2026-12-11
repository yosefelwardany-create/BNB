<?php

declare(strict_types=1);

namespace Tests\Unit\Messaging;

use App\Domain\Messaging\Support\AttachmentLines;
use PHPUnit\Framework\TestCase;

/**
 * The `Attachment: <link>` lines Channex messages were stored with, read as
 * files: only the trailing ones, the words above them untouched.
 */
class AttachmentLinesTest extends TestCase
{
    private const BASE = 'https://channex.example.test/api/v1';

    public function test_the_trailing_lines_are_taken_and_the_words_are_a_prefix_of_the_body(): void
    {
        $body = "Two photos of the door.\nAttachment: ".self::BASE."/attachments/a.jpg\nAttachment: ".self::BASE.'/attachments/b';

        $split = AttachmentLines::split($body);

        $this->assertSame('Two photos of the door.', $split['text']);
        $this->assertSame([self::BASE.'/attachments/a.jpg', self::BASE.'/attachments/b'], $split['links']);
        // So a character position into the words is still right.
        $this->assertStringStartsWith($split['text'], $body);
    }

    public function test_a_body_that_is_only_lines_has_no_words(): void
    {
        $this->assertSame(['text' => '', 'links' => [self::BASE.'/attachments/a.jpg']], AttachmentLines::split('Attachment: '.self::BASE.'/attachments/a.jpg'));
    }

    public function test_a_guest_who_writes_the_word_keeps_their_words(): void
    {
        foreach ([
            'Attachment: see the photo I sent',
            "Attachment: https://example.com/a.jpg\nthanks!",
            'I added an Attachment: https://example.com/a.jpg',
            'Attachment: https://example.com/a b.jpg',
        ] as $body) {
            $this->assertSame(['text' => $body, 'links' => []], AttachmentLines::split($body), $body);
        }
    }

    public function test_only_channel_messages_carry_the_lines(): void
    {
        $this->assertTrue(AttachmentLines::appliesTo('channex'));
        $this->assertFalse(AttachmentLines::appliesTo('channex', isInternalNote: true));
        $this->assertFalse(AttachmentLines::appliesTo('hostex'));
        $this->assertFalse(AttachmentLines::appliesTo('email'));
        $this->assertFalse(AttachmentLines::appliesTo(null));
    }

    public function test_a_name_is_taken_from_a_link_only_when_it_looks_like_one(): void
    {
        $this->assertSame('passport scan.pdf', AttachmentLines::nameFromLink(self::BASE.'/attachments/passport%20scan.pdf'));
        $this->assertNull(AttachmentLines::nameFromLink(self::BASE.'/attachments/0f9e8d7c'));
    }

    public function test_the_list_says_what_came_rather_than_the_link(): void
    {
        $this->assertSame('Thanks · Photo', AttachmentLines::preview("Thanks\nAttachment: ".self::BASE.'/a.jpg', 'channex'));
        $this->assertSame('2 photos, File: menu.pdf', AttachmentLines::preview('Attachment: '.self::BASE."/a.jpg\nAttachment: ".self::BASE."/b.png\nAttachment: ".self::BASE.'/menu.pdf', 'channex'));
        $this->assertSame('Attachment', AttachmentLines::preview('Attachment: '.self::BASE.'/0f9e', 'channex'));
        // An email that happens to end that way is left as written.
        $this->assertSame('Attachment: https://example.com/a.jpg', AttachmentLines::preview('Attachment: https://example.com/a.jpg', 'email'));
    }

    public function test_a_stored_preview_cut_short_inside_a_link_still_reads_as_a_file(): void
    {
        $this->assertSame('Thanks! · File: menu.pdf, Attachment', AttachmentLines::storedPreview("Thanks!\nAttachment: ".self::BASE."/menu.pdf\nAttachment: ".self::BASE.'/attachm...', 'channex'));
        $this->assertSame('Thanks! · Attachment', AttachmentLines::storedPreview("Thanks!\nAttach...", 'channex'));
        // Words cut short are words.
        $this->assertSame('We will attach...', AttachmentLines::storedPreview('We will attach...', 'channex'));
        $this->assertNull(AttachmentLines::storedPreview(null, 'channex'));
    }
}
