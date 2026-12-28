<?php

use Illuminate\Foundation\Application;
use Illuminate\Foundation\Bootstrap\HandleExceptions;
use Illuminate\Foundation\Configuration\Exceptions;
use Illuminate\Foundation\Configuration\Middleware;
use Illuminate\Http\Request;
use Symfony\Component\HttpKernel\Exception\HttpException;

// El proyecto se queda en Laravel 12 porque el hosting tiene PHP 8.2. En un PC
// con PHP 8.5 o superior ese Laravel provoca avisos de PHP que tumban la página.
// Aquí se callan los de «obsoleto» y se cargan las clases de sesión, porque el
// aviso de ellas sale una sola vez, al cargarlas. Con PHP 8.2 a 8.4 no hace nada.
$phpReciente = PHP_VERSION_ID >= 80500;

if ($phpReciente) {
    error_reporting(E_ALL & ~E_DEPRECATED & ~E_USER_DEPRECATED);

    foreach (['Array', 'CacheBased', 'Cookie', 'Database', 'File', 'Null'] as $sesion) {
        @class_exists("Illuminate\\Session\\{$sesion}SessionHandler");
    }
}

$app = Application::configure(basePath: dirname(__DIR__))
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

if ($phpReciente) {
    // Laravel vuelve a activar todos los avisos al arrancar: mientras lo hace no
    // se muestran ni se anotan, y después se descartan solo los de «obsoleto».
    $anota = ini_get('log_errors');
    $app->beforeBootstrapping(HandleExceptions::class, function () {
        ini_set('display_errors', '0');
        ini_set('log_errors', '0');
    });
    $app->afterBootstrapping(HandleExceptions::class, function (Application $app) use ($anota) {
        // PHPUnit lleva su propia cuenta de los avisos.
        if (! $app->runningUnitTests()) {
            $deLaravel = set_error_handler(null);
            set_error_handler(fn (int $nivel, ...$datos) => in_array($nivel, [E_DEPRECATED, E_USER_DEPRECATED], true)
                || $deLaravel($nivel, ...$datos) !== false);
        }

        ini_set('log_errors', $anota);
    });
}

return $app;
