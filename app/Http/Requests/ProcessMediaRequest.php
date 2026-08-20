<?php

namespace App\Http\Requests;

use Illuminate\Foundation\Http\FormRequest;

class ProcessMediaRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    public function rules(): array
    {
        return [
            'url' => ['required', 'string', 'url', 'max:2048'],
            'async' => ['nullable', 'boolean'],
        ];
    }

    public function messages(): array
    {
        return [
            'url.required' => 'Please paste a valid video URL from YouTube, TikTok, or Facebook.',
            'url.url' => 'The input must be a valid HTTP or HTTPS video URL.',
            'url.max' => 'The URL provided exceeds the allowed character limit.',
        ];
    }
}
