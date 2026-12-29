<?php

namespace App\Policies;

use App\Models\InvoiceStatement;
use App\Models\User;

/** Relevés de factures : mêmes droits que les factures. */
class InvoiceStatementPolicy
{
    public function viewAny(User $user): bool
    {
        return $user->can('invoices.view') && ! $user->isTechnician();
    }

    public function view(User $user, InvoiceStatement $statement): bool
    {
        return $this->viewAny($user);
    }

    public function create(User $user): bool
    {
        return $user->can('invoices.create');
    }

    /** Modifier, envoyer, enregistrer un règlement, joindre un document. */
    public function update(User $user, InvoiceStatement $statement): bool
    {
        return $user->can('invoices.update');
    }

    /** Le relevé seul : ses factures ne changent pas. */
    public function delete(User $user, InvoiceStatement $statement): bool
    {
        return $user->can('invoices.delete');
    }
}
