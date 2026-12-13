<?php

namespace App\Http\Requests\Messaging;

use App\Http\Requests\ApiFormRequest;
use App\Rules\Base64String;

/**
 * POST /messaging/keys (BE-3.3.1): turn on chat. Everything is made in the browser:
 * the public key, the private key encrypted with the PIN, the KDF salt and parameters,
 * and `pin_check` (plan §3.11). The PIN itself is never sent.
 */
class SetupKeysRequest extends ApiFormRequest
{
    public function rules(): array
    {
        $kdf = config('messaging.kdf');

        return [
            'public_key' => ['required', 'string', 'max:2000', new Base64String],
            'encrypted_private_key' => ['required', 'string', 'max:10000', new Base64String],
            'kdf_salt' => ['required', 'string', 'min:16', 'max:255', new Base64String],
            'kdf_params' => ['required', 'array:algorithm,hash,iterations'],
            'kdf_params.algorithm' => ['required', 'in:'.$kdf['algorithm']],
            'kdf_params.hash' => ['required', 'in:'.$kdf['hash']],
            'kdf_params.iterations' => ['required', 'integer', 'min:'.$kdf['min_iterations'], 'max:'.$kdf['max_iterations']],
            'pin_check' => ['required', 'string', 'min:16', 'max:255', new Base64String],
        ];
    }
}
