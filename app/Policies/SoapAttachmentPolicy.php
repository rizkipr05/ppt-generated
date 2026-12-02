<?php

namespace App\Policies;

use App\Models\SoapAttachment;
use App\Models\User;

class SoapAttachmentPolicy
{
    public function view(User $user, SoapAttachment $attachment): bool
    {
        if ($user->isAdmin()) {
            return true;
        }

        return $user->isDoctor()
            && $user->doctor !== null
            && (int) $attachment->soapRecord?->doctor_id === (int) $user->doctor->id;
    }
}
