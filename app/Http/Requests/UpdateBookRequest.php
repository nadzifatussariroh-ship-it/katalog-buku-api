<?php

namespace App\Http\Requests;

use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class UpdateBookRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    public function rules(): array
    {
        $book = $this->route('book');
        $bookId = is_object($book) ? $book->id : $book;

        return [
            'external_id' => [
                'sometimes',
                'nullable',
                'string',
                'max:255',
                Rule::unique('books', 'external_id')->ignore($bookId),
            ],
            'title' => ['sometimes', 'required', 'string', 'max:255'],
            'author_name' => ['sometimes', 'nullable', 'string', 'max:255'],
            'first_publish_year' => ['sometimes', 'nullable', 'integer', 'min:1000', 'max:' . (date('Y') + 1)],
            'synced_at' => ['sometimes', 'nullable', 'date'],
        ];
    }
}