<?php

namespace App\Http\Requests;

use App\Services\Tasks\TaskRepositories;
use App\Services\Tasks\TicketBacklog;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class PickUpTicketRequest extends FormRequest
{
    /** @return array<string, list<mixed>> */
    public function rules(): array
    {
        return [
            'ticket' => ['required', 'string', 'max:500'],
            'source' => ['required', Rule::in(array_keys(TicketBacklog::SOURCES))],
            'repository_id' => ['nullable', 'integer'],
            'also' => ['sometimes', 'array', 'max:'.(TaskRepositories::LIMIT - 1)],
            'also.*' => ['integer'],
            'workflow_id' => ['sometimes', 'nullable', 'integer'],
            'overnight' => ['sometimes', 'boolean'],
        ];
    }

    /** @return array<string, string> */
    public function messages(): array
    {
        return ['also.max' => 'A task can work on up to '.TaskRepositories::LIMIT.' repositories.'];
    }
}
