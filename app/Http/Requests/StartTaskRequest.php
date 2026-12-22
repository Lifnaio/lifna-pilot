<?php

namespace App\Http\Requests;

use App\Services\Tasks\TaskRepositories;
use Illuminate\Foundation\Http\FormRequest;

class StartTaskRequest extends FormRequest
{
    /** @return array<string, list<string>> */
    public function rules(): array
    {
        return [
            'title' => ['nullable', 'string', 'max:200'],
            'description' => ['required', 'string', 'max:20000'],
            'repository_id' => ['required', 'integer'],
            'also' => ['sometimes', 'array', 'max:'.(TaskRepositories::LIMIT - 1)],
            'also.*' => ['integer'],
            'overnight' => ['sometimes', 'boolean'],
            'workflow_id' => ['sometimes', 'nullable', 'integer'],
        ];
    }

    /** @return array<string, string> */
    public function messages(): array
    {
        return [
            'description.required' => 'Say what you want to achieve.',
            'description.max' => 'Keep the description under :max characters. Attach longer text in the conversation.',
            'repository_id.required' => 'Choose at least one repository.',
            'also.max' => 'A task can work on up to '.TaskRepositories::LIMIT.' repositories.',
        ];
    }
}
