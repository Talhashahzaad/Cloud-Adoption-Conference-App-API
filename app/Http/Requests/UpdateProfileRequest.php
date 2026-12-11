<?php

namespace App\Http\Requests;

use Closure;
use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Http\UploadedFile;

class UpdateProfileRequest extends FormRequest
{
    /**
     * Determine if the user is authorized to make this request.
     */
    public function authorize(): bool
    {
        return true;
    }

    /**
     * Get the validation rules that apply to the request.
     *
     * @return array<string, ValidationRule|array<mixed>|string>
     */
    public function rules(): array
    {
        return [

            'name' => [
                'required',
                'string',
                'max:255',
            ],

            'phone' => [
                'required',
                'string',
                'max:20',
            ],

            'company_name' => [
                'required',
                'string',
                'max:255',
            ],

            'designation' => [
                'required',
                'string',
                'max:255',
            ],

            'city' => [
                'required',
                'string',
                'max:255',
            ],

            'state' => [
                'required',
                'string',
                'max:255',
            ],

            'area_of_interest' => [
                'nullable',
                'string',
                'max:255',
            ],

            'linkedin_url' => [
                'nullable',
                'url',
                'max:255',
            ],

            'remarks' => [
                'nullable',
                'string',
            ],

            'photo' => [
                'bail',
                'sometimes',
                'nullable',
                'file',
                'max:2048',
                'image',
                'mimes:jpg,jpeg,png,webp',
                'dimensions:max_width=4096,max_height=4096',
                function (string $attribute, UploadedFile $file, Closure $fail): void {
                    $contents = $file->get();
                    $warning = false;
                    set_error_handler(static function () use (&$warning): bool {
                        $warning = true;

                        return true;
                    }, E_WARNING);

                    try {
                        // Headers may still report valid dimensions for truncated images.
                        $image = imagecreatefromstring($contents);
                    } finally {
                        restore_error_handler();
                    }

                    if ($image === false || $warning) {
                        $fail('The photo must be a readable JPEG, PNG, or WebP image.');
                    }
                },
            ],

        ];
    }
}
