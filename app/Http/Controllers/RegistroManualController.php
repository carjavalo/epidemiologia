<?php

namespace App\Http\Controllers;

use App\Models\Actividad;
use App\Models\EpidemiologiaRegistro;
use App\Models\Paciente;
use App\Models\Servicio;
use App\Support\ComplementosServinte;
use App\Support\CruceFechas;
use App\Support\MaestroPacientes;
use App\Support\ReflejoProa;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;

/**
 * Registro manual de un paciente y su caso (una muestra con su
 * microorganismo), para lo que no vino en el archivo de laboratorio.
 *
 * Deja el paciente y la muestra igual que los crea la importación: después
 * se completa en Registros como cualquier otro.
 */
class RegistroManualController extends Controller
{
    /** Tipos de documento que usan los datos del hospital. */
    public const TIPOS_DOCUMENTO = [
        'CC' => 'CC · Cédula de ciudadanía',
        'TI' => 'TI · Tarjeta de identidad',
        'RC' => 'RC · Registro civil',
        'CE' => 'CE · Cédula de extranjería',
        'PT' => 'PT · Permiso por protección temporal',
        'PA' => 'PA · Pasaporte',
        'CN' => 'CN · Certificado de nacido vivo',
        'DE' => 'DE · Documento extranjero',
        'SC' => 'SC · Salvoconducto',
        'MS' => 'MS · Menor sin identificación',
        'AS' => 'AS · Adulto sin identificación',
    ];

    public const SEDES = [
        'HOSPITAL UNIVERSITARIO DEL VALLE',
        'HOSPITAL UNIVERSITARIO DEL VALLE CARTAGO',
    ];

    /**
     * Datos del paciente si ya existe, para prellenar el formulario y que no
     * se escriba dos veces (ni distinto) lo que la base ya sabe.
     */
    public function paciente(Request $request): JsonResponse
    {
        $this->autorizar($request);

        $documento = $this->documento($request->query('documento'));
        $paciente = $documento === '' ? null : MaestroPacientes::porDocumento($documento);

        if (! $paciente) {
            return response()->json(['existe' => false]);
        }

        return response()->json([
            'existe'              => true,
            'nombre'              => $paciente->nombre,
            'tipo_identificacion' => $paciente->tipo_identificacion,
            'fecha_nacimiento'    => $paciente->fecha_nacimiento?->format('Y-m-d'),
            'sexo'                => $paciente->sexo,
            'id_historia'         => $paciente->id_historia,
            'muestras'            => EpidemiologiaRegistro::where('paciente_id', $paciente->id)->count(),
        ]);
    }

