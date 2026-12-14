<?php

namespace Tests\Feature;

use App\Models\Conference;
use App\Models\Registration;
use App\Models\Ticket;
use App\Models\User;
use Illuminate\Auth\Notifications\VerifyEmail;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Notification;
use PHPUnit\Framework\Attributes\DataProvider;
use RuntimeException;
use Tests\Support\Api01;
use Tests\TestCase;

final class Api02RegistrationBaselineTest extends TestCase
{
    private const REFERENCE = 'EVT-000123';
    private const EMAIL = 'attendee@example.test';
    private const PASSWORD = 'Synthetic-Registration1!';

    private Conference $conference;
    private Ticket $ticket;

    protected function setUp(): void
    {
        parent::setUp();
        Api01::guard(':memory:');
        Api01::migrate();
        $this->travelTo(now()->setDate(2026, 12, 11)->setTime(12, 0));
        Api01::user('User');
        $this->conference = Api01::conference();
        $this->ticket = $this->conference->tickets()->create([
            'ticket_reference' => self::REFERENCE,
            'ticket_holder_name' => 'Name on ticket',
            'ticket_holder_email' => self::EMAIL,
            'ticket_source' => 'Eventbrite',
        ])->refresh();
    }

    public function test_registration_consumes_an_api_imported_ticket_and_uses_its_conference(): void
    {
        $admin = Api01::user('Admin');
        $other = Api01::conference('other-conference');
        $path = tempnam(sys_get_temp_dir(), 'api02-');
        try {
            Api01::xlsx($path, [['000042', 'Name on ticket', self::EMAIL, 'Eventbrite']]);
            $token = $admin->createToken('fixture')->plainTextToken;
            $this->post('/api/admin/tickets/import', [
                'conference_id' => $this->conference->id,
                'file' => new UploadedFile($path, 'tickets.xlsx', null, null, true),
            ], ['Accept' => 'application/json', 'Authorization' => 'Bearer '.$token])->assertOk();
        } finally {
            unlink($path);
        }

        $this->postJson('/api/register', $this->payload([
            'ticket_reference' => '000042', 'conference_id' => $other->id, 'email' => strtoupper(self::EMAIL),
        ]))->assertCreated()->assertExactJson([
            'success' => true,
            'message' => 'Registration successful. Please verify your email. After verification your account will be reviewed by the administrator.',
        ]);

        $user = User::where('email', strtoupper(self::EMAIL))->sole();
        $this->assertSame('User', $user->role->name);
        $this->assertSame('Entered Name', $user->name);
        $this->assertSame('pending', $user->status);
        $this->assertNull($user->email_verified_at);
        $this->assertNotSame(self::PASSWORD, $user->password);
        $this->assertTrue(Hash::check(self::PASSWORD, $user->password));
        $this->assertDatabaseHas('registrations', [
            'user_id' => $user->id, 'conference_id' => $this->conference->id, 'ticket_reference' => '000042',
            'ticket_source' => 'Eventbrite', 'approval_status' => 'pending', 'ticket_metadata' => null,
        ]);
        $this->assertDatabaseMissing('registrations', ['user_id' => $user->id, 'conference_id' => $other->id]);
        $this->assertDatabaseHas('tickets', [
            'ticket_reference' => '000042', 'status' => 'used', 'used_by_user_id' => $user->id, 'used_at' => now(),
        ]);
        Notification::assertSentTo($user, VerifyEmail::class, fn ($notification, $channels) => $channels === ['mail']);
        Notification::assertCount(1);
    }

    public function test_every_required_field_is_reported_missing(): void
    {
        $before = $this->snapshot();
        $this->postJson('/api/register', [])->assertUnprocessable()->assertJsonValidationErrors([
            'ticket_reference', 'name', 'phone', 'company_name', 'designation', 'city', 'state', 'email', 'password',
        ]);
        $this->assertUnchanged($before);
    }

    public static function requestValidation(): array
    {
        return [
            'invalid email' => [['email' => 'invalid'], 'email'],
            'blank reference' => [['ticket_reference' => ' '], 'ticket_reference'],
            'password confirmation' => [['password_confirmation' => 'different'], 'password'],
            'oversized name' => [['name' => str_repeat('X', 256)], 'name'],
            'oversized interest' => [['area_of_interest' => str_repeat('X', 256)], 'area_of_interest'],
            'oversized reference' => [['ticket_reference' => str_repeat('X', 101)], 'ticket_reference'],
        ];
    }

    #[DataProvider('requestValidation')]
    public function test_request_validation_leaves_records_unchanged(array $overrides, string $field): void
    {
        $before = $this->snapshot();
        $this->postJson('/api/register', $this->payload($overrides))->assertUnprocessable()
            ->assertJsonValidationErrors($field);
        $this->assertUnchanged($before);
    }

