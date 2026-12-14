<?php

namespace Tests\Feature;

use App\Models\User;
use App\Services\ProfilePhoto;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Password;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Facades\URL;
use Laravel\Sanctum\Sanctum;
use Mockery;
use Tests\Support\Api01;
use Tests\TestCase;

final class AttendeeAccountTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        Api01::guard(':memory:');
        Api01::migrate();
        Storage::fake('local');
    }

    public function test_photo_upload_replacement_and_private_retrieval_only_use_the_authenticated_user(): void
    {
        $user = Api01::user('User');
        $other = Api01::user('User', ['email' => 'other@example.test']);
        $first = UploadedFile::fake()->image('first.png', 8, 8);
        $next = UploadedFile::fake()->image('replacement.jpg', 16, 16);
        $webp = UploadedFile::fake()->image('replacement.webp', 24, 24);
        $path = '/api/profile/photo';
        $this->getJson($path)->assertUnauthorized();
        $this->post('/api/profile', $this->profile($first), ['Accept' => 'application/json'])->assertUnauthorized();
        $this->bearer($other)->getJson($path)->assertNotFound();
        $this->getJson('/api/me')->assertOk()->assertJsonPath('data.photo_url', null);

        $this->bearer($user)->post('/api/profile', $this->profile($first) + ['user_id' => $other->id],
            ['Accept' => 'application/json'])->assertOk()->assertJsonPath('data.photo_url', route('profile.photo'));
        $received = $this->get($path)->assertOk()->assertHeader('Content-Type', 'image/png')
            ->assertHeader('X-Content-Type-Options', 'nosniff');
        $this->assertStringContainsString('no-store', $received->headers->get('Cache-Control'));
        $this->assertSame($first->get(), $received->getContent());
        $this->getJson('/api/me')->assertOk()->assertJsonPath('data.photo_url', route('profile.photo'));

        $this->post('/api/profile', $this->profile($next), ['Accept' => 'application/json'])->assertOk();
        $this->assertSame($next->get(), $this->get($path)->assertOk()->assertHeader('Content-Type', 'image/jpeg')->getContent());

        $this->post('/api/profile', $this->profile($webp), ['Accept' => 'application/json'])->assertOk();
        $this->assertSame($webp->get(), $this->get($path)->assertOk()->assertHeader('Content-Type', 'image/webp')->getContent());
        $this->bearer($other)->getJson($path.'?user_id='.$user->id)->assertNotFound();
        $this->assertFalse(Storage::disk('public')->exists("profile-photos/{$user->id}.image"));
    }

    public function test_photo_rejects_unsupported_content_size_dimensions_and_staff_uploads(): void
    {
        $user = Api01::user('User');
        $this->bearer($user);
        foreach ([
            UploadedFile::fake()->createWithContent('script.jpg', '<?php echo "not an image";'),
            UploadedFile::fake()->createWithContent('vector.svg', '<svg xmlns="http://www.w3.org/2000/svg"></svg>'),
            UploadedFile::fake()->image('large.png')->size(2049),
            UploadedFile::fake()->image('wide.png', 4097, 4),
        ] as $file) {
            $this->post('/api/profile', $this->profile($file), ['Accept' => 'application/json'])
                ->assertUnprocessable()->assertJsonValidationErrors('photo');
        }
        $this->assertFalse(app(ProfilePhoto::class)->exists($user->id));
        $this->assertSame('Synthetic User', $user->fresh()->name);

        $staff = Api01::user('Admin');
        $this->bearer($staff)->post('/api/profile', $this->profile(UploadedFile::fake()->image('staff.png')),
            ['Accept' => 'application/json'])->assertForbidden();
        $this->getJson('/api/profile/photo')->assertForbidden();
        $this->assertSame('Synthetic Admin', $staff->fresh()->name);
    }

    public function test_corrupt_or_oversized_replacement_preserves_the_existing_photo_and_profile(): void
    {
        $user = Api01::user('User');
        $valid = UploadedFile::fake()->image('original.png', 8, 8);
        $this->bearer($user)->post('/api/profile', $this->profile($valid), ['Accept' => 'application/json'])->assertOk();

        // Keep the PNG signature and IHDR so MIME and dimension checks still pass.
        $truncated = UploadedFile::fake()->createWithContent('truncated.png', substr($valid->get(), 0, 33));
        $this->post('/api/profile', array_replace($this->profile($truncated), ['name' => 'Unapplied name']),
            ['Accept' => 'application/json'])->assertUnprocessable()
            ->assertJsonPath('errors.photo', ['The photo must be a readable JPEG, PNG, or WebP image.']);

        $oversized = UploadedFile::fake()->image('oversized.png')->size(2049);
        $this->post('/api/profile', array_replace($this->profile($oversized), ['name' => 'Unapplied name']),
            ['Accept' => 'application/json'])->assertUnprocessable()->assertJsonValidationErrors('photo');
        $this->assertSame($valid->get(), $this->get('/api/profile/photo')->assertOk()->getContent());
        $this->assertSame('Fixture Profile', $user->fresh()->name);
    }

    public function test_attendee_photo_urls_and_retrieval_follow_attendee_detail_permissions(): void
    {
        $attendee = Api01::user('User');
        $viewer = Api01::user('User', ['email' => 'viewer@example.test']);
        $outsider = Api01::user('User', ['email' => 'outsider@example.test']);
        $noRegistration = Api01::user('User', ['email' => 'no-registration@example.test']);
        $conference = Api01::conference();
        $subject = $this->registration($attendee, $conference->id, 'PHOTO');
        $viewerRegistration = $this->registration($viewer, $conference->id, 'VIEWER');
        $this->registration($outsider, Api01::conference('other')->id, 'OUTSIDER');
        $url = route('attendee.photo', ['registration' => $subject->id]);
        $image = UploadedFile::fake()->image('subject.png')->get();
        app(ProfilePhoto::class)->replace($attendee->id, $image);

        $this->getJson($url)->assertUnauthorized();
        $this->bearer($outsider)->getJson($url)->assertNotFound();
        $this->bearer($noRegistration)->getJson($url)->assertNotFound();
        $this->bearer($viewer);
        $result = $this->get($url)->assertOk()->assertHeader('Content-Type', 'image/png');
        $this->assertSame($image, $result->getContent());
        $this->assertStringContainsString('no-store', $result->headers->get('Cache-Control'));
        $this->getJson('/api/my-conference/attendees/'.$subject->id)->assertOk()->assertJsonPath('data.user.photo_url', $url);
        $this->getJson('/api/my-conference/attendees/'.$viewerRegistration->id)->assertOk()
            ->assertJsonPath('data.user.photo_url', null);
        $this->getJson('/api/my-conference/attendees?search='.$attendee->email)->assertOk()
            ->assertJsonPath('data.0.user.photo_url', $url);
        $this->postJson('/api/bookmarks/'.$subject->id)->assertCreated();
        $this->getJson('/api/bookmarks')->assertOk()->assertJsonPath('data.0.attendee.photo_url', $url);

        foreach (['Admin', 'Super Admin'] as $role) {
            $this->bearer(Api01::user($role))->get($url)->assertOk()->assertHeader('Content-Type', 'image/png');
            $this->getJson('/api/admin/attendees/'.$subject->id)->assertOk()->assertJsonPath('data.user.photo_url', $url);
            $this->getJson('/api/admin/conferences/'.$conference->id.'/attendees?search='.$attendee->email)
                ->assertOk()->assertJsonPath('data.0.user.photo_url', $url);
        }
        $subject->update(['approval_status' => 'pending']);
        $this->get($url)->assertOk(); // Staff detail access includes pending registrations.
        $this->bearer($viewer)->getJson($url)->assertNotFound();
        $this->getJson('/api/bookmarks')->assertOk()->assertJsonPath('data.0.attendee.photo_url', null);
    }

    public function test_attendee_deletion_revokes_access_and_cleans_related_rows_without_reusing_tickets(): void
    {
        $user = Api01::user('User');
        $other = Api01::user('User', ['email' => 'other@example.test']);
        $staff = Api01::user('Admin');
        $conference = Api01::conference();
        $conference->update(['created_by' => $staff->id]);
        $ownRegistration = $this->registration($user, $conference->id, 'OWN');
        $otherRegistration = $this->registration($other, $conference->id, 'OTHER');
        $user->bookmarks()->create(['registration_id' => $otherRegistration->id]);
        $other->bookmarks()->create(['registration_id' => $ownRegistration->id]);
        $otherBookmark = $other->bookmarks()->create(['registration_id' => $otherRegistration->id]);
        $userDevice = $user->deviceTokens()->create(['token' => 'fixture-own-device']);
        $otherDevice = $other->deviceTokens()->create(['token' => 'fixture-other-device']);
        $user->setRememberToken('synthetic-remember-fixture');
        $user->save();
        $usedAt = now()->startOfSecond();
        $ticket = $conference->tickets()->create([
            'ticket_reference' => 'OWN', 'ticket_holder_name' => 'Ticket holder PII',
            'ticket_holder_email' => $user->email, 'status' => 'used',
            'used_by_user_id' => $user->id, 'used_at' => $usedAt,
            'imported_by' => $staff->id, 'ticket_source' => 'Eventbrite',
        ]);
        $otherTicket = $conference->tickets()->create([
            'ticket_reference' => 'OTHER', 'ticket_holder_name' => 'Other ticket',
            'ticket_holder_email' => $other->email, 'status' => 'unused',
        ])->refresh();
        $resetToken = Password::broker()->createToken($user);
        DB::table('sessions')->insert(['id' => 'synthetic-session', 'user_id' => $user->id, 'payload' => '', 'last_activity' => 1]);
        $photos = app(ProfilePhoto::class);
        $photos->replace($user->id, UploadedFile::fake()->image('own.png')->get());
        $photos->replace($other->id, UploadedFile::fake()->image('other.png')->get());
        $current = $user->createToken('current');
        $spare = $user->createToken('spare');
        $otherAccess = $other->createToken('other');

        $this->withToken($current->plainTextToken)->deleteJson('/api/me', [
            'current_password' => Api01::PASSWORD, 'user_id' => $other->id,
        ])->assertOk()->assertExactJson(['success' => true, 'message' => 'Account deleted successfully.']);

        $this->assertSoftDeleted('users', ['id' => $user->id]);
        $this->assertDatabaseHas('users', ['id' => $user->id, 'remember_token' => null]);
        $this->assertDatabaseHas('registrations', [
            'id' => $ownRegistration->id, 'user_id' => $user->id, 'approval_status' => 'approved',
        ]);
        $this->assertDatabaseMissing('bookmarks', ['user_id' => $user->id]);
        $this->assertDatabaseMissing('bookmarks', ['registration_id' => $ownRegistration->id]);
        $this->assertDatabaseMissing('device_tokens', ['id' => $userDevice->id]);
        $this->assertDatabaseMissing('personal_access_tokens', ['tokenable_id' => $user->id, 'tokenable_type' => $user->getMorphClass()]);
        $this->assertDatabaseMissing('password_reset_tokens', ['email' => $user->email]);
        $this->assertDatabaseMissing('sessions', ['user_id' => $user->id]);
        $this->assertFalse($photos->exists($user->id));
        $this->assertDatabaseHas('tickets', [
            'id' => $ticket->id, 'ticket_reference' => 'OWN', 'ticket_holder_email' => $user->email,
            'status' => 'used', 'used_at' => $usedAt, 'used_by_user_id' => $user->id, 'imported_by' => $staff->id,
        ]);

        $this->assertSame($otherTicket->getRawOriginal(), $otherTicket->fresh()->getRawOriginal());
        $this->assertDatabaseHas('users', ['id' => $staff->id]);
        $this->assertDatabaseHas('conferences', ['id' => $conference->id, 'created_by' => $staff->id]);
        $this->assertDatabaseHas('registrations', ['id' => $otherRegistration->id, 'user_id' => $other->id]);
        $this->assertDatabaseHas('bookmarks', ['id' => $otherBookmark->id]);
        $this->assertDatabaseHas('device_tokens', ['id' => $otherDevice->id]);
        $this->assertTrue($photos->exists($other->id));
        foreach ([$current, $spare] as $revoked) {
            Auth::forgetGuards();
            $this->withToken($revoked->plainTextToken)->getJson('/api/me')->assertUnauthorized();
        }
        Auth::forgetGuards();
        $this->withToken($otherAccess->plainTextToken)->getJson('/api/me')->assertOk()->assertJsonPath('data.id', $other->id);
        $this->postJson('/api/login', ['email' => $user->email, 'password' => Api01::PASSWORD])->assertUnauthorized();
        $this->postJson('/api/forgot-password', ['email' => $user->email])->assertOk()->assertJsonPath('success', true);
        $this->assertDatabaseMissing('password_reset_tokens', ['email' => $user->email]);
        $this->postJson('/api/reset-password', [
            'email' => $user->email, 'token' => $resetToken,
            'password' => 'Synthetic-New-Password1!', 'password_confirmation' => 'Synthetic-New-Password1!',
        ])->assertUnprocessable()->assertJsonPath('success', false);
        $this->postJson('/api/resend-verification', ['email' => $user->email])->assertOk();
        $verificationUrl = URL::temporarySignedRoute('verification.verify', now()->addMinutes(5), [
            'id' => $user->id, 'hash' => sha1($user->getEmailForVerification()),
        ]);
        $this->get($verificationUrl)->assertOk()->assertSee('Invalid Verification Link');
        Notification::assertNothingSent();
        $deleted = User::withTrashed()->findOrFail($user->id);
        $this->assertFalse($deleted->restore());
        $this->assertSoftDeleted('users', ['id' => $user->id]);
        $this->postJson('/api/register', [
            'ticket_reference' => 'NEW', 'name' => 'Attendee', 'phone' => '1234567890',
            'company_name' => 'Company', 'designation' => 'Role', 'city' => 'City', 'state' => 'State',
            'email' => $user->email, 'password' => Api01::PASSWORD, 'password_confirmation' => Api01::PASSWORD,
        ])->assertUnprocessable()->assertJsonValidationErrors('email');

        $this->getJson('/api/my-conference/attendees')->assertOk()->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.registration_id', $otherRegistration->id);
        $this->getJson('/api/my-conference/attendees?search='.$user->email)->assertOk()->assertJsonCount(0, 'data');
        $this->getJson('/api/my-conference/attendees/'.$ownRegistration->id)->assertNotFound();
        $this->getJson('/api/bookmarks')->assertOk()->assertJsonCount(1, 'data')->assertJsonPath('data.0.id', $otherBookmark->id);
        $this->getJson('/api/infographics')->assertOk()->assertJsonPath('data.total_attendees', 1)
            ->assertJsonPath('data.geographic_distribution.0.total', 1)
            ->assertJsonPath('data.area_of_interest_breakdown.0.total', 1);

        // Even a stale device row must not make a deleted recipient eligible.
        $deleted->deviceTokens()->create(['token' => 'stale-device']);
        $notification = \App\Models\Notification::create([
            'conference_id' => $conference->id, 'title' => 'Fixture', 'message' => 'Fixture', 'created_by' => $staff->id,
        ]);
        $firebase = Mockery::mock(\App\Services\FirebaseNotificationService::class);
        $firebase->shouldReceive('send')->with($notification, ['fixture-other-device'])->once()
            ->andReturn(['success' => true, 'sent' => 1]);
        (new \App\Jobs\SendNotificationJob($notification))->handle($firebase);
        $this->asStaffChecks($staff, $conference->id, $ownRegistration->id);
    }

    public function test_deletion_rejects_missing_or_incorrect_password_guests_and_staff(): void
    {
        $user = Api01::user('User');
        $admin = Api01::user('Admin');
        $super = Api01::user('Super Admin');
        $conference = Api01::conference();
        $registration = $this->registration($user, $conference->id, 'PENDING');
        app(ProfilePhoto::class)->replace($user->id, UploadedFile::fake()->image('own.png')->get());

        $this->deleteJson('/api/me', ['current_password' => Api01::PASSWORD])->assertUnauthorized();
        $this->bearer($user)->deleteJson('/api/me')->assertUnprocessable()->assertJsonValidationErrors('current_password');
        $this->deleteJson('/api/me', ['current_password' => 'incorrect'])->assertUnprocessable()
            ->assertJsonValidationErrors('current_password');
        $this->getJson('/api/me')->assertOk();
        foreach ([$admin, $super] as $staff) {
            $this->bearer($staff)->deleteJson('/api/me', ['current_password' => Api01::PASSWORD])->assertForbidden();
            $this->getJson('/api/me')->assertOk();
        }
        $this->assertDatabaseCount('users', 3);
        $this->assertDatabaseCount('personal_access_tokens', 3);
        $this->assertDatabaseHas('registrations', ['id' => $registration->id]);
        $this->assertTrue(app(ProfilePhoto::class)->exists($user->id));
    }

    public function test_photo_cleanup_failure_rolls_back_database_deletion(): void
    {
        $user = Api01::user('User');
        $registration = $this->registration($user, Api01::conference()->id, 'RETAIN');
        $disk = Mockery::mock(\Illuminate\Filesystem\FilesystemAdapter::class);
        $key = "profile-photos/{$user->id}.image";
        $disk->shouldReceive('exists')->with($key)->once()->andReturnTrue();
        $disk->shouldReceive('get')->with($key)->once()->andReturn('synthetic photo backup');
        $disk->shouldReceive('delete')->with($key)->once()->andReturnFalse();
        Storage::shouldReceive('disk')->with('local')->twice()->andReturn($disk);

        $this->bearer($user)->deleteJson('/api/me', ['current_password' => Api01::PASSWORD])
            ->assertInternalServerError();
        $this->assertDatabaseHas('users', ['id' => $user->id]);
        $this->assertNotSoftDeleted('users', ['id' => $user->id]);
        $this->assertDatabaseHas('registrations', ['id' => $registration->id]);
        $this->assertDatabaseHas('personal_access_tokens', ['tokenable_id' => $user->id]);
    }

    public function test_deletion_requires_a_persisted_bearer_token(): void
    {
        $user = Api01::user('User');
        Sanctum::actingAs($user);

        $this->deleteJson('/api/me', ['current_password' => Api01::PASSWORD])->assertUnauthorized();
        $this->assertDatabaseHas('users', ['id' => $user->id]);
    }

    public function test_partial_and_damaged_uploads_leave_only_the_original_file(): void
    {
        $user = Api01::user('User');
        $original = UploadedFile::fake()->image('ok.png', 12, 12)->get();
        app(ProfilePhoto::class)->replace($user->id, $original);
        $webp = UploadedFile::fake()->image('ok.webp', 16, 16)->get();
        $jpeg = file_get_contents(__DIR__.'/../Fixtures/truncated-100.jpg');
        $this->assertSame(256, getimagesizefromstring($jpeg)[0]);
        $this->bearer($user);
        foreach ([
            'partial.jpg' => $jpeg,
            'partial.png' => substr($original, 0, -4),
            'crc.png' => substr_replace($original, "\0\0\0\0", -4),
            'partial.webp' => substr($webp, 0, -4),
            'corrupt.webp' => substr_replace($webp, 'FAIL', 12, 4),
        ] as $name => $bytes) {
            $file = UploadedFile::fake()->createWithContent($name, $bytes);
            $this->post('/api/profile', $this->profile($file), ['Accept' => 'application/json'])
                ->assertUnprocessable()->assertJsonValidationErrors('photo');
            $this->assertSame($original, $this->get('/api/profile/photo')->assertOk()->getContent());
            $this->assertSame('Synthetic User', $user->fresh()->name);
            $this->assertSame(["profile-photos/{$user->id}.image"], Storage::disk('local')->allFiles());
        }
    }

    public function test_removal_is_attendee_owned_idempotent_and_clears_directory_links(): void
    {
        $owner = Api01::user('User');
        $other = Api01::user('User', ['email' => 'viewer@example.test']);
        $conference = Api01::conference();
        $row = $this->registration($owner, $conference->id, 'OWN');
        $this->registration($other, $conference->id, 'OTHER');
        $bytes = UploadedFile::fake()->image('valid.png')->get();
        $photos = app(ProfilePhoto::class);
        $photos->replace($owner->id, $bytes);
        $photos->replace($other->id, $bytes);
        $path = '/api/profile/photo';
        $this->deleteJson($path)->assertUnauthorized();
        foreach (['Admin', 'Super Admin'] as $role) {
            $this->bearer(Api01::user($role))->deleteJson($path)->assertForbidden();
        }
        $blocked = Api01::user('User', ['email' => 'blocked@example.test', 'status' => 'rejected']);
        $this->bearer($blocked)->deleteJson($path)->assertForbidden();
        $this->bearer($other)->postJson('/api/bookmarks/'.$row->id)->assertCreated();
        $detail = '/api/my-conference/attendees/'.$row->id;
        $url = route('attendee.photo', ['registration' => $row->id]);
        $this->getJson($detail)->assertOk()->assertJsonPath('data.user.photo_url', $url);
        $before = $owner->fresh()->getAttributes();
        $this->bearer($owner)->deleteJson($path, ['user_id' => $other->id])->assertUnprocessable();
        $this->deleteJson($path.'?path=other')->assertUnprocessable();
        $this->assertSame($bytes, $photos->read($owner->id));
        for ($i = 0; $i < 2; $i++) {
            $this->deleteJson($path)->assertOk()->assertExactJson(['success' => true, 'data' => ['photo_url' => null]]);
        }
        $this->assertSame($before, $owner->fresh()->getAttributes());
        $this->assertSame($bytes, $photos->read($other->id));
        $this->getJson('/api/me')->assertOk()->assertJsonPath('data.photo_url', null);
        $this->getJson($path)->assertNotFound();
        $this->bearer($other)->getJson($url)->assertNotFound();
        $this->getJson($detail)->assertOk()->assertJsonPath('data.user.photo_url', null);
        $this->getJson('/api/bookmarks')->assertOk()->assertJsonPath('data.0.attendee.photo_url', null);
    }

    public function test_photo_removal_storage_failure_is_sanitized(): void
    {
        $user = Api01::user('User');
        $disk = Mockery::mock(\Illuminate\Filesystem\FilesystemAdapter::class);
        $key = "profile-photos/{$user->id}.image";
        $disk->shouldReceive('exists')->with($key)->once()->andReturnTrue();
        $disk->shouldReceive('delete')->with($key)->once()->andReturnFalse();
        Storage::shouldReceive('disk')->with('local')->twice()->andReturn($disk);
        $this->bearer($user)->deleteJson('/api/profile/photo')->assertInternalServerError()
            ->assertExactJson(['success' => false, 'message' => 'Unable to remove profile photo.']);
        $this->assertNotSoftDeleted($user);
    }

    public function test_password_reset_public_response_and_delivery(): void
    {
        $user = Api01::user('User');
        $blocked = Api01::user('User', ['email' => 'inactive@example.test', 'status' => 'rejected']);
        $deleted = Api01::user('User', ['email' => 'deleted@example.test']);
        $deleted->delete();
        $path = '/api/forgot-password';
        $this->postJson($path, ['email' => 'bad'])->assertUnprocessable()->assertJsonValidationErrors('email');
        foreach ([$user->email, 'missing@example.test', $blocked->email, $deleted->email, $user->email] as $email) {
            $this->postJson($path, compact('email'))->assertOk()->assertExactJson([
                'success' => true, 'message' => 'If the account is eligible, a password reset link will be sent.',
            ]);
        }
        Notification::assertSentToTimes($user, \Illuminate\Auth\Notifications\ResetPassword::class, 1);
        Notification::assertCount(1);
        $this->assertDatabaseCount('password_reset_tokens', 1);
        $this->postJson($path, ['email' => 'missing@example.test'])->assertStatus(429);
    }

    public function test_reset_transport_errors_are_not_public(): void
    {
        Password::shouldReceive('sendResetLink')->once()->andThrow(new \RuntimeException('private transport error'));
        $this->postJson('/api/forgot-password', ['email' => 'fixture@example.test'])->assertOk()
            ->assertExactJson(['success' => true, 'message' => 'If the account is eligible, a password reset link will be sent.']);
    }

    private function bearer(User $user): self
    {
        Auth::forgetGuards();

        return $this->withToken($user->createToken('attendee-account-fixture')->plainTextToken);
    }

    private function asStaffChecks(User $staff, int $conferenceId, int $registrationId): void
    {
        $this->bearer($staff)->getJson('/api/admin/conferences/'.$conferenceId.'/attendees')
            ->assertOk()->assertJsonCount(1, 'data');
        $this->getJson('/api/admin/attendees/'.$registrationId)->assertNotFound();
        $this->getJson('/api/attendees/'.$registrationId.'/photo')->assertNotFound();
        $this->getJson('/api/admin/registrations/'.$registrationId)->assertOk()
            ->assertJsonPath('data.ticket_reference', 'OWN')->assertJsonPath('data.approval_status', 'approved')
            ->assertJsonPath('data.user.email', null)->assertJsonPath('data.user.photo_url', null);
        $this->patchJson('/api/admin/registrations/'.$registrationId.'/approval', ['approval_status' => 'rejected'])
            ->assertNotFound();
        $this->assertDatabaseHas('registrations', ['id' => $registrationId, 'approval_status' => 'approved']);
    }

    private function profile(UploadedFile $file): array
    {
        return [
            '_method' => 'PUT', 'name' => 'Fixture Profile', 'phone' => '1234567890',
            'company_name' => 'Fixture Company', 'designation' => 'Fixture Role',
            'city' => 'Fixture City', 'state' => 'Fixture State', 'photo' => $file,
        ];
    }

    private function registration(User $user, int $conference, string $reference): \App\Models\Registration
    {
        return $user->registrations()->create([
            'conference_id' => $conference, 'ticket_reference' => $reference, 'approval_status' => 'approved',
        ]);
    }
}
