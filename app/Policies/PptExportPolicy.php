<?php

namespace App\Policies;

use App\Models\PptExport;
use App\Models\User;

class PptExportPolicy
{
    public function download(User $user, PptExport $pptExport): bool
    {
        if ($user->isAdmin()) {
            return true;
        }

        return $user->isDoctor()
            && $user->doctor !== null
            && (int) $pptExport->soapRecord?->doctor_id === (int) $user->doctor->id;
    }

    public function delete(User $user, PptExport $pptExport): bool
    {
        if ($user->isAdmin()) {
            return true;
        }

        return $user->isDoctor()
            && $user->doctor !== null
            && (int) $pptExport->soapRecord?->doctor_id === (int) $user->doctor->id;
    }
}
