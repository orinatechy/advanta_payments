<?php

namespace App\Http\Controllers;

use Illuminate\Http\RedirectResponse;
use Illuminate\Session\SessionManager;

abstract class Controller
{
    protected function redirectToRelativeRoute(string $routeName): RedirectResponse
    {
        $response = new RedirectResponse(route($routeName, [], false));
        $response->setSession(app(SessionManager::class)->driver());

        return $response;
    }
}
