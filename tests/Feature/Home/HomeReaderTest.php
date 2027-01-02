<?php

declare(strict_types=1);

namespace Tests\Feature\Home;

use App\Domain\Home\Data\HomeScope;
use App\Domain\Home\Data\Reading;
use App\Domain\Home\Services\HomeConversation;
use App\Domain\Home\Services\HomeReader;
use App\Domain\Home\Services\HomeScopes;
use App\Domain\Home\Services\HomeSettings;
use App\Domain\Messaging\Models\Conversation;
use App\Domain\Properties\Models\Property;
use App\Support\Tenancy\TenantContext;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Feature\Home\Concerns\BuildsHome;
use Tests\TestCase;

/**
 * What a manager's own words come to mean. The same words have to mean the
 * same thing every time, and where they could mean two things, Home asks.
 */
class HomeReaderTest extends TestCase
{
    use BuildsHome, RefreshDatabase;

    private Conversation $maya;

    protected function setUp(): void
    {
        parent::setUp();
        $this->buildHome();
        $this->maya = $this->thread($this->loft, 'Maya Lindqvist');
    }

    public function test_questions_reach_the_screen_that_answers_them(): void
    {
        $expected = [
            'How are we doing today? What needs me before the next check-in?' => ['today'],
            'What needs me?' => ['today'],
            'Good morning' => ['today'],
            'Which guests are waiting?' => ['guests_waiting'],
            'Who is waiting for an answer?' => ['guests_waiting'],
            'Who arrives tomorrow?' => ['stays'],
            'Any check-outs today?' => ['stays'],
            'What is waiting for my approval?' => ['approvals'],
            'Any new reviews?' => ['reviews_waiting'],
            'What tasks are overdue?' => ['open_tasks'],
            'Is Airbnb connected and working?' => ['connections'],
            'Who still owes us money?' => ['balances_due'],
            'What did the agents do today?' => ['agent_activity'],
            'Is the villa free next weekend?' => ['availability'],
            'Compare last month’s revenue and occupancy with the month before.' => ['performance'],
            'Show me the taxes for last month' => ['run_report'],
            'Find the booking for Lindqvist' => ['find_booking'],
            'What can you do?' => ['help'],
            'Show review replies.' => ['show_setting'],
            'Refund this guest' => ['next_step'],
            'Unlock the front door' => ['next_step'],
            'Lower the price to 90' => ['next_step'],
        ];

        foreach ($expected as $text => $tools) {
            $this->assertSame($tools, $this->tools($this->read($text, [$this->loft])), $text);
        }
    }

    public function test_changes_are_read_with_their_value(): void
    {
        $expected = [
            'Put review replies in draft-for-approval mode here.' => [HomeSettings::REVIEW_REPLIES, 'draft'],
            'Make review replies automatic here' => [HomeSettings::REVIEW_REPLIES, 'automatic'],
            'Turn off review replies' => [HomeSettings::REVIEW_REPLIES, 'off'],
            'Turn off automatic replies here.' => [HomeSettings::AUTOMATIC_REPLIES, false],
            'Please switch automatic replies on' => [HomeSettings::AUTOMATIC_REPLIES, true],
            'Turn the agent off' => [HomeSettings::AGENT, false],
            'Turn on learning here' => [HomeSettings::LEARNING, true],
            'Turn off the photo check' => [HomeSettings::PHOTO_CHECK, false],
            'Stop pre-approving inquiries' => [HomeSettings::PREAPPROVAL, false],
        ];

        foreach ($expected as $text => [$setting, $value]) {
            $reading = $this->read($text, [$this->loft]);
            $this->assertSame(['agent_setting'], $this->tools($reading), $text);
            $this->assertSame($value, $reading->calls[0]->arguments['value'], $text);
            $this->assertSame($setting, $reading->calls[0]->arguments['setting'], $text);
        }
    }

