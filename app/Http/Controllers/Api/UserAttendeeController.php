<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Http\Resources\AttendeeResource;
use App\Models\Registration;
use App\Services\ProfilePhoto;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;

class UserAttendeeController extends Controller
{
    /**
     * Logged-in user's conference attendees
     */
    public function index(Request $request): JsonResponse
    {
        $user = $request->user();

        $registration = $user->registrations()
            ->where('approval_status', 'approved')
            ->with('conference')
            ->first();

        if (!$registration || !$registration->conference) {
            return response()->json([
                'success' => false,
                'message' => 'No approved conference registration found.',
            ], 404);
        }

        $conference = $registration->conference;

        $query = Registration::with([
            'user',
            'conference',
        ])
            ->whereHas('user')
            ->where('conference_id', $conference->id)
            ->where('approval_status', 'approved');

        if ($request->filled('search')) {
            $query->whereHas('user', function ($q) use ($request) {
                $q->where('name', 'like', "%{$request->search}%")
                    ->orWhere('email', 'like', "%{$request->search}%");
            });
        }

        $attendees = $query
            ->latest()
            ->paginate($request->integer('per_page', 10));

        return response()->json([
            'success' => true,
            'data' => AttendeeResource::collection($attendees),
            'meta' => [
                'current_page' => $attendees->currentPage(),
                'last_page' => $attendees->lastPage(),
                'per_page' => $attendees->perPage(),
                'total' => $attendees->total(),
            ],
        ]);
    }

    /**
     * Single attendee from logged-in user's conference
     */
    public function show(
        Request $request,
        Registration $registration
    ): JsonResponse {
        $this->authorizeConferenceAttendee($request, $registration);

        $registration->load('conference');

        return response()->json([
            'success' => true,
            'data' => new AttendeeResource($registration),
        ]);
    }

    public function photo(Request $request, Registration $registration, ProfilePhoto $photo): Response
    {
        // Staff attendee detail access is role based, across conferences.
        if (! in_array($request->user()->role?->name, ['Admin', 'Super Admin'], true)) {
            $this->authorizeConferenceAttendee($request, $registration);
        }

        $attendee = $registration->user;
        abort_if($attendee === null, 404);

        return $photo->response($photo->read($attendee->id));
    }

    private function authorizeConferenceAttendee(Request $request, Registration $registration): void
    {
        $myRegistration = $request->user()->registrations()
            ->where('approval_status', 'approved')
            ->first();

        if (!$myRegistration) {
            abort(response()->json([
                'success' => false,
                'message' => 'No approved conference registration found.',
            ], 404));
        }

        if ($registration->conference_id !== $myRegistration->conference_id
            || $registration->approval_status !== 'approved' || $registration->user === null) {
            abort(response()->json([
                'success' => false,
                'message' => 'Attendee not found.',
            ], 404));
        }
    }
}