    public function store(Request $request): RedirectResponse
    {
        $this->autorizar($request);

        $request->merge(['identificador_unico' => $this->documento($request->input('identificador_unico'))]);

        $d = $request->validateWithBag('manual', [
            'identificador_unico'    => ['required', 'string', 'max:30'],
            'tipo_identificacion'    => ['required', Rule::in(array_keys(self::TIPOS_DOCUMENTO))],
            'nombre'                 => ['required', 'string', 'max:150'],
            'fecha_nacimiento'       => ['nullable', 'date', 'before_or_equal:today'],
            'sexo'                   => ['nullable', Rule::in(['M', 'F'])],
            'id_historia'            => ['nullable', 'string', 'max:30'],
            'sede'                   => ['required', Rule::in(self::SEDES)],
            'ubicacion'              => ['required', 'string', Rule::exists('servicios', 'nombre')],
            'fecha_toma_muestra'     => ['required', 'date', 'before_or_equal:today'],
            'tipo_muestra'           => ['nullable', 'string', 'max:150'],
            'n_reporte'              => ['nullable', 'string', 'max:60'],
            'microorganismo'         => ['required', 'string', 'max:255'],
            'sensibles'              => ['nullable', 'string', 'max:2000'],
            'intermedios'            => ['nullable', 'string', 'max:2000'],
            'resistentes'            => ['nullable', 'string', 'max:2000'],
            'marcadores_resistencia' => ['nullable', 'string', 'max:500'],
        ], [
            'identificador_unico.required' => 'Escribe el documento del paciente.',
            'tipo_identificacion.required' => 'Elige el tipo de documento.',
            'nombre.required'              => 'Escribe el nombre del paciente.',
            'fecha_nacimiento.before_or_equal' => 'La fecha de nacimiento no puede ser futura.',
            'sede.required'                => 'Elige la sede.',
            'ubicacion.required'           => 'Elige el servicio donde se tomó la muestra.',
            'ubicacion.exists'             => 'El servicio debe ser uno del catálogo.',
            'fecha_toma_muestra.required'  => 'Escribe la fecha de toma de la muestra.',
            'fecha_toma_muestra.before_or_equal' => 'La fecha de toma no puede ser futura.',
            'microorganismo.required'      => 'Escribe el microorganismo.',
        ]);

        // Los opcionales que no llegaron quedan en null (validate solo devuelve lo enviado).
        $d = array_merge(array_fill_keys([
            'fecha_nacimiento', 'sexo', 'id_historia', 'tipo_muestra', 'n_reporte',
            'sensibles', 'intermedios', 'resistentes', 'marcadores_resistencia',
        ], null), $d);
        $d = array_map(fn ($v) => is_string($v) ? (trim($v) === '' ? null : trim($v)) : $v, $d);
        $d['nombre'] = mb_strtoupper($d['nombre']);

        // El mismo documento puede estar guardado con puntos o ceros: se usa ese.
        $existente = MaestroPacientes::porDocumento($d['identificador_unico']);
        $d['identificador_unico'] = $existente->identificador_unico ?? $d['identificador_unico'];

        // La misma muestra no se registra dos veces: mismo paciente, mismo
        // microorganismo, misma fecha de toma y mismo número de reporte.
        $repetida = EpidemiologiaRegistro::where(fn ($q) => $q->where('identificador_unico', $d['identificador_unico'])
            // La muestra conserva el documento como vino en su archivo.
            ->when($existente, fn ($w) => $w->orWhere('paciente_id', $existente->id)))
            ->where('microorganismo', $d['microorganismo'])
            ->whereDate('fecha_toma_muestra', $d['fecha_toma_muestra'])
            ->when($d['n_reporte'], fn ($q, $n) => $q->where('n_reporte', $n), fn ($q) => $q->whereNull('n_reporte'))
            ->exists();

        if ($repetida) {
            return back()->withInput()->with('abrir_manual', true)->withErrors([
                'microorganismo' => 'Ese paciente ya tiene registrado ese microorganismo con la misma fecha de toma y el mismo número de reporte.',
            ], 'manual');
        }

        [$paciente, $registro, $nuevo] = DB::transaction(function () use ($d, $existente) {
            // Lo que el maestro ya tenga no se pisa con vacío.
            $paciente = $existente ?? new Paciente(['identificador_unico' => $d['identificador_unico']]);
            $nuevo = ! $paciente->exists;
            foreach (['nombre', 'tipo_identificacion', 'fecha_nacimiento', 'sexo', 'id_historia'] as $campo) {
                if ($d[$campo] !== null || blank($paciente->{$campo})) {
                    $paciente->{$campo} = $d[$campo];
                }
            }
            $paciente->save();

            $registro = new EpidemiologiaRegistro();
            $payload = [
                'paciente_id'            => $paciente->id,
                'identificador_unico'    => $paciente->identificador_unico,
                'tipo_id'                => $paciente->tipo_identificacion,
                'nombre'                 => $paciente->nombre,
                'fecha_nacimiento'       => $paciente->fecha_nacimiento?->format('Y-m-d'),
                'sexo'                   => $paciente->sexo,
                'id_historia'            => $paciente->id_historia,
                'codigo_lis'             => $paciente->codigo_lis,
                'sede'                   => $d['sede'],
                'ubicacion'              => $d['ubicacion'],
                'fecha_toma_muestra'     => $d['fecha_toma_muestra'],
                'tipo_muestra'           => $d['tipo_muestra'],
                'n_reporte'              => $d['n_reporte'],
                'microorganismo'         => $d['microorganismo'],
                'sensibles'              => $d['sensibles'],
                'intermedios'            => $d['intermedios'],
                'resistentes'            => $d['resistentes'],
                'marcadores_resistencia' => $d['marcadores_resistencia'],
            ];
            // Historia, asegurador, procedencia… lo que el maestro ya sabe.
            $payload = ComplementosServinte::heredarDelPaciente($payload, $registro, $paciente);
            $registro->fill($payload)->save();

            // Igual que al importar: si el paciente tiene PROA de esa misma
            // hospitalización, la muestra queda unida a ella.
            MaestroPacientes::vincularDosis();
            CruceFechas::completarMuestras([$paciente->id]);
            ReflejoProa::dePacientes([$paciente->id]);

            return [$paciente, $registro, $nuevo];
        });

        Actividad::registrar([
            'tipo'             => 'registro',
            'accion'           => 'crear',
            'descripcion'      => 'Registro manual: ' . ($nuevo ? 'paciente nuevo' : 'paciente existente')
                . " con {$registro->microorganismo} en {$registro->ubicacion} (toma " . $registro->fecha_toma_muestra?->format('d/m/Y') . ').',
            'referencia_tabla' => 'seguimiento_microbiologico',
            'referencia_id'    => $registro->id,
            'paciente'         => $paciente->nombre,
        ]);

        return redirect()->route('procedimientos.index')
            ->with('success', ($nuevo ? 'Paciente creado' : 'Paciente encontrado') . ' y caso registrado: '
                . "{$registro->microorganismo} en {$registro->ubicacion}.")
            ->with('registro_manual', [
                'url'    => route('registros.index', ['servicio' => $registro->ubicacion, 'search' => $paciente->identificador_unico]),
                'nombre' => $paciente->nombre,
            ]);
    }

    /** Documento sin espacios ni puntos, como lo guarda la importación. */
    private function documento($valor): string
    {
        return preg_replace('/[\s.]+/', '', (string) $valor);
    }

    private function autorizar(Request $request): void
    {
        abort_unless((bool) $request->user()?->puedeEditarEpidemiologia(), 403,
            'Tu usuario no tiene permiso para registrar casos de epidemiología.');
    }
}
