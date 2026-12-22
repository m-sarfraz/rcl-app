<?php

namespace App\Http\Requests\Api;

use Illuminate\Foundation\Http\FormRequest;

class FinalizeMatchRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    public function rules(): array
    {
        return [
            'man_of_match_player_id' => ['nullable', 'integer', 'exists:players,id'],
            'result_description'     => ['nullable', 'string', 'max:500'],
            'notes'                  => ['nullable', 'string', 'max:2000'],
            'finalized_by'           => ['nullable', 'string', 'max:60'],
            // innings id => 8-hex fingerprint of the phone's journal
            'fingerprints'           => ['sometimes', 'array', 'max:4'],
            'fingerprints.*'         => ['string', 'regex:/^[0-9a-f]{8}$/i'],
        ];
    }
}