    public function test_two_requests_in_one_sentence_are_both_done(): void
    {
        $reading = $this->read('Pause replies for this guest and show me the last three messages.', [$this->loft], $this->maya);

        $this->assertSame(['pause_guest_replies', 'guest_messages'], $this->tools($reading));
        $this->assertSame($this->maya->getKey(), $reading->calls[0]->arguments['conversation_id']);
        $this->assertSame(['conversation_id' => $this->maya->getKey(), 'count' => 3], $reading->calls[1]->arguments);
    }

    public function test_a_guest_who_is_not_on_screen_is_asked_about_not_guessed(): void
    {
        $this->thread($this->loft, 'Tomas Reyes');

        $reading = $this->read('Pause replies for this guest', [$this->loft]);
        $this->assertSame([], $reading->calls);
        $this->assertStringContainsString('Which guest', $reading->clarify->body);

        // By name there is nothing to ask.
        $reading = $this->read('Pause replies for Tomas', [$this->loft]);
        $this->assertSame(['pause_guest_replies'], $this->tools($reading));
    }

    public function test_pausing_replies_with_a_guest_on_screen_asks_which_of_the_two_is_meant(): void
    {
        $reading = $this->read('Pause replies', [$this->loft], $this->maya);

        $this->assertSame([], $reading->calls);
        $this->assertSame('Whose replies?', $reading->clarify->body);
        $this->assertSame(['Maya Lindqvist only', 'Every guest at Alfama Loft'], array_column($reading->clarify->blocks[0]['options'], 'label'));
    }

    public function test_it_means_the_switch_in_front_of_you_and_nothing_else(): void
    {
        $this->assertSame([], $this->read('Turn it off', [$this->loft])->calls);
        $this->assertSame('What should be turned off?', $this->read('Turn it off', [$this->loft])->clarify->body);

        $reading = $this->read('Turn it off', [$this->loft], setting: 'learning');
        $this->assertSame(['setting' => 'learning', 'value' => false], $reading->calls[0]->arguments);

        // With a guest in front of you, "it" is that guest's replies.
        $reading = $this->read('Turn it off', [$this->loft], $this->maya, 'learning');
        $this->assertSame([], $reading->calls);
        $this->assertSame('Whose replies?', $reading->clarify->body);
    }

    public function test_here_reaches_only_the_property_in_view(): void
    {
        $this->assertNull($this->read('Turn off learning here', [$this->loft])->propertyIds);

        // Asked of Habitat there is no "here".
        $reading = $this->read('Turn off learning here');
        $this->assertSame([], $reading->calls);
        $this->assertStringContainsString('Which property', $reading->clarify->body);
    }

    public function test_naming_a_property_outside_the_conversation_is_a_wider_question(): void
    {
        $reading = $this->read('Turn off learning at Baixa Studio', [$this->loft]);

        $this->assertSame([], $reading->calls);
        $this->assertStringContainsString('Baixa Studio is not part of this conversation', $reading->clarify->body);

        $reading = $this->read('Turn off learning everywhere', [$this->loft]);
        $this->assertSame([], $reading->calls);
        $this->assertStringContainsString('Should this go to all 3 properties?', $reading->clarify->body);
    }

    public function test_habitat_goes_where_it_is_told_and_asks_when_it_is_not(): void
    {
        $reading = $this->read('Turn off learning at Baixa Studio and Cascais Villa');
        $this->assertSame(['agent_setting'], $this->tools($reading));
        $this->assertEqualsCanonicalizing([$this->studio->getKey(), $this->villa->getKey()], $reading->propertyIds);

        // An agent can be spoken to by name.
        $this->assertSame([$this->villa->getKey()], $this->read('Clara, turn off learning')->propertyIds);

        $reading = $this->read('Turn off learning');
        $this->assertSame([], $reading->calls);
        $this->assertStringContainsString('At which properties?', $reading->clarify->body);

        $this->assertSame(['agent_setting'], $this->tools($this->read('Turn off learning everywhere')));
    }

