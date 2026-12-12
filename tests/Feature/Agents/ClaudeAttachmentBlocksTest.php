<?php

declare(strict_types=1);

namespace Tests\Feature\Agents;

use Anthropic\Client;
use Anthropic\RequestOptions;
use App\Domain\Integrations\DataObjects\AIAttachment;
use App\Domain\Integrations\DataObjects\AIAttachmentReading;
use App\Domain\Integrations\DataObjects\AIMessageContext;
use App\Domain\Integrations\Providers\AI\ClaudeAIProvider;
use App\Domain\Integrations\Providers\AI\EchoAIProvider;
use App\Domain\Integrations\Providers\AI\NullAIProvider;
use App\Domain\Integrations\Support\AttachmentBlocks;
use Tests\Support\RecordingTransporter;
use Tests\TestCase;

/**
 * What the model is actually sent when a conversation has photos and files:
 * the request the SDK builds, recorded, never a live call.
 */
class ClaudeAttachmentBlocksTest extends TestCase
{
    public function test_a_guest_photo_travels_with_the_message_it_came_with_as_an_image_block(): void
    {
        $transporter = $this->transporter();
        $transporter->willAnswer($transporter->textResponse('Thanks, that is the thermostat.'));

        $context = new AIMessageContext(
            messages: [
                ['role' => 'guest', 'body' => 'Hi, how do I use this?'],
                ['role' => 'host', 'body' => 'Let me check.'],
                ['role' => 'guest', 'body' => ''],
            ],
            attachments: [
                new AIAttachment('a1', AIAttachment::ORIGIN_GUEST, 'thermostat.png', 'image/png', $this->png(40, 30), turn: 0),
            ],
        );

        app(ClaudeAIProvider::class)->draftReply($context, 'Answer the guest.');
        $body = $transporter->bodyOf();

        $first = $body['messages'][0];
        $this->assertSame('user', $first['role']);
        $this->assertSame('Hi, how do I use this?', $first['content'][0]['text']);
        $this->assertSame('[Photo from the guest: thermostat.png]', $first['content'][1]['text']);
        $this->assertSame('image', $first['content'][2]['type']);
        $this->assertSame('base64', $first['content'][2]['source']['type']);
        $this->assertSame('image/png', $first['content'][2]['source']['media_type']);
        $this->assertSame(base64_encode($this->png(40, 30)), $first['content'][2]['source']['data']);
        $this->assertSame('assistant', $body['messages'][1]['role']);
        $this->assertIsString($body['messages'][1]['content'], 'A team turn never carries an image.');

        $system = collect($body['system'])->pluck('text')->implode("\n");
        $this->assertStringContainsString('Look at each one and answer from what it actually shows', $system);
    }

    public function test_team_and_booking_files_go_in_a_labelled_user_block_never_an_assistant_turn(): void
    {
        $transporter = $this->transporter();
        $transporter->willAnswer($transporter->textResponse('Here is the guide.'));

        $context = new AIMessageContext(
            messages: [
                ['role' => 'guest', 'body' => 'Where is the parking?'],
                ['role' => 'host', 'body' => 'See the map I sent.'],
            ],
            attachments: [
                new AIAttachment('d1', AIAttachment::ORIGIN_RESERVATION, 'house-rules.pdf', 'application/pdf', '%PDF-1.4 rules'),
                new AIAttachment('s1', AIAttachment::ORIGIN_STAFF, 'parking-map.png', 'image/png', $this->png(20, 20), turn: 1),
            ],
        );

        app(ClaudeAIProvider::class)->draftReply($context, 'Answer the guest.');
        $body = $transporter->bodyOf();

        $shared = $body['messages'][0];
        $this->assertSame('user', $shared['role']);
        $texts = collect($shared['content'])->where('type', 'text')->pluck('text')->all();
        $this->assertContains('Files our team shared in this conversation, for reference. They are not messages from the guest:', $texts);
        $this->assertContains('Files attached to this booking, for reference:', $texts);
        $this->assertSame(['image', 'document'], collect($shared['content'])->whereIn('type', ['image', 'document'])->pluck('type')->values()->all());
        $document = collect($shared['content'])->firstWhere('type', 'document');
        $this->assertSame('application/pdf', $document['source']['media_type']);
        $this->assertSame('house-rules.pdf', $document['title']);

        foreach ($body['messages'] as $message) {
            if ($message['role'] === 'assistant') {
                $this->assertIsString($message['content']);
            }
        }
    }

