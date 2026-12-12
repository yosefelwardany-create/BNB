<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\V1\Messaging;

use App\Domain\Messaging\Models\Conversation;
use App\Domain\Messaging\Models\MessageTemplate;
use App\Domain\Messaging\Models\SavedReply;
use App\Domain\Messaging\Services\TemplateRenderer;
use App\Http\Controllers\Controller;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * A snippet or a template, filled in for one conversation, for the composer.
 *
 * Sends nothing and saves nothing: the text goes into the composer, where the
 * person reads it, finishes what could not be filled, and sends it or not.
 * What could not be filled is listed with the reason — not recorded for the
 * property, withheld for this booking, or not for this person's eyes — so
 * nothing reaches a guest as "{{ parking }}".
 *
 * Reading the thread is enough to ask, as it is for the preview. Access
 * details (Wi-Fi, door codes) are filled in only for somebody who may see
 * them on the property screen; a smart lock's code only for somebody who may
 * reveal lock codes.
 */
class ComposerTemplateController extends Controller
{
    public function __construct(private readonly TemplateRenderer $renderer) {}

    public function render(Request $request, Conversation $conversation): JsonResponse
    {
        $this->authorize('view', $conversation);

        $data = $request->validate([
            'saved_reply_id' => ['nullable', 'string', 'required_without_all:template_id,body'],
            'template_id' => ['nullable', 'string', 'required_without_all:saved_reply_id,body'],
            'body' => ['nullable', 'string', 'max:50000', 'required_without_all:saved_reply_id,template_id'],
        ]);

        $language = null;

        if (! empty($data['saved_reply_id'])) {
            $reply = SavedReply::query()->findOrFail($data['saved_reply_id']);
            $body = (string) $reply->body;
            // Most-used first in the picker: putting it in a reply is using it.
            $reply->recordUse();
        } elseif (! empty($data['template_id'])) {
            $template = MessageTemplate::query()->findOrFail($data['template_id']);
            // The guest's own language wins, as it does when a template is sent.
            $localised = $template->forLanguage($conversation->guest?->language);
            $body = (string) $localised->body;
            $language = $localised->language;
        } else {
            $body = (string) $data['body'];
        }

        $conversation->loadMissing(['reservation.property', 'reservation.guest', 'guest', 'property']);

        $report = $this->renderer->renderReport(
            $body,
            $conversation->reservation,
            $conversation->guest,
            $conversation->property,
            [],
            $this->currentUser(),
        );

        return response()->json(['data' => [
            'text' => $report['text'],
            'unfilled' => $report['unfilled'],
            'language' => $language,
        ]]);
    }
}
