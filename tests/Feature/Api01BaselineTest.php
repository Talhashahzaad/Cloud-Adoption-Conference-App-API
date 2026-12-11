<?php

namespace Tests\Feature;

use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Auth;
use PhpOffice\PhpSpreadsheet\IOFactory;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Support\Api01;
use Tests\TestCase;

final class Api01BaselineTest extends TestCase
{
    private array $temporaryFiles = [];

    protected function setUp(): void
    {
        parent::setUp();
        Api01::guard(':memory:');
        Api01::migrate();
    }

    protected function tearDown(): void
    {
        foreach ($this->temporaryFiles as $file) {
            if (is_file($file)) {
                unlink($file);
            }
        }
        parent::tearDown();
    }

    public static function roles(): array
    {
        return [['Super Admin'], ['Admin'], ['User']];
    }

    #[DataProvider('roles')]
    public function test_approved_roles_can_log_in_and_retrieve_identity(string $role): void
    {
        $user = Api01::user($role);
        if ($role === 'User') {
            $user->registrations()->create([
                'conference_id' => Api01::conference()->id, 'ticket_reference' => 'FIXTURE-REG',
                'approval_status' => 'approved',
            ]);
        }
        $token = $this->login($user->email)->assertOk()
            ->assertJsonPath('data.user.role.name', $role)->json('data.token');
        $response = $this->withToken($token)->getJson('/api/me')->assertOk()
            ->assertJsonPath('data.role.name', $role);
        if ($role === 'User') {
            $response->assertJsonPath('data.registrations.0.ticket_reference', 'FIXTURE-REG');
        }
    }

    public function test_wrong_password_is_rejected(): void
    {
        $this->login(Api01::user('User')->email, 'incorrect')->assertUnauthorized();
    }

    public function test_missing_login_fields_are_rejected(): void
    {
        $this->postJson('/api/login', [])->assertUnprocessable()->assertJsonValidationErrors(['email', 'password']);
    }

    public function test_unverified_login_is_rejected(): void
    {
        $this->login(Api01::user('User', ['email_verified_at' => null])->email)
            ->assertForbidden()->assertJsonPath('code', 'email_not_verified');
    }

    public function test_pending_login_is_rejected(): void
    {
        $this->login(Api01::user('User', ['status' => 'pending'])->email)
            ->assertForbidden()->assertJsonPath('code', 'pending_approval');
    }

    public function test_logout_invalidates_only_current_token(): void
    {
        $user = Api01::user('Admin');
        $current = $user->createToken('fixture-current');
        $other = $user->createToken('fixture-other');
        $this->withToken($current->plainTextToken)->postJson('/api/logout')->assertOk();
        $this->assertDatabaseMissing('personal_access_tokens', ['id' => $current->accessToken->id]);
        $this->assertDatabaseHas('personal_access_tokens', ['id' => $other->accessToken->id]);
        Auth::forgetGuards();
        $this->getJson('/api/me')->assertUnauthorized();
        Auth::forgetGuards();
        $this->withToken($other->plainTextToken)->getJson('/api/me')->assertOk();
    }

    public function test_guest_cannot_access_ticket_management(): void
    {
        $this->getJson('/api/admin/tickets')->assertUnauthorized();
        $this->postJson('/api/admin/tickets/import')->assertUnauthorized();
        $this->getJson('/api/admin/tickets/template')->assertUnauthorized();
    }

    public function test_user_cannot_access_ticket_management(): void
    {
        $this->authenticate('User');
        $this->getJson('/api/admin/tickets')->assertForbidden();
        $this->postJson('/api/admin/tickets/import')->assertForbidden();
        $this->getJson('/api/admin/tickets/template')->assertForbidden();
    }

    public function test_admin_cannot_access_super_admin_routes(): void
    {
        $this->authenticate();
        $this->getJson('/api/admin/admins')->assertForbidden();
    }

    public static function staff(): array
    {
        return [['Admin'], ['Super Admin']];
    }

