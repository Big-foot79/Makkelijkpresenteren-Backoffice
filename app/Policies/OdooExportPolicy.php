<?php

namespace App\Policies;

use App\Models\OdooExport;
use App\Models\User;

/** Proposals for Odoo: admins check and write them; agents only read. */
class OdooExportPolicy
{
    public function viewAny(User $user): bool
    {
        return true;
    }

    public function view(User $user, OdooExport $export): bool
    {
        return true;
    }

    public function create(User $user): bool
    {
        return false; // only through "Naar Odoo"
    }

    public function update(User $user, OdooExport $export): bool
    {
        return $user->isAdmin() && $export->status !== 'done';
    }

    public function delete(User $user, OdooExport $export): bool
    {
        return $user->isAdmin() && $export->status !== 'done';
    }

    public function deleteAny(User $user): bool
    {
        return $user->isAdmin();
    }
}
