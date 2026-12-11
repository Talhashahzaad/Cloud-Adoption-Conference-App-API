<?php

namespace Tests\Support;

use App\Models\Conference;
use App\Models\Role;
use App\Models\User;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Queue;
use PhpOffice\PhpSpreadsheet\Spreadsheet;
use PhpOffice\PhpSpreadsheet\Writer\Xlsx;
use RuntimeException;

final class Api01
{
    public const HEADINGS = ['ticket_reference', 'ticket_holder_name', 'ticket_holder_email', 'ticket_source'];
    public const PASSWORD = 'Synthetic-Api01-Only!';

    public static function guard(string $database): void
    {
        if (! app()->environment('testing') || app()->configurationIsCached()
            || config('database.default') !== 'sqlite'
            || config('database.connections.sqlite.database') !== $database
            || config('database.connections.sqlite.url')
            || config('mail.default') !== 'array' || config('mail.mailers.array.transport') !== 'array'
            || config('cache.default') !== 'array' || config('session.driver') !== 'array'
            || config('queue.default') !== 'sync'
            || ! getenv('LARAVEL_STORAGE_PATH')
            || storage_path() !== getenv('LARAVEL_STORAGE_PATH')
            || config('excel.temporary_files.local_path') !== storage_path('framework/cache/laravel-excel')) {
            throw new RuntimeException('API-01 isolation guard failed.');
        }

        Notification::fake();
        Queue::fake();
        Http::preventStrayRequests();
    }

    public static function migrate(): void
    {
        if (Artisan::call('migrate', ['--force' => true]) !== 0) {
            throw new RuntimeException('Isolated API-01 migration failed.');
        }
    }

    public static function user(string $role, array $overrides = []): User
    {
        $roleModel = Role::firstOrCreate(['name' => $role], ['status' => 'active']);

        return User::create(array_replace([
            'role_id' => $roleModel->id,
            'name' => 'Synthetic '.$role,
            'email' => str_replace(' ', '-', strtolower($role)).'@example.test',
            'password' => self::PASSWORD,
            'phone' => '1234567890',
            'company_name' => 'Fixture Company',
            'designation' => 'Fixture',
            'city' => 'Fixture City',
            'state' => 'Fixture State',
            'area_of_interest' => 'Fixture Interest',
            'linkedin_url' => '',
            'remarks' => '',
            'status' => 'approved',
            'email_verified_at' => now(),
        ], $overrides));
    }

    public static function conference(string $slug = 'api01-fixture'): Conference
    {
        return Conference::create([
            'title' => $slug, 'slug' => $slug, 'conference_date' => today()->addDay(),
            'venue_name' => 'Fixture Venue', 'venue_address' => 'Fixture Address',
            'venue_city' => 'Fixture City', 'venue_state' => 'Fixture State',
            'active_start_date' => today()->subDay(), 'active_end_date' => today()->addWeek(),
            'google_map_url' => 'https://example.test/map', 'status' => 'active',
        ]);
    }

    public static function xlsx(string $path, array $rows, array $headings = self::HEADINGS): void
    {
        $xlsx = new Spreadsheet();
        $xlsx->getActiveSheet()->fromArray([$headings, ...$rows], null, 'A1', true);
        try {
            (new Xlsx($xlsx))->save($path);
        } finally {
            $xlsx->disconnectWorksheets();
        }
    }
}
