<?php

namespace App\Listeners;

use App\Models\User;
use Illuminate\Support\Facades\Log;
use Laravel\Passport\Events\AccessTokenCreated;
use Laravel\Passport\Passport;

/** Only the owner may authorize OAuth clients: any other user's new access token is revoked at once. */
class RevokeNonOwnerToken
{
    public function handle(AccessTokenCreated $event): void
    {
        if ((int) $event->userId === User::OWNER_ID) {
            return;
        }
        Passport::token()->where('id', $event->tokenId)->update(['revoked' => true]);
        Log::warning('OAuth token revoked, not the owner: ' . json_encode(['user_id' => $event->userId, 'client_id' => $event->clientId]));
    }
}