    public function test_duplicate_email_is_rejected_before_consuming_ticket(): void
    {
        Api01::user('User', ['email' => self::EMAIL]);
        $before = $this->snapshot();
        $this->postJson('/api/register', $this->payload())->assertUnprocessable()->assertJsonValidationErrors('email');
        $this->assertUnchanged($before);
    }

    public static function businessRejections(): array
    {
        return [
            ['unknown', 422, 'Invalid ticket reference.'],
            ['used', 422, 'This ticket has already been used.'],
            ['email mismatch', 422, 'Email does not match the uploaded ticket.'],
            ['inactive', 404, 'Conference not found or inactive.'],
            ['deleted', 404, 'Conference not found or inactive.'],
        ];
    }

    #[DataProvider('businessRejections')]
    public function test_business_rejections_leave_records_unchanged(string $scenario, int $status, string $message): void
    {
        $overrides = match ($scenario) {
            'unknown' => ['ticket_reference' => 'UNKNOWN'],
            'email mismatch' => ['email' => 'different@example.test'],
            default => [],
        };
        match ($scenario) {
            'used' => $this->ticket->update(['status' => 'used']),
            'inactive' => $this->conference->update(['status' => 'inactive']),
            'deleted' => $this->conference->delete(),
            default => null,
        };
        $before = $this->snapshot();
        $this->postJson('/api/register', $this->payload($overrides))->assertStatus($status)
            ->assertExactJson(['success' => false, 'message' => $message]);
        $this->assertUnchanged($before);
    }

    public static function window(): array
    {
        return [
            'before' => ['2026-12-10 23:59:59', 422],
            'opening midnight' => ['2026-12-11 00:00:00', 201],
            'opening afternoon' => ['2026-12-11 15:00:00', 201],
            'opening last second' => ['2026-12-11 23:59:59', 201],
            'middle' => ['2026-12-12 12:00:00', 201],
            'closing midnight' => ['2026-12-13 00:00:00', 201],
            'closing last second' => ['2026-12-13 23:59:59', 201],
            'after' => ['2026-12-14 00:00:00', 422],
            'single day opens' => ['2026-12-11 00:00:00', 201, '2026-12-11'],
            'single day closes' => ['2026-12-11 23:59:59', 201, '2026-12-11'],
            'after single day' => ['2026-12-12 00:00:00', 422, '2026-12-11'],
        ];
    }

    #[DataProvider('window')]
    public function test_window_boundaries_are_inclusive(string $instant, int $status, string $end = '2026-12-13'): void
    {
        $this->assertSame('UTC', config('app.timezone'));
        $this->travelTo(\Illuminate\Support\Carbon::parse($instant, 'UTC'));
        $this->conference->update(['active_start_date' => '2026-12-11', 'active_end_date' => $end]);
        $before = $this->snapshot();
        $result = $this->postJson('/api/register', $this->payload())->assertStatus($status);
        if ($status === 201) {
            $this->assertDatabaseHas('tickets', ['ticket_reference' => self::REFERENCE, 'status' => 'used']);
        } else {
            $result->assertExactJson(['success' => false, 'message' => 'Conference registration is closed.']);
            $this->assertUnchanged($before);
        }
    }

    public static function optionalFields(): iterable
    {
        $fields = ['area_of_interest', 'linkedin_url', 'remarks'];
        foreach ($fields as $field) {
            yield "$field omitted" => [[$field], 'omit'];
            yield "$field null" => [[$field], 'null'];
        }
        yield 'all omitted' => [$fields, 'omit'];
        yield 'all null' => [$fields, 'null'];
        yield 'all empty strings' => [$fields, 'empty'];
        yield 'all valid supplied' => [[], 'valid'];
    }

    #[DataProvider('optionalFields')]
    public function test_optional_profile_fields_preserve_the_registration_contract(array $fields, string $mode): void
    {
        $payload = $this->payload();
        $expected = array_intersect_key($payload, array_flip(['area_of_interest', 'linkedin_url', 'remarks']));
        foreach ($fields as $field) {
            $expected[$field] = '';
            if ($mode === 'omit') {
                unset($payload[$field]);
            } else {
                $payload[$field] = $mode === 'empty' ? '' : null;
            }
        }

        $this->postJson('/api/register', $payload)->assertCreated()
            ->assertExactJson([
                'success' => true,
                'message' => 'Registration successful. Please verify your email. After verification your account will be reviewed by the administrator.',
            ]);
        $this->assertDatabaseHas('users', $expected + ['email' => self::EMAIL, 'status' => 'pending']);
        $user = User::where('email', self::EMAIL)->sole();
        $this->assertDatabaseHas('registrations', ['user_id' => $user->id, 'approval_status' => 'pending']);
        $this->assertDatabaseHas('tickets', ['id' => $this->ticket->id, 'status' => 'used', 'used_by_user_id' => $user->id]);
        Notification::assertSentTo($user, VerifyEmail::class);
        $token = $user->createToken('profile-fixture')->plainTextToken;
        $profile = $this->withToken($token)->getJson('/api/me')->assertOk();
        foreach ($expected as $field => $value) {
            $profile->assertJsonPath('data.'.$field, $value);
        }
    }

