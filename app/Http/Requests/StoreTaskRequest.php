<?php

namespace App\Http\Requests;

use Illuminate\Foundation\Http\FormRequest;

class StoreTaskRequest extends FormRequest
{
    /** @return array<string, list<string>> */
    public function rules(): array
    {
        return [
            'title' => ['nullable', 'string', 'max:200'],
            'description' => ['required', 'string', 'max:20000'],
            'repository_id' => ['nullable', 'integer'],
            'overnight' => ['sometimes', 'boolean'],
        ];
    }
}
