<?php

use Illuminate\Contracts\Console\Kernel;
use Illuminate\Http\Request;
use Tests\Support\Api01;

require __DIR__.'/../../vendor/autoload.php';
$app = require __DIR__.'/../../bootstrap/app.php';
$app->useStoragePath(getenv('LARAVEL_STORAGE_PATH') ?: throw new RuntimeException('Isolated storage path required.'));
$app->make(Kernel::class)->bootstrap();

$database = getenv('API01_DB') ?: '';
if (! is_file($database) || ! str_starts_with(basename(dirname($database)), 'conference-api01-')
    || basename($database) !== 'baseline.sqlite') {
    throw new RuntimeException('Disposable API-01 database path required.');
}
Api01::guard($database);

if (PHP_SAPI === 'cli-server') {
    if (($_SERVER['HTTP_HOST'] ?? '') !== '127.0.0.1:18761') {
        http_response_code(400);
        return;
    }
    $app->handleRequest(Request::capture());
    return;
}

if (($argv[1] ?? '') === 'inspect') {
    echo json_encode(App\Models\Ticket::query()->orderBy('id')->get([
        'conference_id', 'ticket_reference', 'ticket_holder_name', 'ticket_holder_email', 'status',
    ])->toArray(), JSON_THROW_ON_ERROR);
    return;
}
if (($argv[1] ?? '') === 'inspect-registration') {
    echo json_encode([
        'users' => App\Models\User::query()->orderBy('id')->get([
            'id', 'email', 'status', 'email_verified_at', 'area_of_interest', 'linkedin_url', 'remarks',
        ]),
        'registrations' => App\Models\Registration::query()->orderBy('id')
            ->get(['user_id', 'conference_id', 'ticket_reference', 'approval_status']),
        'tickets' => App\Models\Ticket::query()->orderBy('id')
            ->get(['conference_id', 'ticket_reference', 'status', 'used_by_user_id']),
    ], JSON_THROW_ON_ERROR);
    return;
}
if (($argv[1] ?? '') === 'verification-fixture') {
    $user = App\Models\User::where('email', 'api02-attendee@example.test')->sole();
    $url = (new Illuminate\Auth\Notifications\VerifyEmail())->toMail($user)->viewData['url'];
    echo json_encode([
        'url' => $url,
        'expired' => Illuminate\Support\Facades\URL::temporarySignedRoute(
            'verification.verify', now()->subMinute(),
            ['id' => $user->id, 'hash' => sha1($user->getEmailForVerification())],
        ),
        'token' => $user->createToken('verification-fixture')->plainTextToken,
    ], JSON_THROW_ON_ERROR);
    return;
}
if (($argv[1] ?? '') !== 'setup') {
    throw new RuntimeException('Expected setup or inspect.');
}
Api01::migrate();
foreach (['Super Admin', 'Admin', 'User'] as $role) {
    Api01::user($role);
}
$first = Api01::conference();
$second = Api01::conference('api01-second');
$files = [
    'valid' => [['API01-VALID', 'Fixture Attendee', 'ATTENDEE@Example.Test', 'UAT']],
    'registration' => [
        ['000042', 'Fixture Attendee', 'api02-attendee@example.test', 'Eventbrite'],
        ['API02-OPTIONAL', 'Optional Fixture', 'api02-optional@example.test', 'Eventbrite'],
    ],
    'blank-email' => [['API01-BLANK', 'Blank Email', '', 'UAT']],
    'missing-reference' => [['', 'Missing Reference', 'fixture@example.test', 'UAT']],
    'wrong-headings' => [['API01-NOTIMPORTED', 'Wrong Headings']],
    'same-duplicate' => [['API01-VALID', 'Changed Name', 'other@example.test', 'UAT']],
    'cross-duplicate' => [['API01-ROLLBACK', 'Rollback Row', 'fixture@example.test'], ['API01-VALID', 'Conflict', 'fixture@example.test']],
    'mixed' => [['API01-MIXED-VALID', 'Valid Row', 'fixture@example.test'], ['', 'Skipped Row', 'other@example.test'], ['API01-MIXED-BLANK', 'Blank Row', '']],
];
foreach ($files as $name => $rows) {
    Api01::xlsx(dirname($database).'/'.$name.'.xlsx', $rows, $name === 'wrong-headings' ? ['wrong_header', 'name'] : Api01::HEADINGS);
}
echo json_encode(['database' => 'verified disposable SQLite', 'mail' => 'array', 'cache' => 'array',
    'session' => 'array', 'queue' => 'fake', 'notifications' => 'fake', 'outbound_http' => 'blocked',
    'conference_id' => $first->id, 'second_conference_id' => $second->id], JSON_THROW_ON_ERROR);
