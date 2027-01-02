<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\V1\Operations;

use App\Domain\Notifications\Models\PushDevice;
use App\Http\Controllers\Controller;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Laravel\Sanctum\PersonalAccessToken;

/** The phone the supervisor app is on, for its alerts. */
class PhotoCheckDeviceController extends Controller
{
    public function update(Request $request): JsonResponse
    {
        $data = $request->validate([
            'token' => ['required', 'string', 'max:255', 'regex:/^Expo(nent)?PushToken\[[^\[\]\s]+\]$/'],
            'platform' => ['required', Rule::in(['ios', 'android'])],
        ]);

        // A browser's session has no sign-in of its own to tie the phone to.
        $signIn = $this->currentUser()->currentAccessToken();
        abort_unless($signIn instanceof PersonalAccessToken, 422, 'Only the supervisor app can add a phone.');

        PushDevice::register($this->currentUser(), $this->organization()->getKey(), $signIn, $data['token'], $data['platform']);

        return response()->json(['data' => ['alerts' => true]]);
    }
}
