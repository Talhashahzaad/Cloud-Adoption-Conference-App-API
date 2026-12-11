<?php

namespace Tests\Feature;

use App\Models\User;
use Illuminate\Auth\Notifications\VerifyEmail;
use Illuminate\Mail\Transport\ArrayTransport;
use Illuminate\Notifications\ChannelManager;
use Illuminate\Notifications\Events\NotificationSending;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\URL;
use PHPUnit\Framework\Attributes\DataProvider;
use RuntimeException;
use Tests\Support\Api01;
use Tests\TestCase;

final class Api03VerificationBaselineTest extends TestCase
{
    private const PUBLIC_RESEND = '/api/resend-verification';
    private const AUTH_RESEND = '/api/email/verification-notification';
    private const GENERIC = [
        'success' => true,
        'message' => 'If an unverified account exists for that email, a new verification link has been sent.',
    ];

    protected function setUp(): void
    {
        parent::setUp();
        Api01::guard(':memory:');
        Api01::migrate();
        $this->travelTo(now()->setDate(2026, 12, 11)->setTime(12, 0));
        URL::forceRootUrl(config('app.url'));
    }

    public function test_registration_email_renders_and_its_link_verifies_only_the_pending_account(): void
    {
        Notification::swap(new ChannelManager($this->app));
        $payload = $this->registrationPayload();
        $this->postJson('/api/register', $payload)->assertCreated();
        $user = User::where('email', $payload['email'])->sole();
        $transport = Mail::mailer()->getSymfonyTransport();
        $this->assertInstanceOf(ArrayTransport::class, $transport);
        $this->assertCount(1, $transport->messages());
        $mail = $transport->messages()->first()->getOriginalMessage();
        $this->assertSame($user->email, $mail->getTo()[0]->getAddress());
        $this->assertSame('Verify your email address', $mail->getSubject());
        $this->assertSame(1, preg_match('~<a href="([^"]+/api/email/verify/[^"]+)"~', $mail->getHtmlBody(), $match));
        $url = html_entity_decode($match[1]);
        $this->assertLink($url, $user);

        $this->get($url)->assertOk()->assertSee('Email Verified Successfully');
        $verifiedAt = $user->fresh()->email_verified_at;
        $this->assertNotNull($verifiedAt);
        $this->assertSame(now()->getTimestamp(), $verifiedAt->getTimestamp());
        $this->assertSame('pending', $user->fresh()->status);
        $this->assertDatabaseHas('registrations', ['user_id' => $user->id, 'approval_status' => 'pending']);
        $this->postJson('/api/login', ['email' => $user->email, 'password' => Api01::PASSWORD])
            ->assertForbidden()->assertJsonPath('code', 'pending_approval');

        $this->travel(5)->minutes();
        $this->get($url)->assertOk()->assertSee('Email Already Verified');
        $this->assertTrue($verifiedAt->equalTo($user->fresh()->email_verified_at));
    }

    public static function invalidSignatures(): array
    {
        return [['missing'], ['tampered'], ['expired'], ['retargeted']];
    }

    #[DataProvider('invalidSignatures')]
    public function test_invalid_signature_is_rejected_without_changes(string $failure): void
    {
        $user = $this->unverified();
        $other = $this->unverified(['email' => 'other@example.test']);
        $url = $this->link($user);
        $url = match ($failure) {
            'missing' => strtok($url, '?'),
            'tampered' => preg_replace('/signature=[^&]+/', 'signature=invalid', $url),
            'retargeted' => str_replace('/'.$user->id.'/'.sha1($user->email), '/'.$other->id.'/'.sha1($other->email), $url),
            'expired' => $url,
        };
        if ($failure === 'expired') {
            $this->travel(61)->minutes();
        }
        $before = $this->state();
        $this->get($url)->assertForbidden()->assertSee('Invalid signature');
        $this->assertSame($before, $this->state());
    }

    public function test_signed_wrong_hash_and_unknown_user_render_invalid_html_with_status_200(): void
    {
        $user = $this->unverified();
        $before = $this->state();
        foreach ([[$user->id, sha1('wrong@example.test')], [99999, sha1($user->email)]] as [$id, $hash]) {
            $url = URL::temporarySignedRoute('verification.verify', now()->addMinute(), compact('id', 'hash'));
            $this->get($url)->assertOk()->assertSee('Invalid Verification Link');
            $this->assertSame($before, $this->state());
        }
    }