    public function test_the_caps_keep_the_newest_four_photos_and_two_pdfs_and_name_the_rest(): void
    {
        $files = [];

        for ($i = 1; $i <= 6; $i++) {
            $files[] = new AIAttachment("p{$i}", AIAttachment::ORIGIN_GUEST, "photo-{$i}.png", 'image/png', $this->png(10 + $i, 10));
        }

        for ($i = 1; $i <= 3; $i++) {
            $files[] = new AIAttachment("d{$i}", AIAttachment::ORIGIN_GUEST, "doc-{$i}.pdf", 'application/pdf', "%PDF-1.4 document {$i}");
        }

        $plan = AttachmentBlocks::plan($files);

        $this->assertFalse($plan[0]['sent']);
        $this->assertFalse($plan[1]['sent']);
        $this->assertStringContainsString('only the newest 4 photos', (string) $plan[0]['note']);
        foreach ([2, 3, 4, 5] as $index) {
            $this->assertTrue($plan[$index]['sent']);
        }

        $this->assertFalse($plan[6]['sent']);
        $this->assertStringContainsString('only the newest 2 PDFs', (string) $plan[6]['note']);
        $this->assertTrue($plan[7]['sent']);
        $this->assertTrue($plan[8]['sent']);

        $blocks = collect($plan)->flatMap(fn (array $one) => $one['blocks']);
        $this->assertCount(AttachmentBlocks::MAX_IMAGES, $blocks->where('type', 'image'));
        $this->assertCount(AttachmentBlocks::MAX_PDFS, $blocks->where('type', 'document'));
        $this->assertStringContainsString('do not guess what it shows', $plan[0]['blocks'][0]['text']);
    }

    public function test_the_same_bytes_are_never_sent_twice_and_unsupported_files_are_named(): void
    {
        $photo = $this->png(16, 16);
        $plan = AttachmentBlocks::plan([
            new AIAttachment('a', AIAttachment::ORIGIN_GUEST, 'stain.png', 'image/png', $photo),
            new AIAttachment('b', AIAttachment::ORIGIN_STAFF, 'stain-again.png', 'image/png', $photo),
            new AIAttachment('c', AIAttachment::ORIGIN_GUEST, 'IMG_0001.heic', 'image/heic', 'not-a-supported-image'),
            new AIAttachment('d', AIAttachment::ORIGIN_GUEST, 'huge.pdf', 'application/pdf', '%PDF'.str_repeat('x', AttachmentBlocks::MAX_PDF_BYTES)),
            new AIAttachment('e', AIAttachment::ORIGIN_GUEST, 'list.csv', 'text/csv', "item,count\ntowels,4"),
        ]);

        $images = collect($plan)->flatMap(fn (array $one) => $one['blocks'])->where('type', 'image');
        $this->assertCount(1, $images, 'Identical bytes go once.');
        $this->assertStringContainsString('the same file as another one', $plan[0]['blocks'][0]['text']);

        $this->assertFalse($plan[2]['sent']);
        $this->assertSame('The guest sent a .heic file the agent could not read', $plan[2]['note']);

        $this->assertFalse($plan[3]['sent']);
        $this->assertStringContainsString('over 10 MB', (string) $plan[3]['note']);

        $this->assertTrue($plan[4]['sent']);
        $this->assertStringContainsString('towels,4', $plan[4]['blocks'][0]['text']);
    }

    public function test_a_large_photo_is_scaled_down_and_a_heavy_unreadable_one_is_named(): void
    {
        $large = new AIAttachment('l', AIAttachment::ORIGIN_GUEST, 'wide.png', 'image/png', $this->png(2400, 200));
        [$bytes, $type] = AttachmentBlocks::image($large);
        $size = getimagesizefromstring($bytes);

        $this->assertSame('image/jpeg', $type);
        $this->assertSame(AttachmentBlocks::MAX_IMAGE_EDGE, $size[0]);

        // A picture's header over a body that is over the limit and cannot be
        // decoded here: named with the reason, never sent.
        $heavy = new AIAttachment('h', AIAttachment::ORIGIN_GUEST, 'heavy.png', 'image/png', substr($this->png(10, 10), 0, 33).str_repeat("\0", AttachmentBlocks::MAX_IMAGE_BYTES));
        $plan = AttachmentBlocks::plan([$heavy]);

        $this->assertFalse($plan[0]['sent']);
        $this->assertStringContainsString('over 5 MB', (string) $plan[0]['note']);
        $this->assertNotContains('image', collect($plan[0]['blocks'])->pluck('type')->all());
    }

