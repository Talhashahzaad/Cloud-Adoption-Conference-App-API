<?php

namespace Tests\Feature;

use App\Models\Registration;
use App\Models\User;
use Illuminate\Auth\Notifications\VerifyEmail;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\URL;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Support\Api01;
use Tests\TestCase;

final class UatWorkflowTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        Api01::guard(':memory:');
        Api01::migrate();
    }

    public function test_watchlist_and_attendee_login_follow_verification_and_approval(): void
    {
        $admin = Api01::user('Admin');
        $super = Api01::user('Super Admin');
        $attendee = Api01::user('User', ['status' => 'pending', 'email_verified_at' => null]);
        $conference = Api01::conference();
        $registration = $attendee->registrations()->create([
            'conference_id' => $conference->id, 'ticket_reference' => 'WATCH-01',
            'ticket_source' => 'Eventbrite', 'approval_status' => 'pending',
        ]);
        $path = '/api/admin/registrations/'.$registration->id;
        $credentials = ['email' => $attendee->email, 'password' => Api01::PASSWORD];

        $this->getJson($path)->assertUnauthorized();
        $this->as($attendee)->getJson('/api/admin/registrations?status=pending')->assertForbidden();
        $this->patchJson($path.'/approval', ['approval_status' => 'approved'])->assertForbidden();
        $this->postJson('/api/login', $credentials)->assertForbidden()->assertJsonPath('code', 'email_not_verified');
        URL::forceRootUrl(config('app.url'));
        $this->get((new VerifyEmail())->toMail($attendee)->viewData['url'])->assertOk();
        $this->postJson('/api/login', $credentials)->assertForbidden()->assertJsonPath('code', 'pending_approval');

        $this->as($admin)->getJson('/api/admin/registrations?status=pending')->assertOk()
            ->assertJsonCount(1, 'data')->assertJsonPath('data.0.id', $registration->id);
        $this->getJson($path)->assertOk()->assertJsonPath('data.ticket_reference', 'WATCH-01')
            ->assertJsonPath('data.ticket_source', 'Eventbrite')
            ->assertJsonPath('data.conference.id', $conference->id)
            ->assertJsonPath('data.user.email', $attendee->email);
        $this->patchJson($path.'/approval', ['approval_status' => 'invalid'])->assertUnprocessable()
            ->assertJsonValidationErrors('approval_status');
        $this->patchJson($path.'/approval', ['approval_status' => 'approved', 'approval_remarks' => 'Fixture'])
            ->assertOk()->assertJsonPath('data.approval_status', 'approved')
            ->assertJsonPath('data.approved_by', $admin->id);
        $this->assertSame('approved', $attendee->fresh()->status);
        $this->getJson('/api/admin/registrations?status=pending')->assertOk()->assertJsonCount(0, 'data');

        $login = $this->postJson('/api/login', $credentials)->assertOk()
            ->assertJsonPath('data.user.registrations.0.conference_id', $conference->id);
        $token = $login->json('data.token');
        $spare = $attendee->createToken('spare');
        Auth::forgetGuards();
        $this->withToken($token)->postJson('/api/logout')->assertOk();
        Auth::forgetGuards();
        $this->getJson('/api/me')->assertUnauthorized();
        $this->assertDatabaseHas('personal_access_tokens', ['id' => $spare->accessToken->id]);

        $this->as($super)->patchJson($path.'/approval', ['approval_status' => 'rejected'])
            ->assertOk()->assertJsonPath('data.approval_status', 'rejected');
        $this->assertSame('rejected', $attendee->fresh()->status);
        $this->postJson('/api/login', $credentials)->assertForbidden()->assertJsonPath('code', 'registration_rejected');
    }

    public function test_profile_keeps_omitted_values_and_clears_explicit_nulls(): void
    {
        $user = Api01::user('User', [
            'linkedin_url' => 'https://www.linkedin.com/in/fixture',
            'remarks' => 'Existing remarks',
        ]);
        $data = $this->profile(['name' => 'Updated Fixture', 'email' => 'ignored@example.test', 'status' => 'rejected', 'role_id' => 999]);
        $this->putJson('/api/profile', $data)->assertUnauthorized();
        $this->as($user)->putJson('/api/profile', $data)->assertOk()
            ->assertJsonPath('data.name', 'Updated Fixture')->assertJsonPath('data.email', $user->email)
            ->assertJsonPath('data.status', 'approved')->assertJsonPath('data.role.name', 'User')
            ->assertJsonPath('data.remarks', 'Existing remarks')
            ->assertJsonPath('data.linkedin_url', 'https://www.linkedin.com/in/fixture');
        $this->putJson('/api/profile', array_replace($data, [
            'area_of_interest' => null, 'linkedin_url' => null, 'remarks' => null,
        ]))->assertOk()->assertJsonPath('data.linkedin_url', '');
        $this->assertDatabaseHas('users', ['id' => $user->id, 'email' => $user->email, 'status' => 'approved',
            'role_id' => $user->role_id, 'area_of_interest' => '', 'linkedin_url' => '', 'remarks' => '']);
        $this->putJson('/api/profile', array_replace($data, ['linkedin_url' => 'not-a-url']))
            ->assertUnprocessable()->assertJsonValidationErrors('linkedin_url');
        $this->putJson('/api/profile', array_replace($data, ['linkedin_url' => 'https://example.test/'.str_repeat('x', 255)]))
            ->assertUnprocessable()->assertJsonValidationErrors('linkedin_url');
        $this->putJson('/api/profile', [])->assertUnprocessable()->assertJsonValidationErrors('name');
    }

    public function test_super_admin_can_create_admins_and_regular_admin_cannot(): void
    {
        $super = Api01::user('Super Admin');
        $admin = Api01::user('Admin');
        $data = $this->profile([
            'email' => 'new-admin@example.test', 'area_of_interest' => 'Fixture',
            'password' => Api01::PASSWORD, 'password_confirmation' => Api01::PASSWORD,
        ]);
        $this->as($admin)->postJson('/api/admin/admins', $data)->assertForbidden();
        $this->as($super)->postJson('/api/admin/admins', [])->assertUnprocessable()->assertJsonValidationErrors('name');
        $this->postJson('/api/admin/admins', $data)->assertCreated()
            ->assertJsonPath('data.role.name', 'Admin')->assertJsonPath('data.status', 'approved')
            ->assertJsonPath('data.linkedin_url', '')->assertJsonPath('data.remarks', '');
        $created = User::where('email', $data['email'])->sole();
        $this->assertNotNull($created->email_verified_at);
        $this->assertTrue(Hash::check(Api01::PASSWORD, $created->password));
        $this->postJson('/api/admin/admins', $data)->assertUnprocessable()->assertJsonValidationErrors('email');
        $this->postJson('/api/admin/admins', array_replace($data, [
            'email' => 'second-admin@example.test', 'linkedin_url' => null, 'remarks' => null,
        ]))->assertCreated()->assertJsonPath('data.linkedin_url', '')->assertJsonPath('data.remarks', '');
    }

    public static function staffRoles(): array
    {
        return [['Admin'], ['Super Admin']];
    }

    #[DataProvider('staffRoles')]
    public function test_staff_can_create_and_edit_conferences(string $role): void
    {
        $staff = Api01::user($role);
        $data = [
            'title' => 'Fixture Conference', 'conference_date' => '2027-01-10',
            'venue_name' => 'Fixture', 'venue_address' => 'Fixture Address', 'venue_city' => 'City',
            'venue_state' => 'State', 'active_start_date' => '2027-01-01', 'active_end_date' => '2027-01-10',
            'google_map_url' => 'https://example.test/map', 'status' => 'active',
        ];
        $this->as($staff)->postJson('/api/admin/conferences', [])->assertUnprocessable()->assertJsonValidationErrors('title');
        $id = $this->postJson('/api/admin/conferences', $data)->assertCreated()
            ->assertJsonPath('data.status', 'active')->json('data.id');
        $this->putJson('/api/admin/conferences/'.$id, array_replace($data, ['venue_name' => 'Updated Venue']))
            ->assertOk()->assertJsonPath('data.venue_name', 'Updated Venue');
        $this->assertDatabaseHas('conferences', ['id' => $id, 'created_by' => $staff->id, 'venue_name' => 'Updated Venue']);
        $this->as(Api01::user('User'))->postJson('/api/admin/conferences', $data)->assertForbidden();
    }

    public function test_change_password_checks_current_password_and_confirmation_and_updates_login(): void
    {
        $user = Api01::user('User');
        $new = 'Fixture-New-Password1!';
        $data = ['current_password' => Api01::PASSWORD, 'password' => $new, 'password_confirmation' => $new];
        $this->putJson('/api/change-password', $data)->assertUnauthorized();
        $this->as($user)->putJson('/api/change-password', array_replace($data, ['current_password' => 'wrong']))
            ->assertUnprocessable()->assertJsonPath('message', 'Current password is incorrect.');
        $this->putJson('/api/change-password', array_replace($data, ['password_confirmation' => 'wrong']))
            ->assertUnprocessable()->assertJsonValidationErrors('password');
        $this->assertTrue(Hash::check(Api01::PASSWORD, $user->fresh()->password));
        $this->putJson('/api/change-password', $data)->assertOk()
            ->assertExactJson(['success' => true, 'message' => 'Password changed successfully.']);
        $this->assertTrue(Hash::check($new, $user->fresh()->password));
        $this->postJson('/api/login', ['email' => $user->email, 'password' => Api01::PASSWORD])->assertUnauthorized();
        $this->postJson('/api/login', ['email' => $user->email, 'password' => $new])->assertOk();
    }

    public function test_linkedin_is_available_before_bookmarking_and_stays_conference_scoped(): void
    {
        $conference = Api01::conference();
        $viewer = Api01::user('User');
        $url = 'https://www.linkedin.com/in/fixture';
        $attendee = Api01::user('User', ['email' => 'peer@example.test', 'linkedin_url' => $url]);
        $outside = Api01::user('User', ['email' => 'outside@example.test']);
        $attach = fn (User $user, int $id, string $reference): Registration => $user->registrations()->create([
            'conference_id' => $id, 'ticket_reference' => $reference, 'approval_status' => 'approved',
        ]);
        $attach($viewer, $conference->id, 'VIEW');
        $peer = $attach($attendee, $conference->id, 'PEER');
        $other = $attach($outside, Api01::conference('other')->id, 'OTHER');

        $this->as($viewer)->getJson('/api/my-conference/attendees?search=peer@example.test')->assertOk()
            ->assertJsonPath('data.0.user.linkedin_url', $url);
        $this->getJson('/api/my-conference/attendees/'.$peer->id)->assertOk()
            ->assertJsonPath('data.user.linkedin_url', $url);
        $this->getJson('/api/my-conference/attendees/'.$other->id)->assertNotFound();
        $this->postJson('/api/bookmarks/'.$peer->id)->assertCreated();
        $this->getJson('/api/bookmarks')->assertOk()->assertJsonPath('data.0.attendee.linkedin_url', $url);
        $this->as(Api01::user('Admin'))->getJson('/api/admin/attendees/'.$peer->id)->assertOk()
            ->assertJsonPath('data.user.linkedin_url', $url);
    }

    private function as(User $user): self
    {
        Auth::forgetGuards();

        return $this->withToken($user->createToken('uat-fixture')->plainTextToken);
    }

    private function profile(array $overrides = []): array
    {
        return array_replace([
            'name' => 'Fixture', 'phone' => '1234567890', 'company_name' => 'Fixture Company',
            'designation' => 'Fixture', 'city' => 'City', 'state' => 'State',
        ], $overrides);
    }
}