    public function test_public_resend_validation_and_generic_response(): void
    {
        $user = $this->unverified();
        $verified = Api01::user('User', ['email' => 'verified@example.test']);
        foreach ([[], ['email' => 'not-an-email']] as $payload) {
            $this->postJson(self::PUBLIC_RESEND, $payload)->assertUnprocessable()->assertJsonValidationErrors('email');
        }

        foreach ([$user->email, $verified->email, 'unknown@example.test'] as $email) {
            $this->postJson(self::PUBLIC_RESEND, ['email' => $email])->assertOk()->assertExactJson(self::GENERIC);
        }
        Notification::assertCount(1);
        $mail = Notification::sent($user, VerifyEmail::class)->sole()->toMail($user);
        $url = $mail->viewData['url'];
        $this->assertLink($url, $user);
        $this->get($url)->assertOk()->assertSee('Email Verified Successfully');
    }

    public function test_public_resend_finds_mixed_case_address_on_isolated_sqlite(): void
    {
        $user = $this->unverified(['email' => 'MixedCase@Example.Test']);
        $this->postJson(self::PUBLIC_RESEND, ['email' => strtolower($user->email)])->assertOk()
            ->assertExactJson(self::GENERIC);
        Notification::assertSentTo($user, VerifyEmail::class);
    }

    public function test_public_resend_does_not_guess_between_case_sensitive_matches(): void
    {
        $selected = $this->unverified(['email' => 'Ambiguous@example.test']);
        $other = $this->unverified(['email' => 'ambiguous@example.test']);
        $this->postJson(self::PUBLIC_RESEND, ['email' => 'AMBIGUOUS@example.test'])->assertOk()
            ->assertExactJson(self::GENERIC);
        Notification::assertNothingSent();

        $this->postJson(self::PUBLIC_RESEND, ['email' => $selected->email])->assertOk()->assertExactJson(self::GENERIC);
        Notification::assertSentTo($selected, VerifyEmail::class);
        Notification::assertNotSentTo($other, VerifyEmail::class);
    }

    public function test_authenticated_resend_requires_a_token_and_returns_a_valid_link(): void
    {
        $user = $this->unverified();
        $this->postJson(self::AUTH_RESEND)->assertUnauthorized();
        $this->withToken($user->createToken('verification-fixture')->plainTextToken)
            ->postJson(self::AUTH_RESEND)->assertOk()
            ->assertExactJson(['success' => true, 'message' => 'Verification email sent.']);
        $url = Notification::sent($user, VerifyEmail::class)->sole()->toMail($user)->viewData['url'];
        $this->assertLink($url, $user);
        $this->get($url)->assertOk()->assertSee('Email Verified Successfully');
        $this->postJson(self::AUTH_RESEND)->assertOk();
        Notification::assertCount(2);
    }

    public function test_rejected_account_can_resend_and_verify_but_remains_rejected(): void
    {
        $user = $this->unverified(['status' => 'rejected']);
        $this->postJson(self::PUBLIC_RESEND, ['email' => $user->email])->assertOk()->assertExactJson(self::GENERIC);
        $url = Notification::sent($user, VerifyEmail::class)->sole()->toMail($user)->viewData['url'];
        $this->get($url)->assertOk()->assertSee('Email Verified Successfully');
        $this->assertNotNull($user->fresh()->email_verified_at);
        $this->assertSame('rejected', $user->fresh()->status);
        $this->postJson('/api/login', ['email' => $user->email, 'password' => Api01::PASSWORD])
            ->assertForbidden()->assertJsonPath('code', 'registration_rejected');
    }

    public function test_public_resend_has_normalized_address_and_ip_limits(): void
    {
        $user = $this->unverified();
        foreach ([$user->email, strtoupper($user->email), ' '.$user->email.' '] as $email) {
            $this->postJson(self::PUBLIC_RESEND, ['email' => $email])->assertOk();
        }
        $this->postJson(self::PUBLIC_RESEND, ['email' => $user->email])->assertStatus(429)
            ->assertJsonPath('code', 'too_many_requests');
        $this->travel(61)->seconds();
        $this->postJson(self::PUBLIC_RESEND, ['email' => $user->email])->assertStatus(429)
            ->assertJsonPath('code', 'too_many_requests');
        $this->travel(10)->minutes();
        $this->postJson(self::PUBLIC_RESEND, ['email' => $user->email])->assertOk();
        for ($i = 0; $i < 5; $i++) {
            $this->postJson(self::PUBLIC_RESEND, ['email' => "unknown{$i}@example.test"])->assertOk();
        }
        $this->postJson(self::PUBLIC_RESEND, ['email' => 'another@example.test'])->assertStatus(429);
        Notification::assertCount(4);
    }

