<?php

namespace App\Http\Controllers\Auth;

use App\Http\Controllers\Controller;
use App\Models\User;
use Illuminate\Auth\Events\Registered;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\Rule;
use Illuminate\View\View;

class RegisteredUserController extends Controller
{
    public const MINIMO_CLAVE = 6;

    /**
     * Display the registration view.
     */
    public function create(): View
    {
        return view('welcome');
    }

    /**
     * Handle an incoming registration request.
     *
     * @throws \Illuminate\Validation\ValidationException
     */
    public function store(Request $request): RedirectResponse
    {
        // Los errores van a un "bag" propio ('registro') para que la pantalla
        // mantenga activa la pestaña de registro y no la de inicio de sesión.
        // El cargo se pide aquí porque de él dependen los campos que ve cada
        // quien en Registros; no da permisos.
        Validator::make($request->all(), [
            'usuario'  => ['required', 'string', 'max:100', 'unique:'.User::class],
            'email'    => ['required', 'string', 'email', 'max:255', 'unique:'.User::class],
            'perfil'   => ['required', Rule::in([...array_keys(User::PERFILES), 'otro'])],
            'password' => ['required', 'string', 'min:' . self::MINIMO_CLAVE, 'confirmed'],
        ], User::MENSAJES)->validateWithBag('registro');

        $user = User::create([
            'usuario'  => $request->usuario,
            'name'     => $request->usuario, // se mantiene para compatibilidad (avatar/nombre AdminLTE)
            'email'    => $request->email,   // el correo es ahora la llave de acceso
            'password' => Hash::make($request->password),
            'rol'      => User::ROL_BASICO,   // todo registro nuevo entra como usuario básico
            'perfil'   => $request->perfil === 'otro' ? null : $request->perfil,
        ]);

        event(new Registered($user));

        Auth::login($user);

        return redirect(route('aplicativos.index', absolute: false));
    }
}
