<?php

use App\Notifications\Contracts\InboxNotification;
use App\Notifications\Contracts\MasksMailHistory;
use App\Notifications\PasswordRecoveryCodeNotification;
use App\Notifications\UserInvitationNotification;
use Illuminate\Contracts\Queue\ShouldBeEncrypted;
use Illuminate\Notifications\Notification;
use Illuminate\Support\Str;

// Spec 024 (revisión de seguridad M2; FR-003, SC-002): toda notificación de
// correo declara su categoría. Las de negocio implementan `InboxNotification`;
// las de cuenta y seguridad, `MasksMailHistory` (sus secretos). Una clase
// nueva que no haga ninguna de las dos rompe este test en vez de guardar sin
// enmascarar.

/** @return list<class-string<Notification>> */
function mh24ConcreteNotifications(): array
{
    return collect(glob(app_path('Notifications/*.php')))
        ->map(fn (string $path) => 'App\\Notifications\\'.Str::beforeLast(basename($path), '.php'))
        ->filter(fn (string $class) => class_exists($class) && is_subclass_of($class, Notification::class) && ! (new ReflectionClass($class))->isAbstract())
        ->values()
        ->all();
}

test('spec 024 M2: toda notificación concreta implementa InboxNotification o MasksMailHistory', function () {
    $classes = mh24ConcreteNotifications();
    $undeclared = array_values(array_filter($classes, fn (string $class) => ! is_subclass_of($class, InboxNotification::class) && ! is_subclass_of($class, MasksMailHistory::class)));

    expect($classes)->toHaveCount(27)
        ->and($undeclared)->toBe([]);
});

test('spec 024 (usuario): los correos de cuenta con secretos viajan cifrados en la cola', function (string $class) {
    expect(is_subclass_of($class, ShouldBeEncrypted::class))->toBeTrue();
})->with([PasswordRecoveryCodeNotification::class, UserInvitationNotification::class]);
