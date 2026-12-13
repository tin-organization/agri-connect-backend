<?php

namespace App\Http\Requests\Messaging;

use App\Http\Requests\ApiFormRequest;

/** PATCH /conversations/{id}/state (BE-3.5.10): any of pinned, muted, archived. */
class UpdateConversationStateRequest extends ApiFormRequest
{
    public function rules(): array
    {
        return [
            'pinned' => ['required_without_all:muted,archived', 'boolean'],
            'muted' => ['required_without_all:pinned,archived', 'boolean'],
            'archived' => ['required_without_all:pinned,muted', 'boolean'],
        ];
    }
}
