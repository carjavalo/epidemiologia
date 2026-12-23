<?php

use Illuminate\Foundation\Application;
use Illuminate\Foundation\Configuration\Exceptions;
use Illuminate\Foundation\Configuration\Middleware;
use Illuminate\Http\Request;
use Symfony\Component\HttpKernel\Exception\HttpException;

return Application::configure(basePath: dirname(__DIR__))
    ->withRouting(
        web: __DIR__.'/../routes/web.php',
        commands: __DIR__.'/../routes/console.php',
        health: '/up',
    )
    ->withMiddleware(function (Middleware $middleware) {
        //
    })
    ->withExceptions(function (Exceptions $exceptions) {
        // Página de ingreso o registro abierta por mucho tiempo: en vez de la
        // pantalla «419 Page Expired», se vuelve al formulario con lo escrito.
        $exceptions->render(function (HttpException $e, Request $request) {
            if ($e->getStatusCode() !== 419 || $request->expectsJson() || ! $request->is('login', 'register')) {
                return null;
            }

            return redirect('/' . $request->path())
                ->withInput($request->only('usuario', 'email', 'perfil'))
                ->with('status', 'La página llevaba mucho tiempo abierta. Escribe tu contraseña y vuelve a intentarlo.');
        });
    })->create();