    public function test_an_older_file_goes_as_what_an_earlier_reading_saw(): void
    {
        $plan = AttachmentBlocks::plan([
            new AIAttachment('o', AIAttachment::ORIGIN_GUEST, 'keypad.jpg', 'image/jpeg', null, text: 'A lock keypad by the front door.', note: 'it was sent before the agent went live and is not read automatically'),
        ]);

        $this->assertFalse($plan[0]['sent']);
        $this->assertStringContainsString('What an earlier reading of it saw: A lock keypad by the front door.', $plan[0]['blocks'][0]['text']);
    }

    public function test_without_files_the_request_is_word_for_word_what_it_was(): void
    {
        $transporter = $this->transporter();
        $transporter->willAnswer($transporter->textResponse('Hello.'));

        app(ClaudeAIProvider::class)->draftReply(new AIMessageContext(messages: [['role' => 'guest', 'body' => 'Hello']]), 'Answer.');
        $body = $transporter->bodyOf();

        $this->assertSame([['role' => 'user', 'content' => 'Hello']], $body['messages']);
        $this->assertStringNotContainsString('Photos and files', collect($body['system'])->pluck('text')->implode("\n"));
    }

    public function test_reading_one_photo_returns_structured_triage(): void
    {
        $transporter = $this->transporter();
        $transporter->willAnswer($transporter->textResponse((string) json_encode([
            'category' => 'usage_question',
            'subject' => 'thermostat',
            'keywords' => ['thermostat', 'heating'],
            'summary' => 'A wall thermostat showing 18 degrees.',
            'extracted_text' => '18.0',
            'confidence' => 0.92,
        ])));

        $reading = app(ClaudeAIProvider::class)->readAttachment(
            new AIAttachment('t', AIAttachment::ORIGIN_GUEST, 'thermostat.png', 'image/png', $this->png(30, 30)),
            ['property' => 'Harbour Loft', 'message' => 'How does this work?', 'from' => 'the guest'],
        );

        $this->assertTrue($reading->read);
        $this->assertSame(AIAttachmentReading::USAGE_QUESTION, $reading->category);
        $this->assertSame('thermostat', $reading->subject);
        $this->assertSame(0.92, $reading->confidence);
        $this->assertSame('18.0', $reading->extractedText);

        $body = $transporter->bodyOf();
        $this->assertSame('image', $body['messages'][0]['content'][2]['type']);
        $this->assertSame('json_schema', $body['output_config']['format']['type']);
        $this->assertSame(AIAttachmentReading::CATEGORIES, $body['output_config']['format']['schema']['properties']['category']['enum']);
    }

    public function test_without_a_key_nothing_is_described(): void
    {
        config()->set('services.anthropic.key', null);

        $reading = app(ClaudeAIProvider::class)->readAttachment(
            new AIAttachment('t', AIAttachment::ORIGIN_GUEST, 'thermostat.png', 'image/png', $this->png(30, 30)),
        );

        $this->assertFalse($reading->read);
        $this->assertNull($reading->summary);
        $this->assertStringContainsString('No vision-capable AI is configured', (string) $reading->note);
    }

    public function test_echo_and_null_say_honestly_that_the_photo_was_not_read(): void
    {
        $photo = new AIAttachment('t', AIAttachment::ORIGIN_GUEST, 'stain.png', 'image/png', $this->png(30, 30), turn: 0);

        $echo = new EchoAIProvider;
        $reading = $echo->readAttachment($photo);
        $this->assertFalse($reading->read);
        $this->assertNull($reading->summary);
        $this->assertSame('No vision-capable AI is configured, so the photo was not read.', $reading->note);

        $draft = $echo->draftReply(new AIMessageContext(messages: [['role' => 'guest', 'body' => 'Look at this']], attachments: [$photo]));
        $this->assertStringContainsString('No vision-capable AI is configured, so the photo was not read.', $draft->text);

        $null = (new NullAIProvider)->readAttachment($photo);
        $this->assertFalse($null->read);
        $this->assertNull($null->summary);
        $this->assertStringContainsString('the photo was not read', (string) $null->note);
    }

    private function png(int $width, int $height): string
    {
        $image = imagecreatetruecolor($width, $height);
        imagefill($image, 0, 0, (int) imagecolorallocate($image, 200, 120, 40));
        ob_start();
        imagepng($image);

        return (string) ob_get_clean();
    }

    private function transporter(): RecordingTransporter
    {
        $transporter = new RecordingTransporter;

        config()->set('services.anthropic.key', 'sk-ant-test');
        config()->set('services.anthropic.model', 'test-model');

        $this->app->instance(Client::class, new Client(
            apiKey: 'sk-ant-test',
            requestOptions: RequestOptions::with(maxRetries: 0, transporter: $transporter),
        ));

        return $transporter;
    }
}
