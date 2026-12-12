<?php

namespace Tests;

use App\Models\User;
use Illuminate\Foundation\Testing\TestCase as BaseTestCase;
use PHPOpenSourceSaver\JWTAuth\Facades\JWTAuth;

abstract class TestCase extends BaseTestCase
{
    use CreatesApplication;

    /** Send the next requests with a JWT for $user, the way the frontend does. */
    protected function actingAsJwt(User $user): static
    {
        auth()->forgetGuards();

        return $this->withHeaders([
            'Authorization' => 'Bearer '.JWTAuth::fromUser($user),
            'Accept' => 'application/json',
        ]);
    }
}
