<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\User;
use App\Services\ProfilePhoto;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Log;
use Illuminate\Validation\ValidationException;
use Laravel\Sanctum\PersonalAccessToken;
use RuntimeException;
use Throwable;

final class AttendeeAccountController extends Controller
{
    public function photo(Request $request, ProfilePhoto $photo): Response
    {
        $contents = $photo->read($request->user()->id);
        return $photo->response($contents);
    }

    public function removePhoto(Request $request, ProfilePhoto $photo): JsonResponse
    {
        $userId = $request->user()->id;
        abort_unless($request->bearerToken() && $request->user()->currentAccessToken() instanceof PersonalAccessToken, 401);
        if ($request->all() !== []) {
            return response()->json(['success' => false, 'message' => 'No parameters are accepted.'], 422);
        }

        try {
            return DB::transaction(function () use ($userId, $photo) {
                $user = User::query()->lockForUpdate()->find($userId);
                if (!$user || $user->role?->name !== 'User' || $user->status !== 'approved' || !$user->hasVerifiedEmail()) {
                    return response()->json(['success' => false, 'message' => 'Forbidden.'], 403);
                }
                if ($photo->exists($userId)) {
                    $photo->remove($userId);
                }

                return response()->json(['success' => true, 'data' => ['photo_url' => null]]);
            });
        } catch (Throwable) {
            Log::error('Profile photo removal failed.');

            return response()->json(['success' => false, 'message' => 'Unable to remove profile photo.'], 500);
        }
    }

    public function destroy(Request $request, ProfilePhoto $photo): JsonResponse
    {
        $userId = $request->user()->id;
        abort_unless($request->bearerToken() && $request->user()->currentAccessToken() instanceof PersonalAccessToken, 401);
        $credentials = $request->validate(['current_password' => ['required', 'string']]);
        $removedPhoto = null;

        try {
            DB::transaction(function () use ($userId, $credentials, $photo, &$removedPhoto) {
                $user = User::query()->lockForUpdate()->findOrFail($userId);
                abort_unless($user->role?->name === 'User', 403);
                if (! Hash::check($credentials['current_password'], $user->password)) {
                    throw ValidationException::withMessages(['current_password' => 'Current password is incorrect.']);
                }

                abort_if($user->conferences()->exists()
                    || DB::table('notifications')->where('created_by', $userId)->exists(),
                    409, 'This account owns staff records and cannot be deleted here.');

                $contents = $photo->read($userId);
                $user->tokens()->delete();
                if ($user->getRememberToken() !== null) {
                    $user->setRememberToken(null);
                    $user->save();
                }
                DB::table(config('auth.passwords.users.table'))->where('email', $user->email)->delete();
                DB::table(config('session.table', 'sessions'))->where('user_id', $userId)->delete();
                $user->deviceTokens()->delete();
                $user->bookmarks()->delete();
                DB::table('bookmarks')->whereIn('registration_id', $user->registrations()->select('id'))->delete();

                // Keep registrations and ticket usage linked to the soft-deleted attendee.
                if (! $user->delete()) {
                    throw new RuntimeException('Unable to delete attendee account.');
                }

                if ($contents !== null) {
                    $photo->remove($userId);
                    $removedPhoto = $contents;
                }
            });
        } catch (Throwable $exception) {
            if ($removedPhoto !== null) {
                try {
                    DB::transaction(function () use ($userId, $photo, $removedPhoto) {
                        if (User::query()->lockForUpdate()->find($userId) && ! $photo->exists($userId)) {
                            $photo->replace($userId, $removedPhoto);
                        }
                    });
                } catch (Throwable) {
                    Log::error('Unable to restore a profile photo after account deletion rolled back.', ['user_id' => $userId]);
                }
            }

            throw $exception;
        }

        return response()->json(['success' => true, 'message' => 'Account deleted successfully.']);
    }
}
