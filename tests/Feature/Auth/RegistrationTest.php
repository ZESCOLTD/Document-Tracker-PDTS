<?php

use App\Actions\Fortify\CreateNewUser;
use App\Models\User;
use Laravel\Fortify\Features;
use Spatie\Permission\Models\Permission;

beforeEach(function () {
    $this->skipUnlessFortifyFeature(Features::registration());
});

test('registration screen can be rendered', function () {
    $response = $this->get(route('register'));

    $response->assertOk();
});

test('verified employees register as super administrators', function () {
    $this->partialMock(CreateNewUser::class, function ($mock) {
        $mock->shouldReceive('verifyZesco')->once()->andReturn([
            'name' => 'John Doe',
            'staff_email' => 'test@example.com',
        ]);
    });
    Permission::firstOrCreate(['name' => 'users.manage', 'guard_name' => 'web']);
    Permission::firstOrCreate(['name' => 'documents.authorise_preparers', 'guard_name' => 'web']);

    $response = $this->post(route('register'), [
        'man_no' => 'TEST17',
        'name' => 'John Doe',
        'email' => 'test@example.com',
        'password' => 'password',
        'password_confirmation' => 'password',
    ]);

    $response->assertSessionHasNoErrors()
        ->assertRedirect(route('login', absolute: false));

    $this->assertAuthenticated();

    $user = User::where('man_no', 'TEST17')->firstOrFail();
    expect($user->hasRole('Super Administrator'))->toBeTrue()
        ->and($user->hasPermissionTo('users.manage'))->toBeTrue()
        ->and($user->hasPermissionTo('documents.authorise_preparers'))->toBeTrue();
});