    public function test_authenticated_resend_is_throttled(): void
    {
        $user = $this->unverified();
        $this->withToken($user->createToken('verification-fixture')->plainTextToken);
        for ($i = 0; $i < 6; $i++) {
            $this->postJson(self::AUTH_RESEND)->assertOk();
        }
        $this->postJson(self::AUTH_RESEND)->assertStatus(429);
        Notification::assertCount(6);
    }

    public function test_registration_survives_notification_exception_and_public_resend_recovers(): void
    {
        $payload = $this->registrationPayload();
        $fail = true;
        Notification::swap(new ChannelManager($this->app));
        Event::listen(NotificationSending::class, function (NotificationSending $event) use (&$fail) {
            if ($fail && $event->notification instanceof VerifyEmail) {
                throw new RuntimeException('Synthetic verification delivery failure');
            }
        });
        $transport = Mail::mailer()->getSymfonyTransport();
        $this->assertInstanceOf(ArrayTransport::class, $transport);

        $this->postJson('/api/register', $payload)->assertCreated()->assertJsonPath('success', true);
        $user = User::where('email', $payload['email'])->sole();
        $this->assertNull($user->email_verified_at);
        $this->assertSame('pending', $user->status);
        $this->assertDatabaseHas('registrations', ['user_id' => $user->id, 'approval_status' => 'pending']);
        $this->assertDatabaseHas('tickets', ['ticket_reference' => $payload['ticket_reference'],
            'status' => 'used', 'used_by_user_id' => $user->id]);
        $before = $this->state();
        $this->postJson('/api/register', $payload)->assertUnprocessable()->assertJsonValidationErrors('email');
        $this->postJson('/api/register', array_replace($payload, ['email' => 'other@example.test']))
            ->assertUnprocessable()->assertJsonPath('message', 'This ticket has already been used.');
        $this->postJson(self::PUBLIC_RESEND, ['email' => $user->email])->assertOk()->assertExactJson(self::GENERIC);
        $this->postJson(self::PUBLIC_RESEND, ['email' => 'unknown@example.test'])->assertOk()->assertExactJson(self::GENERIC);
        $this->withToken($user->createToken('fixture')->plainTextToken)
            ->postJson(self::AUTH_RESEND)->assertInternalServerError()->assertExactJson(['message' => 'Server Error']);
        $this->assertSame($before, $this->state());
        $this->assertCount(0, $transport->messages());

        $fail = false;
        $this->postJson(self::PUBLIC_RESEND, ['email' => $user->email])->assertOk()->assertExactJson(self::GENERIC);
        $this->assertCount(1, $transport->messages());
        $mail = $transport->messages()->first()->getOriginalMessage();
        $this->assertSame(1, preg_match('~<a href="([^"]+/api/email/verify/[^"]+)"~', $mail->getHtmlBody(), $match));
        $this->get(html_entity_decode($match[1]))->assertOk()->assertSee('Email Verified Successfully');
        $this->assertSame('pending', $user->fresh()->status);
    }

    private function link(User $user): string
    {
        return (new VerifyEmail())->toMail($user)->viewData['url'];
    }

    private function assertLink(string $url, User $user): void
    {
        $this->assertStringStartsWith(config('app.url').'/api/email/verify/'.$user->id.'/'.sha1($user->email).'?', $url);
        parse_str(parse_url($url, PHP_URL_QUERY), $query);
        $this->assertSame(now()->addMinutes(60)->getTimestamp(), (int) $query['expires']);
        $this->assertNotEmpty($query['signature']);
    }

    private function state(): array
    {
        return [
            User::query()->orderBy('id')->get(['id', 'status', 'email_verified_at'])->toArray(),
            \App\Models\Registration::query()->orderBy('id')->get()->toArray(),
            \App\Models\Ticket::query()->orderBy('id')->get()->toArray(),
        ];
    }

    private function unverified(array $overrides = []): User
    {
        return Api01::user('User', $overrides + ['email_verified_at' => null, 'status' => 'pending']);
    }

    private function registrationPayload(): array
    {
        Api01::user('User');
        $conference = Api01::conference();
        $conference->tickets()->create([
            'ticket_reference' => 'API03-VERIFY', 'ticket_holder_name' => 'Fixture Attendee',
            'ticket_holder_email' => 'attendee@example.test', 'ticket_source' => 'Eventbrite',
        ]);

        return [
            'ticket_reference' => 'API03-VERIFY', 'email' => 'attendee@example.test',
            'name' => 'Fixture Attendee', 'phone' => '1234567890', 'company_name' => 'Fixture Company',
            'designation' => 'Fixture', 'city' => 'Fixture City', 'state' => 'Fixture State',
            'password' => Api01::PASSWORD, 'password_confirmation' => Api01::PASSWORD,
        ];
    }
}
