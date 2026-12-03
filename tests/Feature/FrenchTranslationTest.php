<?php

use App\Models\User;
use App\Modules\Administration\Database\Seeders\RolesAndPermissionsSeeder;
use App\Modules\Administration\Enums\Role;
use Illuminate\Support\Arr;
use Livewire\Volt\Volt;

beforeEach(function () {
    app()->setLocale('fr');
});

it('translates every standard validation message into French', function () {
    $english = require base_path('vendor/laravel/framework/src/Illuminate/Translation/lang/en/validation.php');
    $french = require lang_path('fr/validation.php');

    $keys = fn (array $lines) => array_keys(Arr::dot(Arr::except($lines, ['custom', 'attributes'])));

    expect(array_diff($keys($english), $keys($french)))->toBe([]);
});

it('shows validation errors in French with readable field names', function () {
    $this->seed(RolesAndPermissionsSeeder::class);
    $admin = User::factory()->create();
    $admin->assignRole(Role::Administrateur->value);

    $this->actingAs($admin)->put(route('administration.company.update'), ['default_currency' => 'EUR'])
        ->assertSessionHasErrors([
            'name' => 'Le champ nom est obligatoire.',
            'default_currency' => 'La valeur choisie pour devise par défaut n’est pas valide.',
        ]);
});

it('shows the failed sign-in message in French', function () {
    $user = User::factory()->create();

    Volt::test('pages.auth.login')
        ->set('form.email', $user->email)
        ->set('form.password', 'mauvais-mot-de-passe')
        ->call('login')
        ->assertHasErrors(['form.email' => 'Ces identifiants ne correspondent à aucun compte.']);

    Volt::test('pages.auth.login')
        ->set('form.email', 'pas-une-adresse')
        ->set('form.password', 'x')
        ->call('login')
        ->assertHasErrors(['form.email' => 'Le champ adresse e-mail doit être une adresse e-mail valide.']);
});