    public static function columnLengths(): iterable
    {
        $urlPrefix = 'https://example.test/';
        $url = $urlPrefix.str_repeat('a', 255 - strlen($urlPrefix));
        yield 'linkedin URL' => ['linkedin_url', $url];
        foreach (['name', 'company_name', 'designation', 'city', 'state', 'area_of_interest'] as $field) {
            yield $field => [$field, str_repeat('a', 255)];
        }
    }

    #[DataProvider('columnLengths')]
    public function test_schema_string_length_boundary(string $field, string $maximum): void
    {
        $this->assertSame(255, strlen($maximum));
        $before = $this->snapshot();
        $this->postJson('/api/register', $this->payload([$field => $maximum.'x']))
            ->assertUnprocessable()->assertJsonValidationErrors($field);
        $this->assertUnchanged($before);

        $this->postJson('/api/register', $this->payload([$field => $maximum]))->assertCreated();
        $this->assertDatabaseHas('users', ['email' => self::EMAIL, $field => $maximum]);
    }

    public function test_email_respects_existing_address_validation_and_database_length(): void
    {
        $email = str_repeat('a', 64).'@'.implode('.', [
            str_repeat('b', 45), str_repeat('c', 45), str_repeat('d', 45), str_repeat('e', 47), 'test',
        ]);
        $this->assertSame(255, strlen($email));
        $this->ticket->update(['ticket_holder_email' => $email]);
        $before = $this->snapshot();

        $this->postJson('/api/register', $this->payload(['email' => $email.'x']))
            ->assertUnprocessable()
            ->assertJsonPath('errors.email', ['The email field must not be greater than 255 characters.']);
        $this->assertUnchanged($before);

        $this->postJson('/api/register', $this->payload(['email' => $email]))->assertCreated();
        $this->assertDatabaseHas('users', ['email' => $email]);
    }

    public function test_failure_after_user_and_registration_creation_rolls_back_all_writes(): void
    {
        Ticket::updating(function (Ticket $ticket) {
            if ($ticket->ticket_reference === self::REFERENCE && $ticket->status === 'used') {
                $this->assertDatabaseHas('users', ['email' => self::EMAIL]);
                $this->assertDatabaseHas('registrations', ['ticket_reference' => self::REFERENCE]);
                throw new RuntimeException('Synthetic failure before consuming ticket');
            }
        });

        $before = $this->snapshot();
        $this->postJson('/api/register', $this->payload())->assertInternalServerError()
            ->assertJsonPath('message', 'Registration failed.');
        $this->assertUnchanged($before);
    }

    public function test_a_ticket_claimed_after_initial_read_cannot_be_reused(): void
    {
        $winner = Api01::user('User', ['email' => 'winner@example.test']);
        $firstRead = true;
        Ticket::retrieved(function (Ticket $ticket) use (&$firstRead, $winner) {
            if ($firstRead && $ticket->id === $this->ticket->id) {
                $firstRead = false;
                Ticket::whereKey($ticket->id)->update([
                    'status' => 'used', 'used_by_user_id' => $winner->id, 'used_at' => now(),
                ]);
            }
        });

        $this->postJson('/api/register', $this->payload())->assertUnprocessable()
            ->assertJsonPath('message', 'This ticket is no longer available.');
        $this->assertDatabaseMissing('users', ['email' => self::EMAIL]);
        $this->assertDatabaseCount('registrations', 0);
        $this->assertSame($winner->id, $this->ticket->fresh()->used_by_user_id);
        Notification::assertNothingSent();
    }

    private function payload(array $overrides = []): array
    {
        return array_replace([
            'ticket_reference' => self::REFERENCE, 'name' => 'Entered Name', 'phone' => '1234567890',
            'company_name' => 'Fixture Company', 'designation' => 'Fixture', 'city' => 'Fixture City',
            'state' => 'Fixture State', 'area_of_interest' => 'Fixture Interest',
            'linkedin_url' => 'https://example.test/profile', 'remarks' => 'Fixture',
            'email' => self::EMAIL, 'password' => self::PASSWORD, 'password_confirmation' => self::PASSWORD,
        ], $overrides);
    }

    private function snapshot(): array
    {
        return [
            User::query()->orderBy('id')->get()->modelKeys(),
            Registration::query()->orderBy('id')->get()->modelKeys(),
            $this->ticket->fresh()->getRawOriginal(),
        ];
    }

    private function assertUnchanged(array $before): void
    {
        $this->assertSame($before, $this->snapshot());
        Notification::assertNothingSent();
    }
}
