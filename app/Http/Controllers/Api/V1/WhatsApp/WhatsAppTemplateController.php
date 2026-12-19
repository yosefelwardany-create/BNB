<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\V1\WhatsApp;

use App\Domain\Messaging\Models\Conversation;
use App\Domain\WhatsApp\Exceptions\WhatsAppNotConnected;
use App\Domain\WhatsApp\Exceptions\WhatsAppRequestException;
use App\Domain\WhatsApp\Services\WhatsAppConnections;
use App\Domain\WhatsApp\Services\WhatsAppTemplates;
use App\Http\Controllers\Controller;
use App\Http\Resources\MessageResource;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * Approved WhatsApp templates: listed for the composer, and sent on a
 * WhatsApp conversation whether its 24-hour window is open or closed.
 */
class WhatsAppTemplateController extends Controller
{
    public function __construct(
        private readonly WhatsAppTemplates $templates,
        private readonly WhatsAppConnections $connections,
    ) {}

    public function index(): JsonResponse
    {
        $account = $this->connections->current() ?? throw new WhatsAppNotConnected;

        try {
            return response()->json(['data' => $this->templates->list($account)]);
        } catch (WhatsAppRequestException $exception) {
            return $this->metaUnavailable($exception);
        }
    }

    public function send(Request $request, Conversation $conversation): JsonResponse
    {
        $this->authorize('send', $conversation);

        $data = $request->validate([
            'name' => ['required', 'string', 'max:512'],
            'language' => ['required', 'string', 'max:15'],
            'parameters' => ['sometimes', 'array', 'max:50'],
            // WhatsApp refuses a value with a line break, a tab or more than
            // four spaces in a row.
            'parameters.*' => ['required', 'string', 'max:1024', 'not_regex:/[\r\n\t]| {5,}/'],
        ], [
            'parameters.*.required' => 'Fill in every value.',
            'parameters.*.not_regex' => 'A value cannot have a line break, a tab or more than four spaces in a row.',
        ]);

        try {
            $message = $this->templates->send(
                $conversation,
                (string) $data['name'],
                (string) $data['language'],
                array_values($data['parameters'] ?? []),
            );
        } catch (WhatsAppRequestException $exception) {
            return $this->metaUnavailable($exception);
        }

        return response()->json(['data' => (new MessageResource($message->load('files')))->resolve()], 201);
    }

    private function metaUnavailable(WhatsAppRequestException $exception): JsonResponse
    {
        if ($exception->isTokenProblem() && ($account = $this->connections->current()) !== null) {
            $this->connections->markFailing($account, 'Meta did not accept the access token: '.$exception->getMessage());
        }

        return response()->json([
            'message' => 'Meta could not give the approved templates just now: '.$exception->getMessage(),
        ], 502);
    }
}
