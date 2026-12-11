<?php

namespace App\Services;

use App\Models\Registration;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\Storage;
use RuntimeException;

final class ProfilePhoto
{
    public const TYPES = ['image/jpeg', 'image/png', 'image/webp'];

    public function exists(int $userId): bool
    {
        return Storage::disk('local')->exists($this->key($userId));
    }

    public function read(int $userId): ?string
    {
        $disk = Storage::disk('local');
        if (! $disk->exists($this->key($userId))) {
            return null;
        }

        return $disk->get($this->key($userId)) ?? throw new RuntimeException('Unable to read profile photo.');
    }

    public function attendeeUrl(Registration $registration): ?string
    {
        $userId = $registration->user?->id;

        return $userId !== null && $this->exists($userId)
            ? route('attendee.photo', ['registration' => $registration->id])
            : null;
    }

    public function response(?string $contents): Response
    {
        abort_if($contents === null, 404);

        $mime = @getimagesizefromstring($contents)['mime'] ?? null;
        abort_unless(in_array($mime, self::TYPES, true), 404);

        return response($contents, 200, [
            'Content-Type' => $mime,
            'Cache-Control' => 'private, no-store',
            'X-Content-Type-Options' => 'nosniff',
        ]);
    }

    public function replace(int $userId, string $contents): void
    {
        $disk = Storage::disk('local');
        $path = $disk->path($this->key($userId));
        $directory = dirname($path);
        if (! is_dir($directory) && ! $disk->makeDirectory('profile-photos')) {
            throw new RuntimeException('Unable to prepare profile photo storage.');
        }

        // Write alongside the destination so a single rename replaces the previous photo.
        $temporary = tempnam($directory, 'photo-');
        if ($temporary === false) {
            throw new RuntimeException('Unable to prepare profile photo.');
        }
        try {
            if (file_put_contents($temporary, $contents) !== strlen($contents) || ! rename($temporary, $path)) {
                throw new RuntimeException('Unable to store profile photo.');
            }
        } finally {
            if (is_file($temporary)) {
                unlink($temporary);
            }
        }
    }

    public function remove(int $userId): void
    {
        if (! Storage::disk('local')->delete($this->key($userId))) {
            throw new RuntimeException('Unable to remove profile photo.');
        }
    }

    private function key(int $userId): string
    {
        return "profile-photos/{$userId}.image";
    }
}