    public function test_dont_changes_nothing(): void
    {
        foreach (["Don't pause replies for this guest", 'Do not turn off the agent', 'Never send that'] as $text) {
            $reading = $this->read($text, [$this->loft], $this->maya);
            $this->assertSame([], $reading->calls, $text);
            $this->assertStringContainsString('Nothing was changed', $reading->clarify->body);
        }
    }

    public function test_only_words_plainly_meant_for_the_guest_become_a_message(): void
    {
        $reading = $this->read('Tell the guest: the keys are in the box. Call us when you land.', [$this->loft], $this->maya);
        $this->assertSame(['send_guest_message'], $this->tools($reading));
        $this->assertSame('The keys are in the box. Call us when you land.', $reading->calls[0]->arguments['body']);

        foreach (['The guest said the keys are in the box', 'Tell me about this guest', 'Send me the report', 'Add a note: asked for a cot'] as $text) {
            $this->assertNotContains('send_guest_message', $this->tools($this->read($text, [$this->loft], $this->maya)), $text);
        }

        $reading = $this->read('Message all guests: the pool is closed', [$this->loft], $this->maya);
        $this->assertSame([], $reading->calls);
        $this->assertStringContainsString('one guest at a time', $reading->clarify->body);
    }

    /** A name ends where the message begins, whatever the message starts with. */
    public function test_the_message_keeps_every_word_it_was_given(): void
    {
        $expected = [
            'Tell Maya not to come before 3pm' => 'Not to come before 3pm',
            "Tell Maya don't use the front door" => "Don't use the front door",
            "Tell Maya I'll be there at five" => "I'll be there at five",
            'Tell Maya Lindqvist the keys are in the box' => 'The keys are in the box',
            'Reply to Maya that check-in is at 15:00' => 'Check-in is at 15:00',
            'Reply to Maya: check-in is at 15:00' => 'Check-in is at 15:00',
            'Let her know that Baixa is ten minutes away' => 'Baixa is ten minutes away',
            'Message Maya saying "Welcome, all is ready."' => 'Welcome, all is ready.',
        ];

        foreach ($expected as $text => $body) {
            $reading = $this->read($text, [$this->loft], $this->maya);
            $this->assertSame(['send_guest_message'], $this->tools($reading), $text);
            $this->assertSame([$this->maya->getKey(), $body], [$reading->calls[0]->arguments['conversation_id'], $reading->calls[0]->arguments['body']], $text);
        }
    }

    public function test_marking_as_handled_needs_no_name_with_a_guest_on_screen(): void
    {
        foreach (['Mark as handled', 'Mark this as handled', 'Mark it done', 'Mark Maya as handled'] as $text) {
            $reading = $this->read($text, [$this->loft], $this->maya);
            $this->assertSame([$this->maya->getKey()], array_column(array_column($reading->calls, 'arguments'), 'conversation_id'), $text);
        }
    }

    /** June is a month and a guest. With Maya on screen it must not become Maya. */
    public function test_a_message_never_goes_to_somebody_other_than_the_name_said(): void
    {
        $reading = $this->read('Tell June: the door code is 4711', [$this->loft], $this->maya);
        $this->assertSame([], $reading->calls);
        $this->assertSame('There is no conversation with a guest called June here.', $reading->clarify->body);

        $june = $this->thread($this->loft, 'June Abbott');
        $reading = $this->read('Tell June: the door code is 4711', [$this->loft], $this->maya);
        $this->assertSame($june->getKey(), $reading->calls[0]->arguments['conversation_id']);
    }

    public function test_telling_an_agent_something_is_not_a_message_to_a_guest(): void
    {
        $this->loft->forceFill(['settings' => ['agent' => ['bot_name' => 'Ada'] + ($this->loft->settings['agent'] ?? [])] + (array) $this->loft->settings])->save();

        $reading = $this->read('Tell Ada to turn off learning', [$this->loft], $this->maya);

        $this->assertSame(['agent_setting'], $this->tools($reading));
        $this->assertSame(['setting' => HomeSettings::LEARNING, 'value' => false], $reading->calls[0]->arguments);
    }

