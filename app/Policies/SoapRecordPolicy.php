<?php

namespace App\Policies;

use App\Models\SoapRecord;
use App\Models\User;

class SoapRecordPolicy
{
    public function viewAny(User $user): bool
    {
        return $user->isAdmin() || $user->isDoctor();
    }

    public function view(User $user, SoapRecord $soapRecord): bool
    {
        if ($user->isAdmin()) {
            return true;
        }

        return $this->ownsSoap($user, $soapRecord);
    }

    public function create(User $user): bool
    {
        return $user->isDoctor() && $user->doctor !== null;
    }

    public function update(User $user, SoapRecord $soapRecord): bool
    {
        return $this->ownsSoap($user, $soapRecord);
    }

    public function review(User $user, SoapRecord $soapRecord): bool
    {
        return $this->ownsSoap($user, $soapRecord);
    }

    public function approve(User $user, SoapRecord $soapRecord): bool
    {
        // Hanya dokter pemilik SOAP yang berwenang menyetujui hasil AI
        return $this->ownsSoap($user, $soapRecord);
    }

    public function cancel(User $user, SoapRecord $soapRecord): bool
    {
        return $this->ownsSoap($user, $soapRecord);
    }

    public function exportPpt(User $user, SoapRecord $soapRecord): bool
    {
        if ($user->isAdmin()) {
            return true;
        }

        return $this->ownsSoap($user, $soapRecord);
    }

    public function delete(User $user, SoapRecord $soapRecord): bool
    {
        if ($user->isAdmin()) {
            return true;
        }

        return $this->ownsSoap($user, $soapRecord)
            && in_array($soapRecord->status, [SoapRecord::STATUS_DRAFT, SoapRecord::STATUS_FAILED], true);
    }

    protected function ownsSoap(User $user, SoapRecord $soapRecord): bool
    {
        return $user->isDoctor()
            && $user->doctor !== null
            && (int) $soapRecord->doctor_id === (int) $user->doctor->id;
    }
}
