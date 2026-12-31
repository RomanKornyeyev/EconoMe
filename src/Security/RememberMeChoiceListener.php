<?php

namespace App\Security;

use Symfony\Component\EventDispatcher\Attribute\AsEventListener;
use Symfony\Component\Security\Http\Event\LoginFailureEvent;

/**
 * Al fallar el login, Symfony redirige al formulario y se pierde si «Recuérdame»
 * iba marcado o no. Lo guardamos en sesión (como hace Symfony con el email) para
 * respetar lo que eligió el usuario en vez de volver a marcarlo.
 */
#[AsEventListener]
final class RememberMeChoiceListener
{
    public const SESSION_KEY = 'login_remember_me';

    public function __invoke(LoginFailureEvent $event): void
    {
        $request = $event->getRequest();

        // El evento también salta con una cookie «Recuérdame» no válida, sin formulario de por medio
        if (!$request->request->has('_username')) {
            return;
        }

        $request->getSession()->set(self::SESSION_KEY, $request->request->has('_remember_me'));
    }
}