    #[DataProvider('staff')]
    public function test_staff_can_list_tickets_and_download_exact_xlsx_template(string $role): void
    {
        $this->authenticate($role);
        $this->getJson('/api/admin/tickets')->assertOk();
        $response = $this->getJson('/api/admin/tickets/template')->assertOk()->assertDownload('tickets_template.xlsx')
            ->assertHeader('Content-Type', 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet');
        $path = $response->baseResponse->getFile()->getPathname();
        $this->temporaryFiles[] = $path;
        $book = IOFactory::createReader('Xlsx')->load($path);
        $this->assertSame([Api01::HEADINGS], $book->getActiveSheet()->toArray());
        $book->disconnectWorksheets();
    }

    #[DataProvider('staff')]
    public function test_staff_can_import_and_retrieve_a_real_xlsx_ticket(string $role): void
    {
        $this->authenticate($role);
        $conference = Api01::conference();
        $this->upload($conference->id, [['CAS-0001', 'Sample Attendee', ' ATTENDEE@Example.Test ', 'UAT']])
            ->assertOk()->assertExactJson(['success' => true, 'message' => 'Tickets imported successfully.']);
        $this->assertDatabaseHas('tickets', [
            'conference_id' => $conference->id, 'ticket_reference' => 'CAS-0001',
            'ticket_holder_name' => 'Sample Attendee', 'ticket_holder_email' => 'attendee@example.test',
            'status' => 'unused',
        ]);
        $this->getJson('/api/admin/tickets?conference_id='.$conference->id.'&status=unused&search=CAS-0001')
            ->assertOk()->assertJsonCount(1, 'data')->assertJsonPath('data.0.ticket_reference', 'CAS-0001');
    }

    public static function invalidRequests(): array
    {
        return [['missing-file', 'file'], ['missing-conference', 'conference_id'],
            ['unknown-conference', 'conference_id'], ['unsupported', 'file']];
    }

    #[DataProvider('invalidRequests')]
    public function test_invalid_request_returns_validation_error(string $scenario, string $field): void
    {
        $this->authenticate();
        $conference = Api01::conference();
        $payload = match ($scenario) {
            'missing-file' => ['conference_id' => $conference->id],
            'missing-conference' => ['file' => $this->xlsx([['CAS-1']])],
            'unknown-conference' => ['conference_id' => $conference->id + 100, 'file' => $this->xlsx([['CAS-1']])],
            'unsupported' => ['conference_id' => $conference->id, 'file' => UploadedFile::fake()->create('image.pdf', 2, 'application/pdf')],
        };
        $this->post('/api/admin/tickets/import', $payload, ['Accept' => 'application/json'])
            ->assertUnprocessable()->assertJsonValidationErrors($field);
        $this->assertDatabaseCount('tickets', 0);
    }

    public static function invalidRows(): array
    {
        return [
            'blank email' => [['CAS-1', 'Attendee', '', 'UAT'], 'ticket_holder_email'],
            'invalid email' => [['CAS-1', 'Attendee', 'invalid-address', 'UAT'], 'ticket_holder_email'],
            'missing reference' => [['', 'Attendee', 'fixture@example.test'], 'ticket_reference'],
            'overlong reference' => [[str_repeat('A', 256), 'Attendee', 'fixture@example.test'], 'ticket_reference'],
            'overlong name' => [['CAS-1', str_repeat('A', 256), 'fixture@example.test'], 'ticket_holder_name'],
            'overlong source' => [['CAS-1', 'Attendee', 'fixture@example.test', str_repeat('A', 256)], 'ticket_source'],
        ];
    }

    #[DataProvider('invalidRows')]
    public function test_import_rejects_invalid_rows(array $row, string $field): void
    {
        $this->authenticate();
        $this->upload(Api01::conference()->id, [$row])->assertUnprocessable()
            ->assertJsonValidationErrors('rows.2.'.$field);
        $this->assertDatabaseCount('tickets', 0);
    }

    public function test_import_rejects_unrecognized_headings(): void
    {
        $this->authenticate();
        $this->upload(Api01::conference()->id, [['CAS-1', 'Example']], ['wrong_header', 'name'])
            ->assertUnprocessable()->assertJsonValidationErrors('headings');
        $this->assertDatabaseCount('tickets', 0);
    }

    public function test_import_rejects_duplicate_recognized_headings(): void
    {
        $this->authenticate();
        $this->upload(Api01::conference()->id, [['CAS-1', 'CAS-2', 'attendee@example.test']],
            ['ticket_reference', 'ticket_reference', 'ticket_holder_email'])
            ->assertUnprocessable()->assertJsonValidationErrors('headings');
        $this->assertDatabaseCount('tickets', 0);
    }

    public function test_import_rejects_an_empty_workbook_and_a_header_only_workbook(): void
    {
        $this->authenticate();
        $id = Api01::conference()->id;
        $this->upload($id, [], [])->assertUnprocessable()->assertJsonValidationErrors('file');
        $this->upload($id, [[], ['', '', '', '']])->assertUnprocessable()->assertJsonValidationErrors('file');
        $this->assertDatabaseCount('tickets', 0);
    }

    public function test_import_accepts_optional_headings_and_ignores_empty_trailing_rows(): void
    {
        $this->authenticate();
        $this->upload(Api01::conference()->id, [['CAS-001', 'fixture@example.test'], ['', ''], [' ', ' ']],
            ['Ticket Reference', 'Ticket Holder Email'])->assertOk();
        $this->assertDatabaseCount('tickets', 1);
        $this->assertDatabaseHas('tickets', ['ticket_reference' => 'CAS-001', 'ticket_holder_name' => '', 'ticket_source' => null]);
    }

    public function test_import_rejects_a_repeated_reference_within_the_workbook(): void
    {
        $this->authenticate();
        $this->upload(Api01::conference()->id, [
            ['CAS-1', 'Original', 'fixture@example.test'],
            [],
            [' CAS-1 ', 'Original', 'fixture@example.test'],
        ])->assertUnprocessable()->assertJsonValidationErrors('rows.4.ticket_reference');
        $this->assertDatabaseCount('tickets', 0);
    }

    public function test_identical_retry_preserves_existing_used_ticket(): void
    {
        $admin = Api01::user('Admin');
        $this->withToken($admin->createToken('fixture')->plainTextToken);
        $id = Api01::conference()->id;
        $this->upload($id, [['CAS-1', 'Original', 'fixture@example.test', 'UAT']])->assertOk();
        $usedAt = now()->startOfSecond();
        \App\Models\Ticket::where('ticket_reference', 'CAS-1')->update([
            'status' => 'used', 'used_at' => $usedAt, 'used_by_user_id' => $admin->id,
        ]);
        $this->upload($id, [['CAS-1', 'Original', ' FIXTURE@Example.Test ', 'UAT']])
            ->assertOk()->assertExactJson(['success' => true, 'message' => 'Tickets imported successfully.']);
        $this->assertDatabaseCount('tickets', 1);
        $this->assertDatabaseHas('tickets', ['ticket_reference' => 'CAS-1', 'status' => 'used',
            'used_at' => $usedAt, 'used_by_user_id' => $admin->id]);
    }

    public function test_import_rejects_conflicting_same_conference_details(): void
    {
        $this->authenticate();
        $id = Api01::conference()->id;
        $this->upload($id, [['CAS-1', 'Original', 'fixture@example.test']])->assertOk();
        $this->upload($id, [['CAS-1', 'Changed', 'other@example.test']])->assertUnprocessable()
            ->assertJsonValidationErrors('rows.2.ticket_reference');
        $this->assertDatabaseCount('tickets', 1);
        $this->assertDatabaseHas('tickets', ['ticket_reference' => 'CAS-1', 'ticket_holder_name' => 'Original']);
    }

    public function test_cross_conference_conflict_rejects_entire_file(): void
    {
        $this->authenticate();
        $first = Api01::conference();
        $second = Api01::conference('api01-second');
        $this->upload($first->id, [['CAS-1', 'Original', 'fixture@example.test']])->assertOk();
        $this->upload($second->id, [
            ['CAS-2', 'Valid before conflict', 'other@example.test'],
            ['CAS-1', 'Conflict', 'fixture@example.test'],
        ])->assertUnprocessable()->assertJsonValidationErrors('rows.3.ticket_reference');
        $this->assertDatabaseCount('tickets', 1);
        $this->assertDatabaseHas('tickets', ['ticket_reference' => 'CAS-1', 'conference_id' => $first->id]);
        $this->assertDatabaseMissing('tickets', ['conference_id' => $second->id]);
    }

    public function test_mixed_valid_and_invalid_rows_reject_entire_file(): void
    {
        $this->authenticate();
        $this->upload(Api01::conference()->id, [
            ['CAS-1', 'Valid', 'fixture@example.test'],
            ['', 'No Reference', 'other@example.test'],
            ['CAS-2', 'Blank Email', ''],
        ])->assertUnprocessable()->assertJsonValidationErrors(['rows.3.ticket_reference', 'rows.4.ticket_holder_email']);
        $this->assertDatabaseCount('tickets', 0);
    }

    public function test_insert_time_conflict_rolls_back_an_earlier_write(): void
    {
        $this->authenticate();
        $conference = Api01::conference();
        \App\Models\Ticket::creating(function ($ticket) use ($conference) {
            if ($ticket->ticket_reference === 'CAS-LATE') {
                \Illuminate\Support\Facades\DB::table('tickets')->insert([
                    'ticket_reference' => 'CAS-LATE', 'conference_id' => $conference->id,
                    'ticket_holder_name' => 'Competing row', 'ticket_holder_email' => 'other@example.test',
                ]);
            }
        });

        $this->upload($conference->id, [
            ['CAS-FIRST', 'First row', 'fixture@example.test'],
            ['CAS-LATE', 'Conflicting row', 'fixture@example.test'],
        ])->assertUnprocessable()->assertJsonValidationErrors('rows.3.ticket_reference');
        $this->assertDatabaseCount('tickets', 0);
    }

    public static function workbookFormats(): array
    {
        return [['Xlsx'], ['Xls'], ['Csv']];
    }

    #[DataProvider('workbookFormats')]
    public function test_import_preserves_leading_zeroes_in_supported_formats(string $format): void
    {
        $this->authenticate();
        $workbook = new \PhpOffice\PhpSpreadsheet\Spreadsheet();
        $sheet = $workbook->getActiveSheet();
        $sheet->fromArray([Api01::HEADINGS, ['000123', 'Attendee', 'fixture@example.test', 'UAT']]);
        if ($format !== 'Csv') {
            $sheet->setCellValue('A3', 456)->setCellValue('C3', 'other@example.test');
            $sheet->getStyle('A3')->getNumberFormat()->setFormatCode('000000');
        } else {
            // Fileinfo recognizes a CSV from repeated, consistent records.
            $sheet->fromArray([
                ['CSV-2', 'Another Attendee', 'second@example.test', 'UAT'],
                ['CSV-3', 'Third Attendee', 'third@example.test', 'UAT'],
                ['1234567890123456', 'Fourth Attendee', 'fourth@example.test', 'UAT'],
            ], null, 'A3');
        }
        $path = tempnam(sys_get_temp_dir(), 'api01-');
        $this->temporaryFiles[] = $path;
        IOFactory::createWriter($workbook, $format)->save($path);
        $workbook->disconnectWorksheets();

        $this->post('/api/admin/tickets/import', [
            'conference_id' => Api01::conference()->id,
            'file' => new UploadedFile($path, 'tickets.'.strtolower($format), null, null, true),
        ], ['Accept' => 'application/json'])->assertOk();
        $this->assertDatabaseHas('tickets', ['ticket_reference' => '000123']);
        if ($format !== 'Csv') {
            $this->assertDatabaseHas('tickets', ['ticket_reference' => '000456']);
        } else {
            $this->assertDatabaseHas('tickets', ['ticket_reference' => '1234567890123456']);
        }
    }

    public static function referenceFormats(): iterable
    {
        $cases = [
            'thousands' => [1234, '#,##0', '1234'],
            'scientific' => [1234567, '0.00E+00', '1234567'],
            'zero mask' => [123, '000000', '000123'],
            'padded text' => ['000123', 'General', '000123'],
            'alphanumeric text' => ['EVT-12345', 'General', 'EVT-12345'],
            'ordinary numeric' => [1234567, 'General', '1234567'],
            'currency' => [1234, '$#,##0.00', '1234'],
            'long text' => ['1234567890123456789', 'General', '1234567890123456789'],
        ];

        foreach (['Xlsx', 'Xls'] as $format) {
            foreach ($cases as $name => $case) {
                yield "{$format} {$name}" => [$format, ...$case];
            }
        }
    }

    #[DataProvider('referenceFormats')]
    public function test_reference_is_imported_retried_and_registered_exactly(
        string $format, int|string $input, string $mask, string $expected
    ): void {
        $this->authenticate();
        Api01::user('User');
        $conference = Api01::conference();
        $file = $this->formattedWorkbook($format, [[$input, $mask]]);
        $payload = ['conference_id' => $conference->id, 'file' => $file];
        $this->post('/api/admin/tickets/import', $payload, ['Accept' => 'application/json'])->assertOk();
        $this->post('/api/admin/tickets/import', $payload, ['Accept' => 'application/json'])->assertOk();
        $this->assertDatabaseCount('tickets', 1);
        $this->assertDatabaseHas('tickets', ['ticket_reference' => $expected, 'status' => 'unused']);

        $this->postJson('/api/register', [
            'ticket_reference' => $expected, 'name' => 'Fixture Attendee', 'phone' => '1234567890',
            'company_name' => 'Fixture Company', 'designation' => 'Fixture', 'city' => 'Fixture City',
            'state' => 'Fixture State', 'area_of_interest' => 'Fixture Interest',
            'linkedin_url' => 'https://example.test/profile', 'remarks' => 'Fixture',
            'email' => 'attendee@example.test', 'password' => 'FixturePassword1!',
            'password_confirmation' => 'FixturePassword1!',
        ])->assertCreated();
        $this->assertDatabaseHas('registrations', ['ticket_reference' => $expected, 'conference_id' => $conference->id]);
        $this->assertDatabaseHas('tickets', ['ticket_reference' => $expected, 'status' => 'used']);
        $this->post('/api/admin/tickets/import', $payload, ['Accept' => 'application/json'])->assertOk();
        $this->assertDatabaseHas('tickets', ['ticket_reference' => $expected, 'status' => 'used']);
        $this->assertDatabaseCount('tickets', 1);
    }

    public static function excelFormats(): array
    {
        return [['Xlsx'], ['Xls']];
    }

    #[DataProvider('excelFormats')]
    public function test_duplicate_checks_use_the_reference_value_not_the_display_value(string $format): void
    {
        $this->authenticate();
        $conference = Api01::conference();
        $file = $this->formattedWorkbook($format, [[1234, '#,##0'], ['1234', 'General']]);
        $this->post('/api/admin/tickets/import', ['conference_id' => $conference->id, 'file' => $file],
            ['Accept' => 'application/json'])->assertUnprocessable()->assertJsonValidationErrors('rows.3.ticket_reference');
        $this->assertDatabaseCount('tickets', 0);

        $file = $this->formattedWorkbook($format, [[123, '000000'], ['000123', 'General']]);
        $this->post('/api/admin/tickets/import', ['conference_id' => $conference->id, 'file' => $file],
            ['Accept' => 'application/json'])->assertUnprocessable()->assertJsonValidationErrors('rows.3.ticket_reference');
        $this->assertDatabaseCount('tickets', 0);
    }

    #[DataProvider('excelFormats')]
    public function test_long_excel_number_is_rejected_instead_of_reconstructing_digits(string $format): void
    {
        $this->authenticate();
        $conference = Api01::conference();
        $file = $this->formattedWorkbook($format, [['VALID-1', 'General'], [1234567890123456, '0']]);
        $this->post('/api/admin/tickets/import', ['conference_id' => $conference->id, 'file' => $file],
            ['Accept' => 'application/json'])->assertUnprocessable()->assertJsonValidationErrors('rows.3.ticket_reference');
        $this->assertDatabaseCount('tickets', 0);
    }

    private function formattedWorkbook(string $format, array $references): UploadedFile
    {
        $workbook = new \PhpOffice\PhpSpreadsheet\Spreadsheet();
        $sheet = $workbook->getActiveSheet();
        $sheet->fromArray([Api01::HEADINGS]);
        foreach ($references as $index => [$reference, $mask]) {
            $row = $index + 2;
            $sheet->fromArray([['Fixture Attendee', 'attendee@example.test', 'UAT']], null, 'B'.$row);
            $sheet->setCellValueExplicit('A'.$row, $reference, is_string($reference)
                ? \PhpOffice\PhpSpreadsheet\Cell\DataType::TYPE_STRING
                : \PhpOffice\PhpSpreadsheet\Cell\DataType::TYPE_NUMERIC);
            $sheet->getStyle('A'.$row)->getNumberFormat()->setFormatCode($mask);
        }
        $path = tempnam(sys_get_temp_dir(), 'api01-');
        $this->temporaryFiles[] = $path;
        IOFactory::createWriter($workbook, $format)->save($path);
        $workbook->disconnectWorksheets();

        return new UploadedFile($path, 'tickets.'.strtolower($format), null, null, true);
    }

    private function authenticate(string $role = 'Admin'): void
    {
        $this->withToken(Api01::user($role)->createToken('fixture')->plainTextToken);
    }

    private function login(string $email, string $password = Api01::PASSWORD)
    {
        return $this->postJson('/api/login', ['email' => $email, 'password' => $password]);
    }

    private function upload(int $conference, array $rows, array $headings = Api01::HEADINGS)
    {
        return $this->post('/api/admin/tickets/import', ['conference_id' => $conference, 'file' => $this->xlsx($rows, $headings)],
            ['Accept' => 'application/json']);
    }

    private function xlsx(array $rows, array $headings = Api01::HEADINGS): UploadedFile
    {
        $path = tempnam(sys_get_temp_dir(), 'api01-');
        $this->temporaryFiles[] = $path;
        Api01::xlsx($path, $rows, $headings);

        return new UploadedFile($path, 'tickets.xlsx', 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet', null, true);
    }
}