    /** Looking at one guest does not say where a switch should go. */
    public function test_a_guest_on_screen_does_not_turn_a_switch_into_one_for_every_property(): void
    {
        $reading = $this->read('Turn on automatic replies', [], $this->maya);

        $this->assertSame([], $reading->calls);
        $this->assertStringStartsWith('At which properties?', $reading->clarify->body);
        $options = $reading->clarify->blocks[0]['options'];
        $this->assertSame($this->loft->displayName(), $options[0]['label'], 'The property of that guest comes first.');
        $this->assertStringStartsWith('All ', end($options)['label']);
    }

    public function test_a_second_property_outside_the_conversation_is_asked_about_not_dropped(): void
    {
        $reading = $this->read('Turn off learning at Alfama Loft and Baixa Studio', [$this->loft]);

        $this->assertSame([], $reading->calls);
        $this->assertStringStartsWith('Baixa Studio is not part of this conversation', $reading->clarify->body);
        $this->assertEqualsCanonicalizing([$this->loft->getKey(), $this->studio->getKey()], $reading->clarify->blocks[0]['options'][0]['property_ids']);
    }

    public function test_a_question_it_cannot_place_is_left_open_rather_than_forced(): void
    {
        $this->assertTrue($this->read('Does the oven have a grill?', [$this->loft])->openQuestion);
    }

    public function test_undo_and_elsewhere_are_understood(): void
    {
        $this->assertTrue($this->read('Undo that', [$this->loft])->undo);
        $this->assertTrue($this->read('Put it back', [$this->loft])->undo);

        $reading = $this->read('Do the same at Baixa Studio', [$this->loft]);
        $this->assertTrue($reading->elsewhere);
        $this->assertSame([$this->studio->getKey()], $reading->propertyIds);
        $this->assertNull($this->read('Do the same everywhere', [$this->loft])->propertyIds);
    }

    /** @param  list<Property>  $to */
    private function read(string $text, array $to = [], ?Conversation $guest = null, ?string $setting = null): Reading
    {
        return app(TenantContext::class)->runAs($this->organization, function () use ($text, $to, $guest, $setting): Reading {
            $scopes = app(HomeScopes::class);
            $scope = $scopes->make(
                $this->nora,
                match (count($to)) {
                    0 => HomeScope::HABITAT,
                    1 => HomeScope::AGENT,
                    default => HomeScope::GROUP,
                },
                array_map(static fn (Property $one): string => $one->getKey(), $to),
                $guest === null ? null : ['type' => 'conversation', 'id' => $guest->getKey()],
            );

            return app(HomeReader::class)->read($text, app(HomeConversation::class)->context($this->nora, $this->organization, $scope), $scopes->visible($this->nora), $setting);
        });
    }

    /** @return list<string> */
    private function tools(Reading $reading): array
    {
        return array_map(static fn ($call): string => $call->tool, $reading->calls);
    }

    public function test_a_guest_named_in_one_half_is_the_guest_of_the_other(): void
    {
        $ines = $this->thread($this->loft, 'Ines Costa', [['guest', 'One'], ['guest', 'Two']]);
        $this->thread($this->loft, 'Theo Marsh', [['guest', 'Not this one']]);

        foreach (['Pause replies for Ines and show me the last three messages', 'Show me the last messages from Ines and pause her replies'] as $text) {
            $answers = $this->answers($this->say($text, [$this->loft]));
            $this->assertCount(2, $answers, $text);
            $action = collect($answers)->firstWhere('action', '!==', null)['action'];
            $this->assertSame(['pause_guest_replies', 'Ines Costa'], [$action['tool'], $action['targets'][0]['record_label']], $text);
            $messages = collect($answers)->flatMap(fn (array $one): array => $one['blocks'])->firstWhere('type', 'messages');
            $this->assertSame($ines->getKey(), $messages['conversation_id'], $text);
        }

        // Half a sentence about "replies" with a guest in view is asked about.
        [$asked] = $this->answers($this->say('Show me the last messages from Ines and pause replies', [$this->loft]));
        $this->assertSame('Whose replies?', $asked['body']);
    }
}
