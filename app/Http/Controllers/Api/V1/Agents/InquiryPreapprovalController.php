<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\V1\Agents;

use App\Domain\Channels\Services\InquiryAutoApproval;
use App\Domain\Properties\Models\Property;
use App\Domain\Reservations\Exceptions\AdjustmentRefusedException;
use App\Http\Controllers\Controller;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * One property's "let the agent pre-approve inquiries" switch.
 *
 * Its own endpoint rather than a field of the agent's brief, because it is
 * not something the agent says but something it does on Airbnb: switching it
 * on is checked against the person (they must be able to pre-approve by hand)
 * and the channel (only Channex can), and is stamped with who and when.
 */
class InquiryPreapprovalController extends Controller
{
    public function __construct(private readonly InquiryAutoApproval $approval) {}

    public function update(Request $request, Property $property): JsonResponse
    {
        $data = $request->validate(['enabled' => ['required', 'boolean']]);

        try {
            $this->approval->switch($this->currentUser(), $property, (bool) $data['enabled']);
        } catch (AuthorizationException $e) {
            return response()->json(['message' => $e->getMessage()], 403);
        } catch (AdjustmentRefusedException $e) {
            return response()->json(['message' => $e->getMessage()], 422);
        }

        return response()->json(['data' => $this->approval->describe($property->refresh())]);
    }
}
