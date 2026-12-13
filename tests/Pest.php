<?php

use App\Models\User;
use Database\Seeders\RolesAndPermissionsSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

pest()->extend(TestCase::class)
    ->use(RefreshDatabase::class)
    ->beforeEach(function () {
        $this->seed(RolesAndPermissionsSeeder::class);
        // Arbre des emplacements gardé en mémoire : repartir de zéro à chaque test
        \App\Support\StorageLocationTree::forget();
        \App\Support\EquipmentProgress::reset();
    })
    ->in('Feature');

/** Crée un utilisateur actif avec le rôle donné. */
function userWithRole(string $role, array $attributes = []): User
{
    $factory = User::factory();

    if ($role === 'technician') {
        $factory = $factory->technician();
    }

    return $factory->create($attributes)->assignRole($role);
}
