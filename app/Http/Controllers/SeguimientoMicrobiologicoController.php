<?php

namespace App\Http\Controllers;

use App\Models\Actividad;
use App\Models\EpidemiologiaRegistro;
use App\Support\AlertasProa;
use App\Support\ArchivoProaTxt;
use App\Support\CruceFechas;
use App\Support\Estandarizador;
use App\Support\ImportadorProaTxt;
use App\Support\MaestroPacientes;
use App\Support\ReflejoProa;
use Illuminate\Http\Request;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Validator;

class SeguimientoMicrobiologicoController extends Controller
{
    public function formularioImportacion()
    {
        return view('seguimiento.importar');
    }

    /**
     * De dónde salieron las filas del último libro de Excel leído.
     *
     * @var array{hoja?: string, repetidas?: int, hojas?: string[]}
     */
    private array $lectura = [];

    /** Extensiones aceptadas para los archivos de importación. */
    private const EXTENSIONES = ['txt', 'csv', 'xlsx', 'ods'];

    /**
     * Posición por defecto de cada campo de epidemiología (layout de la plantilla).
     * Solo se usa cuando el archivo NO trae fila de encabezados, como el listado
     * que el laboratorio exporta en .csv.
     */
    private const POSICIONES_EPI = [
        'nombre' => 0, 'identificador_unico' => 1, 'fecha_nacimiento' => 2, 'sexo' => 3,
        // La columna 4 es el código interno del laboratorio, NO la historia
        // clínica del hospital: se comprobó contra el extracto de SERVINTE que
        // 208 de 212 valores no coinciden con la historia real (los del LIS
        // son de 6 dígitos; las historias del hospital, de 7 empezando por 2
        // o 3). La historia real se recupera de SERVINTE, no de este archivo.
        'codigo_lis' => 4, 'tipo_muestra' => 5, 'n_reporte' => 6, 'sede' => 7,
        'ubicacion' => 8, 'fecha_toma_muestra' => 9, 'microorganismo' => 10, 'cultivo_num' => 11,
        'sensibles' => 12, 'intermedios' => 13, 'resistentes' => 14, 'marcadores_resistencia' => 15,
        'pais_origen' => 16, 'departamento' => 17, 'municipio' => 18, 'diagnostico_ingreso' => 19,
        'asegurador' => 20, 'peso' => 21, 'fecha_ingreso_hosp' => 22, 'fecha_quirurgica_previa' => 23,
        'categoria_quirurgica' => 24, 'egreso' => 25, 'sitio' => 26, 'tipo' => 27,
        'clasificacion' => 28, 'especialidad_cirugia' => 29, 'procedimiento_quirurgico' => 30,
        'tiempo_quirurgico' => 31, 'bano_quirurgico' => 32, 'asepsia_quirurgica' => 33,
        'profilaxis' => 34, 'antibioticos_usados' => 35, 'asa_preoperatoria' => 36,
        'tipo_cirugia' => 37, 'clasificacion_cirugia' => 38, 'puntaje_nnis' => 39,
        'revision_equipo' => 40, 'interconsulta_infectologia' => 41, 'fecha_insercion' => 42,
        'fecha_retiro' => 43, 'comentarios' => 44,
        // El archivo de microbiología no trae una columna fija con la historia
        // clínica del hospital. Queda declarada sin posición (null) por dos
        // razones: para que filaAsociativa() siempre devuelva la clave, y para
        // poder recogerla si el laboratorio llega a mandar una columna
        // titulada "HISTORIA CLINICA" (ver MAPA_EPI).
        'id_historia' => null,
    ];

    /**
     * Encabezado normalizado -> campo. Permite importar archivos con columnas en
     * distinto orden o cantidad. Los encabezados no listados aquí se ignoran.
     *
     * NOTA: "NACIONALIDAD" se ignora a propósito: en los históricos esa columna
     * contiene municipios sin depurar, no países.
     */
    private const MAPA_EPI = [
        'INFORMACION DEL PACIENTE' => 'nombre',
        'NOMBRE' => 'nombre',
        'ID DEL PACIENTE DOCUMENTO' => 'identificador_unico',
        'ID DEL PACIENTE' => 'identificador_unico',
        'DOCUMENTO' => 'identificador_unico',
        'FECHA NACIMIENTO' => 'fecha_nacimiento',
        'FECHA DE NACIMIENTO' => 'fecha_nacimiento',
        'F NAC' => 'fecha_nacimiento',
        'SEXO' => 'sexo',
        // Las cuatro formas en que el Excel de Epicenter titula la columna del
        // código interno del laboratorio. Ninguna es la historia clínica del
        // hospital, por más que el título diga "HC": todas van a codigo_lis.
        // "CODIGO PACIENTE HC" es el título de la plantilla que el propio
        // repositorio entrega al laboratorio
        // (plantillas_importacion/PLANTILLA_epidemiologia.txt, columna 5) y
        // hasta ahora NO estaba en este mapa: un archivo hecho con la
        // plantilla oficial dejaba el campo en null.
        'CODIGO PACIENTE HISTORIA CLINICA' => 'codigo_lis',
        'CODIGO DEL PACIENTE' => 'codigo_lis',
        'CODIGO PACIENTE HC' => 'codigo_lis',
        'CODIGO PACIENTE' => 'codigo_lis',
        // Este sí es la historia clínica real del hospital. Se respeta: es la
        // única vía por la que una historia de verdad puede entrar desde un
        // archivo de microbiología.
        'HISTORIA CLINICA' => 'id_historia',
        'TIPO Y ZONA MUESTRA' => 'tipo_muestra',
        'TIPO Y ZONA' => 'tipo_muestra',
        'TIPO DE MUESTRA' => 'tipo_muestra',
        'N DE ACCESO REPORTE' => 'n_reporte',
        'N DE ACCESO' => 'n_reporte',
        'N REPORTE' => 'n_reporte',
        'ID CLIENTE MUESTRA SEDE' => 'sede',
        'ID DEL CLIENTE DE LA MUESTRA' => 'sede',
        'SEDE' => 'sede',
        'SERVICIO' => 'ubicacion',
        'UBICACION' => 'ubicacion',
        'FECHA TOMA MUESTRA' => 'fecha_toma_muestra',
        'FECHA TOMA DE MUESTRA' => 'fecha_toma_muestra',
        'FECHA' => 'fecha_toma_muestra',
        'ORGANISMO MICROORGANISMO' => 'microorganismo',
        'ORGANISMO' => 'microorganismo',
        'MICROORGANISMO' => 'microorganismo',
        'CULTIVO' => 'cultivo_num',
        'SENSIBLES' => 'sensibles',
        'FARMACOS SENSIBLES' => 'sensibles',
        'INTERMEDIOS' => 'intermedios',
        'FARMACOS INTERMEDIOS' => 'intermedios',
        'RESISTENTES' => 'resistentes',
        'FARMACOS RESISTENTES' => 'resistentes',
        'MARCADORES' => 'marcadores_resistencia',
        'MARCADORES DE RESISTENCIA' => 'marcadores_resistencia',
        'ABREVIATURAS DE LOS MARCADORES DE RESISTENCIA' => 'marcadores_resistencia',
        // Complementarios
        'PAIS DE ORIGEN' => 'pais_origen',
        'DEPARTAMENTO' => 'departamento',
        'MUNICIPIO' => 'municipio',
        'DIAGNOSTICO DE INGRESO' => 'diagnostico_ingreso',
        'ASEGURADOR' => 'asegurador',
        'PESO KG' => 'peso',
        'PESO' => 'peso',
        'FECHA DE INGRESO' => 'fecha_ingreso_hosp',
        'FECHA QUIRURGICA PREVIA' => 'fecha_quirurgica_previa',
        'CATEGORIA QUIRURGICA' => 'categoria_quirurgica',
        'EGRESO' => 'egreso',
        'SITIO' => 'sitio',
        'TIPO' => 'tipo',
        'CLASIFICACION' => 'clasificacion',
        'ESPECIALIDAD QUE REALIZO CIRUGIA' => 'especialidad_cirugia',
        'PROCEDIMIENTO QUIRURGICO' => 'procedimiento_quirurgico',
        'TIEMPO QUIRURGICO' => 'tiempo_quirurgico',
        'BANO QUIRURGICO' => 'bano_quirurgico',
        'ASEPSIA QUIRURGICA' => 'asepsia_quirurgica',
        'PROFILAXIS' => 'profilaxis',
        'ANTIBIOTICOS USADOS' => 'antibioticos_usados',
        'ASA PREOPERATORIA' => 'asa_preoperatoria',
        'TIPO CIRUGIA' => 'tipo_cirugia',
        'CLASIFICACION CIRUGIA' => 'clasificacion_cirugia',
        'PUNTAJE NNIS' => 'puntaje_nnis',
        'REVISION CON EQUIPO' => 'revision_equipo',
        'INTERCONSULTA INFECTOLOGIA' => 'interconsulta_infectologia',
        'FECHA DE INSERCION' => 'fecha_insercion',
        'FECHA DE RETIRO' => 'fecha_retiro',
        'COMENTARIOS' => 'comentarios',
    ];

    /** Normaliza un encabezado: mayúsculas, sin acentos ni signos. */
    private function normalizarEncabezado(string $texto): string
    {
        $texto = mb_strtoupper(trim($texto));
        $texto = strtr($texto, [
            'Á' => 'A', 'É' => 'E', 'Í' => 'I', 'Ó' => 'O', 'Ú' => 'U',
            'Ñ' => 'N', 'Ü' => 'U', '°' => '',
        ]);
        $texto = preg_replace('/[^A-Z0-9]+/u', ' ', $texto);

        return trim(preg_replace('/\s+/', ' ', $texto));
    }

    /** Construye campo => índice de columna a partir de la fila de encabezados. */
    private function mapaColumnas(array $encabezado): array
    {
        $mapa = [];
        $titulos = [];
        foreach ($encabezado as $idx => $titulo) {
            if ($titulo === null || $titulo === '') {
                continue;
            }
            $clave = $this->normalizarEncabezado((string) $titulo);
            $titulos[$clave] ??= $idx;
            if (isset(self::MAPA_EPI[$clave])) {
                $campo = self::MAPA_EPI[$clave];
                if (!isset($mapa[$campo])) {
                    $mapa[$campo] = $idx; // la primera coincidencia gana
                }
            }
        }

        // El libro «Seguimiento Microbiológico» titula el documento «ID» y el
        // código del laboratorio «IDENTIFICADOR UNICO». Son nombres ambiguos:
        // solo valen si no hay otro más claro, y el segundo, al lado del primero.
        if (! isset($mapa['identificador_unico']) && isset($titulos['ID'])) {
            $mapa['identificador_unico'] = $titulos['ID'];
            if (isset($titulos['IDENTIFICADOR UNICO'])) {
                $mapa['codigo_lis'] ??= $titulos['IDENTIFICADOR UNICO'];
            }
        }

        // Ese libro deja sin título el número del cultivo, que va siempre entre
        // el microorganismo y los sensibles.
        if (! isset($mapa['cultivo_num']) && isset($mapa['microorganismo'], $mapa['sensibles'])
            && $mapa['sensibles'] === $mapa['microorganismo'] + 2 && blank($encabezado[$mapa['microorganismo'] + 1] ?? null)) {
            $mapa['cultivo_num'] = $mapa['microorganismo'] + 1;
        }

        return $mapa;
    }

    /**
     * Devuelve la fila como campo => valor. Si hay mapa de encabezados se usa ese
     * (los campos ausentes quedan en null); si no, se cae al orden por posición.
     */
    private function filaAsociativa(array $campos, array $mapa, array $posiciones): array
    {
        $out = [];
        foreach ($posiciones as $campo => $pos) {
            if (!empty($mapa)) {
                $out[$campo] = isset($mapa[$campo]) ? ($campos[$mapa[$campo]] ?? null) : null;
            } else {
                // Un campo declarado sin posición fija (null) no existe en el
                // layout por columnas: solo puede llegar por encabezado.
                $out[$campo] = $pos === null ? null : ($campos[$pos] ?? null);
            }
        }

        return $out;
    }

    /**
     * Regla de validación por extensión (más fiable que `mimes` para xlsx,
     * cuyo mime real es application/zip).
     */
    private function reglaExtension(array $extensiones = self::EXTENSIONES): \Closure
    {
        return function ($attribute, $value, $fail) use ($extensiones) {
            $ext = strtolower($value->getClientOriginalExtension());
            if (!in_array($ext, $extensiones, true)) {
                $fail('El archivo debe ser .' . implode(', .', $extensiones));
            }
        };
    }

    // ── EXCEL DE SERVINTE COMO FUENTE DE PROA: DESACTIVADO ─────────────────
    // PROA se importa del TXT de antibióticos (ver App\Support\ImportadorProaTxt).
    // Para volver a usar el Excel:
    //   1. Quitar los comentarios de los bloques marcados «EXCEL DE SERVINTE» en
    //      este archivo y en resources/views/seguimiento/importar.blade.php.
    //   2. El campo archivo_servinte de esa vista no se deja ahí: se pasa a
    //      resources/views/seguimiento/partials/campos-importar.blade.php, que la
    //      vista ya incluye. Dos campos con el mismo nombre se pisan.
    //   3. La regla de archivo_epidemiologia queda en
    //      required_without_all:archivo_proa,archivo_servinte, y su mensaje en la
    //      clave archivo_epidemiologia.required_without_all.
    //
    // /**
    //  * Lo que SERVINTE aportó al bloque de epidemiología. Lo llena
    //  * procesarServinte() y lo lee importar() para mostrarlo en la tarjeta.
    //  *
    //  * @var array<string,mixed>|null
    //  */
    // private ?array $epidemiologiaServinte = null;
    //
    // /**
    //  * Carga el extracto crudo de SERVINTE y proyecta sus antimicrobianos sobre
    //  * deta_procedimientos, que es la tabla del bloque PROA.
    //  *
    //  * Usa el mismo código que el comando `servintec:importar`, para que consola
    //  * y página no se separen. Devuelve el resultado con la MISMA forma que
    //  * tenía la importación de PROA, así que la tarjeta de PROA lo muestra sin
    //  * cambios: no hay bloque nuevo, son los mismos campos con otra fuente.
    //  *
    //  * Nunca lanza excepción: si algo falla lo devuelve en 'error'. Importa
    //  * porque APP_DEBUG está activo y una excepción suelta le pintaría al
    //  * personal clínico un volcado técnico con datos de conexión.
    //  *
    //  * @return array<string,mixed>
    //  */
    // private function procesarServinte(\Illuminate\Http\UploadedFile $archivo): array
    // {
    //     $vacio = [
    //         'procesados' => 0, 'actualizados' => 0, 'sinPaciente' => 0,
    //         'omitidos' => 0, 'avisos' => [],
    //         // Las que lee hoy importar() y la tarjeta de resultados.
    //         'lineas' => 0, 'repetidas' => 0, 'unidas' => 0, 'omitidas' => 0,
    //         'pacientes' => [], 'nuevas' => [], 'pacientesCreados' => 0,
    //         'desde' => null, 'hasta' => null,
    //     ];
    //     $ruta = null;
    //
    //     try {
    //         // Se guarda en disco antes de leerlo: el temporal de PHP puede
    //         // desaparecer y el importador necesita una ruta estable para
    //         // recorrer las cuatro hojas.
    //         $relativa = $archivo->store('servintec');
    //         $ruta = \Illuminate\Support\Facades\Storage::path($relativa);
    //
    //         // Se pasa el nombre con el que la persona subió el archivo: $ruta
    //         // apunta a un temporal con nombre generado, y la bitácora quedaría
    //         // sin rastro de qué archivo produjo el cargue.
    //         $carga = (new \App\Support\ImportadorServintec())->importar(
    //             $ruta, [], false, 0, $archivo->getClientOriginalName()
    //         );
    //
    //         if (! $carga['ok']) {
    //             Log::error('Importando Servinte: '.$carga['error']);
    //
    //             return array_merge($vacio, [
    //                 'error'  => $carga['error'],
    //                 'avisos' => $carga['avisos'],
    //             ]);
    //         }
    //
    //         // Si no se reconoció NINGUNA hoja, el archivo no es el extracto de
    //         // Servinte: lo más probable es que se subiera en el campo
    //         // equivocado. El importador no lo considera un error (una hoja
    //         // ausente es normal), pero aquí sí hay que pararlo: si no, el
    //         // usuario vería "procesado correctamente" sobre un archivo que no
    //         // aportó nada.
    //         if (($carga['totales']['filas'] ?? 0) === 0) {
    //             return array_merge($vacio, [
    //                 'error'  => 'El archivo no parece el extracto de Servinte: no se reconoció '
    //                             .'ninguna de sus hojas (se esperan Grupo1, Grupo2, CIe10 y '
    //                             .'MedicaInsumos). Revisa que no lo hayas subido en el campo equivocado.',
    //                 'avisos' => $carga['avisos'],
    //             ]);
    //         }
    //
    //         // Las órdenes de medicamento se vuelven filas de
    //         // deta_procedimientos, una por administración, igual que antes.
    //         $proa = \App\Support\ProyeccionServinte::proyectarProa($carga['carga_id']);
    //
    //         // El extracto es el proveedor de los datos complementarios del
    //         // paciente: historia clínica, tipo de documento, sexo, nacimiento,
    //         // asegurador y procedencia van al maestro de pacientes (y se crean
    //         // los pacientes que no existían), y de ahí a sus muestras.
    //         $complementos = \App\Support\ComplementosServinte::aplicar();
    //
    //         // Y el bloque de epidemiología recibe lo que depende de la
    //         // atención: servicio, fecha de ingreso y diagnóstico de ingreso.
    //         // La microbiología no viene en el extracto: sigue siendo de Epicenter.
    //         $this->epidemiologiaServinte = \App\Support\ProyeccionServinte::proyectarEpidemiologia();
    //         $this->epidemiologiaServinte['complementos'] = $complementos;
    //         $this->epidemiologiaServinte['avisos'] = array_merge(
    //             $complementos['avisos'],
    //             $this->epidemiologiaServinte['avisos']
    //         );
    //
    //         return array_merge($vacio, [
    //             'omitidas'     => $proa['omitidos'],
    //             'desde'        => $carga['corte_desde'],
    //             'hasta'        => $carga['corte_hasta'],
    //             'procesados'   => $proa['procesados'],
    //             'actualizados' => $proa['actualizados'],
    //             'sinPaciente'  => $proa['sinPaciente'],
    //             'omitidos'     => $proa['omitidos'],
    //             // El periodo se muestra junto al título de la tarjeta PROA.
    //             'corte_desde'  => $carga['corte_desde'],
    //             'corte_hasta'  => $carga['corte_hasta'],
    //             'avisos'       => array_merge($carga['avisos'], $proa['avisos']),
    //         ]);
    //     } catch (\Throwable $e) {
    //         Log::error('Error importando Servinte: '.$e->getMessage());
    //         Log::error($e->getTraceAsString());
    //
    //         return array_merge($vacio, ['error' => $e->getMessage()]);
    //     } finally {
    //         // La ruta queda anotada en servintec_cargas como referencia, pero
    //         // no hace falta guardar 10 MB por cada cargue.
    //         if ($ruta !== null && is_file($ruta)) {
    //             @unlink($ruta);
    //         }
    //     }
    // }
    // ── fin EXCEL DE SERVINTE ──────────────────────────────────────────────

    /**
     * Importa microbiología, PROA o las dos. Ninguna depende de la otra: el
     * paciente se crea con el primer archivo que lo traiga y el otro lo completa
     * (ver MaestroPacientes). Al terminar se cruzan por fecha (ver CruceFechas).
     *
     * De PROA pueden venir varios archivos, porque el hospital saca uno por día.
     * Cada archivo se guarda completo o no se guarda, y si uno falla los otros
     * no se pierden.
     */
    public function importar(Request $request)
    {
        try {
            $deProa = $this->archivosProa($request);
        } catch (\DomainException $e) {
            return redirect()->back()->withErrors(['archivo_proa' => $e->getMessage(), 'importacion' => 'No se importó nada.']);
        }

        $deMicro = $request->file('archivo_epidemiologia');
        $validator = Validator::make(['archivo_epidemiologia' => $deMicro, 'archivo_proa' => $deProa], [
            // Los de PROA se revisan uno por uno más abajo.
            'archivo_epidemiologia' => ['required_without:archivo_proa', 'nullable', 'file', $this->reglaExtension()],
            // EXCEL DE SERVINTE (desactivado):
            // 'archivo_servinte' => ['nullable', 'file', $this->reglaExtension()],
        ], [
            'archivo_epidemiologia.required_without' => 'Selecciona al menos un archivo: el de microbiología, el de PROA, o los dos.',
            'archivo_epidemiologia.uploaded'         => 'El archivo de microbiología no se pudo subir. Puede ser más grande de lo que permite el servidor.',
        ]);

        if ($validator->fails()) {
            return redirect()->back()->withErrors($validator);
        }

        // Una importación completa procesa miles de filas y supera de largo el
        // max_execution_time por defecto de Apache (60 s).
        @set_time_limit(0);
        @ini_set('memory_limit', '1024M');

        // Todos los archivos se revisan antes de guardar nada. Lo que manda es el
        // contenido, no el campo: el de PROA puesto en microbiología (o al revés)
        // se importa como lo que es, sin correr los datos de columna.
        $errores = [];
        $archivos = [];
        $enOtroCampo = [];

        foreach ([['archivo_epidemiologia', 'microbiología', array_filter([$deMicro])], ['archivo_proa', 'PROA', $deProa]] as [$campo, $delCampo, $subidos]) {
            foreach ($subidos as $archivo) {
                $nombre = $archivo->getClientOriginalName();
                $cual = count($subidos) > 1 ? "«{$nombre}»: " : '';

                if (! $archivo->isValid()) {
                    $errores[$campo][] = "{$cual}El archivo de {$delCampo} no se pudo subir. Puede ser más grande de lo que permite el servidor.";
                    continue;
                }
                if ($delCampo === 'PROA' && strtolower($archivo->getClientOriginalExtension()) !== 'txt') {
                    $errores[$campo][] = "{$cual}El archivo debe ser .txt";
                    continue;
                }

                try {
                    [$tipo, $contenido] = $this->reconocerArchivo($archivo);
                } catch (\DomainException $e) {
                    // El archivo está bien identificado y se sabe qué corregir.
                    $errores[$campo][] = $cual . $e->getMessage();
                    continue;
                } catch (\Throwable $e) {
                    Log::error("No se pudo leer el archivo de {$delCampo}: " . $e->getMessage());
                    $errores[$campo][] = "{$cual}El archivo de {$delCampo} no se pudo abrir. Revisa que no esté dañado.";
                    continue;
                }

                if ($tipo === null) {
                    $errores[$campo][] = $cual . $contenido;
                } elseif ($tipo === 'microbiología' && isset($archivos[$tipo])) {
                    $errores[$campo][] = "{$cual}Hay más de un archivo de microbiología. Súbelos uno por uno.";
                } else {
                    $archivos[$tipo][] = ['contenido' => $contenido, 'nombre' => $nombre, 'lectura' => $this->lectura];
                    if ($tipo !== $delCampo) {
                        $enOtroCampo[] = $cual . "El archivo del campo {$delCampo} era de {$tipo} y se importó como {$tipo}.";
                    }
                }
            }
        }

        if ($errores) {
            // Con decenas de archivos equivocados basta con nombrar los primeros.
            $errores = array_map(fn ($e) => count($e) > 5
                ? [...array_slice($e, 0, 5), 'Y otros ' . (count($e) - 5) . ' archivos con problemas.'] : $e, $errores);

            return redirect()->back()->withErrors($errores + ['importacion' => 'No se importó nada.']);
        }

        $micro = $archivos['microbiología'][0] ?? null;
        $proa  = $archivos['PROA'] ?? [];

        $resultadoEpidemiologia = null;
        $resultadosProa = [];
        $fallos = [];

        if ($micro) {
            try {
                $resultadoEpidemiologia = DB::transaction(fn () => $this->procesarEpidemiologia($micro['contenido']), ImportadorProaTxt::INTENTOS) + $micro['lectura'];
            } catch (\Throwable $e) {
                $fallos[] = $this->falloDeArchivo('microbiología', $e);
            }
        }

        $sonVarios = count($proa) > 1;
        foreach ($proa as $archivo) {
            try {
                $resultadosProa[] = ImportadorProaTxt::importar($archivo['contenido'], $archivo['nombre'], $sonVarios);
            } catch (\Throwable $e) {
                $fallos[] = $this->falloDeArchivo($sonVarios ? "PROA «{$archivo['nombre']}»" : 'PROA', $e);
            }
        }
        $resultadoProa = ImportadorProaTxt::sumar($resultadosProa);

        // EXCEL DE SERVINTE (desactivado). Iba después de guardar lo demás porque
        // son unas 120.000 filas y dejaba la base bloqueada durante el cargue:
        //
        // if ($request->hasFile('archivo_servinte')) {
        //     $servinte = $this->procesarServinte($request->file('archivo_servinte'));
        //     if (isset($servinte['error'])) {
        //         $fallos[] = 'El extracto de Servinte no se pudo importar: ' . $servinte['error'];
        //     } else {
        //         // Sumado a lo del TXT, si vino en el mismo envío.
        //         foreach ($resultadoProa ?? [] as $clave => $valor) {
        //             $otro = $servinte[$clave] ?? null;
        //             $servinte[$clave] = match (true) {
        //                 is_array($valor)   => array_merge($otro ?? [], $valor),
        //                 is_int($valor)     => ($otro ?? 0) + $valor,
        //                 $clave === 'desde' => min(array_filter([$otro, $valor]) ?: [null]),
        //                 default            => max($otro, $valor),
        //             };
        //         }
        //         $resultadoProa = $servinte;
        //     }
        //     if ($this->epidemiologiaServinte !== null) {
        //         $resultadoEpidemiologia ??= ['procesados' => 0, 'pacientesCreados' => 0,
        //             'seguimientosCreados' => 0, 'omitidos' => 0, 'avisos' => []];
        //         $resultadoEpidemiologia['servinte'] = $this->epidemiologiaServinte;
        //         $resultadoEpidemiologia['avisos'] = array_merge(
        //             $resultadoEpidemiologia['avisos'], $this->epidemiologiaServinte['avisos']
        //         );
        //     }
        // }

        $cruce = null;
        $cursosNuevos = 0;

        if ($resultadoEpidemiologia || $resultadoProa) {
            try {
                $cruce = $this->cruzarBases(array_merge(
                    $resultadoEpidemiologia['pacientes'] ?? [], $resultadoProa['pacientes'] ?? []
                ));
                $cursosNuevos = AlertasProa::avisarCursosNuevos($resultadoProa['nuevas'] ?? []);
            } catch (\Throwable $e) {
                Log::error('Cruce de PROA y microbiología: ' . $e->getMessage() . "\n" . $e->getTraceAsString());
                $fallos[] = 'Los archivos se guardaron, pero no se pudieron cruzar. Vuelve a subir los mismos archivos, todos, para repetir el cruce: no se duplica nada.';
            }
        }

        // Los ids solo servían para el cruce: no van a la sesión.
        unset($resultadoEpidemiologia['pacientes'], $resultadoProa['nuevas']);
        if ($resultadoProa) {
            $resultadoProa['pacientes'] = count($resultadoProa['pacientes']);
        }

        // Filas que se omitieron o recortaron: se informan sin bloquear la
        // importación, indicando de qué archivo viene cada una.
        $avisos = array_merge(
            array_map(fn ($a) => 'Microbiología · ' . $a, $resultadoEpidemiologia['avisos'] ?? []),
            array_map(fn ($a) => 'PROA · ' . $a, $resultadoProa['avisos'] ?? [])
        );

        if ($resultadoEpidemiologia || $resultadoProa) {
            Actividad::registrar([
                'tipo'        => 'importacion',
                'accion'      => 'importar',
                'descripcion' => mb_substr('Importó ' . implode(' y ', array_filter([
                    $resultadoEpidemiologia ? "microbiología ({$resultadoEpidemiologia['procesados']} registro(s))" : null,
                    $resultadoProa ? 'PROA ' . (count($resultadosProa) > 1 ? 'en ' . count($resultadosProa) . ' archivos ' : '')
                        . ImportadorProaTxt::periodo($resultadoProa['desde'], $resultadoProa['hasta'])
                        . " ({$resultadoProa['procesados']} orden(es) nueva(s), {$resultadoProa['repetidas']} ya estaban)" : null,
                ])) . '.', 0, 500),
            ]);
        }

        $mensaje = $avisos
            ? 'Importación terminada con ' . count($avisos) . ' advertencia(s). Revisa el detalle.'
            : 'Importación terminada.';
        $mensaje = implode(' ', [$mensaje, ...$enOtroCampo]);
        if ($cursosNuevos > 0) {
            $mensaje .= " Se detectaron {$cursosNuevos} curso(s) nuevo(s) de antibiótico: están en la campana de notificaciones.";
        }

        return redirect()->back()
            ->with($fallos ? 'error' : 'success', $fallos ? implode(' ', $fallos) : $mensaje)
            ->with('resultado_epidemiologia', $resultadoEpidemiologia)
            ->with('resultado_proa', $resultadoProa)
            ->with('resultado_cruce', $cruce)
            ->with('avisos_importacion', $avisos);
    }

    /**
     * Une lo que acaba de entrar con lo que ya había de esos pacientes. Corre
     * igual después de cualquiera de los dos archivos, por eso el resultado es
     * el mismo sin importar cuál se subió primero.
     *
     * @param  int[]  $pacientes
     * @return array{completadas: int, relacionadas: int, pacientes: int}
     */
    private function cruzarBases(array $pacientes): array
    {
        return DB::transaction(function () use ($pacientes) {
            MaestroPacientes::vincularDosis();
            $cruce = CruceFechas::completarMuestras($pacientes);
            ReflejoProa::dePacientes($pacientes);

            return $cruce;
        }, ImportadorProaTxt::INTENTOS);
    }

    private function falloDeArchivo(string $cual, \Throwable $e): string
    {
        Log::error("Error importando {$cual}: " . $e->getMessage() . "\n" . $e->getTraceAsString());

        return "El archivo de {$cual} no se pudo importar y no se guardó nada de él. El detalle quedó en el registro del sistema.";
    }

    /** @var resource[] los TXT que venían unidos; PHP los borra al terminar */
    private array $temporales = [];

    /**
     * Los TXT de PROA del envío, ordenados por nombre: como trae la fecha, quedan
     * del más viejo al más nuevo.
     *
     * PHP descarta SIN AVISAR los archivos que pasen de max_file_uploads (20 si
     * nadie lo cambia), y un mes de PROA son 30. Por eso cuando son varios el
     * navegador los manda pegados en `proa_unidos`, y en `proa_lista` el nombre y
     * el tamaño de cada uno (ver campos-importar.blade.php). Aquí se separan.
     *
     * @return UploadedFile[]
     */
    private function archivosProa(Request $request): array
    {
        $archivos = Arr::wrap($request->file('archivo_proa'));

        if ($request->filled('proa_lista')) {
            $lista = json_decode((string) $request->input('proa_lista'), true);
            $partes = Arr::wrap($request->file('proa_unidos'));
            $unidos = implode('', array_map(fn ($p) => $p->isValid() ? $p->get() : '', $partes));

            $sirve = is_array($lista) && array_filter($lista, fn ($a) => ! is_string($a['nombre'] ?? null)
                || ! is_int($a['tamano'] ?? null) || $a['tamano'] < 0) === [];
            if (! $sirve || array_sum(array_column($lista, 'tamano')) !== strlen($unidos)) {
                throw new \DomainException('Los archivos de PROA llegaron incompletos. Vuelve a subirlos.');
            }

            $desde = 0;
            foreach ($lista as ['nombre' => $nombre, 'tamano' => $tamano]) {
                $this->temporales[] = $temporal = tmpfile();
                fwrite($temporal, substr($unidos, $desde, $tamano));
                $archivos[] = new UploadedFile(stream_get_meta_data($temporal)['uri'], $nombre, 'text/plain', null, true);
                $desde += $tamano;
            }
        } elseif (count($archivos) > 1
            && count($archivos) + (int) $request->hasFile('archivo_epidemiologia') >= ($tope = (int) ini_get('max_file_uploads'))) {
            // Llegaron sin unir y justo hasta el tope: no hay forma de saber si faltan.
            throw new \DomainException("El servidor recibe hasta {$tope} archivos por envío y pudieron faltar algunos. Súbelos en grupos más pequeños.");
        }

        usort($archivos, fn ($a, $b) => strnatcasecmp($a->getClientOriginalName(), $b->getClientOriginalName()));

        return $archivos;
    }

    /**
     * Cuál de los dos archivos es, por lo que trae adentro.
     *
     * @return array{0: ?string, 1: mixed} el tipo con su contenido listo para
     *         importar, o null con el motivo por el que no es ninguno de los dos
     */
    private function reconocerArchivo(\Illuminate\Http\UploadedFile $archivo): array
    {
        // En un libro de Excel se busca la hoja por nombre; si no existe, por sus columnas.
        $filas = $this->leerFilas($archivo, 'EPIDEMIOLOGIA');
        if ($this->pareceMicrobiologia($filas)) {
            return ['microbiología', $filas];
        }

        $motivo = 'Ese archivo no es ninguno de los dos. Para ser el de microbiología le faltan sus columnas '
            . '(documento, fecha de toma, microorganismo).';

        if (! in_array(strtolower($archivo->getClientOriginalExtension()), ['txt', 'csv'], true)) {
            return [null, $motivo . ' Se buscaron en: ' . implode(', ', $this->lectura['hojas'] ?? []) . '. El de PROA se sube en .txt.'];
        }

        $texto = (string) file_get_contents($archivo->getRealPath());

        return ArchivoProaTxt::reconoce($texto)
            ? ['PROA', $texto]
            : [null, $motivo . ' Para ser el de PROA, ' . ArchivoProaTxt::motivoDeRechazo($texto)];
    }

    /**
     * ¿Las filas son del archivo del laboratorio? Lo es si trae sus títulos; sin
     * títulos, si donde va el documento y la fecha de toma hay eso.
     */
    private function pareceMicrobiologia(array $filas): bool
    {
        $filas = array_values(array_filter($filas, fn ($f) => ! $this->filaVacia($f)));
        if ($filas === []) {
            return false;
        }

        if ($this->esEncabezado($filas[0])) {
            $mapa = $this->mapaColumnas($filas[0]);
            if (isset($mapa['identificador_unico'])) {
                return isset($mapa['microorganismo']) || isset($mapa['n_reporte']) || isset($mapa['fecha_toma_muestra']);
            }
            array_shift($filas);
        }

        $muestra = array_slice($filas, 0, 20);
        $validas = array_filter($muestra, fn ($f) => filled($f[1] ?? null)
            && preg_match('/^\d{1,4}[-\/]\d{1,2}[-\/]\d{1,4}/', (string) ($f[9] ?? '')) === 1);

        return count($validas) * 2 >= max(1, count($muestra));
    }

    /**
     * Hojas del extracto que hacen falta para los datos complementarios:
     * Grupo1 trae la identidad del paciente (historia, documento, sexo,
     * nacimiento, asegurador, municipio), Grupo2 las estancias y el periodo
     * del extracto, y CIe10 el diagnóstico de ingreso. MedicaInsumos (las
     * ~67.000 órdenes de medicamento) es solo para PROA y es lo que hace lento
     * el cargue completo, así que aquí se salta.
     */
    private const HOJAS_COMPLEMENTOS = ['grupo1', 'grupo2', 'cie10'];

    /**
     * Paso 1 de los datos complementarios: sube el extracto y muestra qué
     * cambiaría, SIN tocar pacientes ni muestras.
     *
     * Lo único que escribe son las tablas crudas servintec_*, que son copia
     * del archivo (upsert por llave, repetir no duplica). Sobre ellas corre
     * ComplementosServinte en modo simulación y el resultado se muestra en la
     * página con un botón para aplicarlo (paso 2).
     */
    public function revisarComplementos(Request $request)
    {
        $validator = Validator::make($request->all(), [
            // Solo Excel: el extracto de Servinte es un libro con varias hojas.
            'archivo_complementos' => ['required', 'file', $this->reglaExtension(['xlsx', 'ods'])],
        ], [
            'archivo_complementos.required' => 'Selecciona el extracto de Servinte (.xlsx).',
        ]);

        if ($validator->fails()) {
            return redirect()->back()->withErrors($validator);
        }

        @set_time_limit(0);
        @ini_set('memory_limit', '1024M');

        $archivo = $request->file('archivo_complementos');
        $ruta = null;

        try {
            $ruta = \Illuminate\Support\Facades\Storage::path($archivo->store('servintec'));

            $carga = (new \App\Support\ImportadorServintec())->importar(
                $ruta, self::HOJAS_COMPLEMENTOS, false, 0, $archivo->getClientOriginalName()
            );

            if (! $carga['ok']) {
                Log::error('Datos complementarios, cargando Servinte: '.$carga['error']);

                return redirect()->back()->with('error',
                    'No se pudo leer el extracto de Servinte: '.$carga['error']);
            }

            // Sin Grupo1 no hay identidad de pacientes que complementar: lo más
            // probable es que se haya subido otro archivo.
            if (($carga['hojas']['grupo1']['filas'] ?? 0) === 0) {
                return redirect()->back()->with('error',
                    'El archivo no parece el extracto de Servinte: no trae la hoja Grupo1 '
                    .'(identificación de los pacientes). No se cambió nada.');
            }

            $simulacion = \App\Support\ComplementosServinte::aplicar(true);

            if (! $simulacion['ok']) {
                return redirect()->back()->with('error',
                    'No se pudo revisar el extracto: '.implode(' ', $simulacion['avisos']));
            }

            return redirect()->back()->with('complementos_revision', array_merge($simulacion, [
                // El paso 2 confirma contra esta carga: si entre tanto alguien
                // sube otro extracto, lo aplicado ya no sería lo que se revisó.
                'carga_id'    => $carga['carga_id'],
                'archivo'     => $archivo->getClientOriginalName(),
                'corte_desde' => $carga['corte_desde'],
                'corte_hasta' => $carga['corte_hasta'],
                'avisos'      => array_merge($carga['avisos'], $simulacion['avisos']),
            ]));
        } catch (\Throwable $e) {
            Log::error('Error revisando datos complementarios de Servinte: '.$e->getMessage());
            Log::error($e->getTraceAsString());

            return redirect()->back()->with('error',
                'Error al revisar el extracto de Servinte: '.$e->getMessage().' No se cambió nada.');
        } finally {
            if ($ruta !== null && is_file($ruta)) {
                @unlink($ruta);
            }
        }
    }

    /**
     * Paso 2 de los datos complementarios: escribe lo que se revisó en el
     * paso 1. No vuelve a subir el archivo: usa el extracto que ya quedó en
     * las tablas servintec_*.
     *
     * Llena los vacíos del maestro de pacientes (historia, tipo de documento,
     * sexo, nacimiento, asegurador, procedencia), crea los pacientes que no
     * existían y pasa esos datos a sus muestras. Después amarra las muestras a
     * su atención para el servicio, la fecha y el diagnóstico de ingreso.
     */
    public function aplicarComplementos(Request $request)
    {
        $cargaId = (int) $request->input('carga_id');

        $ultima = DB::table('servintec_cargas')
            ->where('estado', 'completada')
            ->latest('id')
            ->value('id');

        if ($cargaId <= 0 || (int) $ultima !== $cargaId) {
            return redirect()->route('seguimiento.importar')->with('error',
                'Después de la revisión se cargó otro extracto de Servinte. '
                .'Vuelve a subir el archivo para revisarlo antes de aplicar. No se cambió nada.');
        }

        @set_time_limit(0);
        @ini_set('memory_limit', '1024M');

        try {
            $resultado = \App\Support\ComplementosServinte::aplicar();

            if (! $resultado['ok']) {
                return redirect()->route('seguimiento.importar')->with('error',
                    'No se pudieron aplicar los datos complementarios: '.implode(' ', $resultado['avisos']));
            }

            // Va después y fuera de la transacción de los complementos: si
            // fallara, los pacientes ya quedaron completos y se avisa aparte.
            $atencion = ['atenciones' => 0, 'campos' => [], 'avisos' => []];
            $falloAtencion = null;

            try {
                $atencion = \App\Support\ProyeccionServinte::proyectarEpidemiologia();
            } catch (\Throwable $e) {
                Log::error('Datos complementarios, amarrando atenciones: '.$e->getMessage());
                $falloAtencion = $e->getMessage();
            }

            $resultado['atenciones'] = $atencion['atenciones'];
            $resultado['avisos'] = array_merge($resultado['avisos'], $atencion['avisos']);

            // La bitácora no puede tumbar el resultado: a estas alturas los
            // pacientes ya quedaron guardados, y un fallo aquí haría creer que
            // no se aplicó nada.
            try {
                Actividad::registrar([
                    'tipo'             => 'importacion',
                    'accion'           => 'importar',
                    'descripcion'      => 'Datos complementarios desde Servinte (corte '.$resultado['corte'].'): '
                        .$resultado['complementados'].' paciente(s) existente(s) completado(s), '
                        .$resultado['nuevos'].' paciente(s) nuevo(s), '
                        .$resultado['seguimientos'].' muestra(s) con datos complementarios.',
                    'referencia_tabla' => 'pacientes',
                ]);
                $resultado['bitacora'] = true;
            } catch (\Throwable $e) {
                Log::warning('No se pudo registrar en la bitácora los datos complementarios: '.$e->getMessage());
                $resultado['bitacora'] = false;
            }

            $mensaje = $falloAtencion === null
                ? 'Datos complementarios aplicados.'
                : 'Los pacientes se completaron, pero falló el amarre de muestras a su atención: '
                  .$falloAtencion;

            return redirect()->route('seguimiento.importar')
                ->with($falloAtencion === null ? 'success' : 'error', $mensaje)
                ->with('complementos_aplicados', $resultado);
        } catch (\Throwable $e) {
            Log::error('Error aplicando datos complementarios de Servinte: '.$e->getMessage());
            Log::error($e->getTraceAsString());

            // ComplementosServinte escribe dentro de una transacción: si falla,
            // no queda nada a medias.
            return redirect()->route('seguimiento.importar')->with('error',
                'Error al aplicar los datos complementarios: '.$e->getMessage().' No se cambió nada.');
        }
    }

    /**
     * Devuelve las filas del archivo como arreglos de celdas, sin importar si
     * viene en Excel (.xlsx/.ods), CSV o TXT.
     *
     * @param  string|null  $hojaPreferida  Nombre de hoja a buscar en libros de Excel
     */
    private function leerFilas($archivo, ?string $hojaPreferida = null): array
    {
        $this->lectura = [];
        $ext = strtolower($archivo->getClientOriginalExtension());

        if (in_array($ext, ['xlsx', 'ods'], true)) {
            return $this->filasDesdeHojaCalculo($archivo->getRealPath(), $ext, $hojaPreferida);
        }

        return $this->filasDesdeTexto($this->leerArchivo($archivo));
    }

    private function leerArchivo($archivo): string
    {
        return ArchivoProaTxt::aUtf8((string) file_get_contents($archivo->getRealPath()));
    }

    /**
     * Las filas de microbiología de un libro de Excel/ODS. Se lee la hoja que se
     * llame como $hojaPreferida; si ninguna se llama así, la primera que traiga
     * las columnas de microbiología, porque delante suele haber una portada.
     */
    private function filasDesdeHojaCalculo(string $path, string $ext, ?string $hojaPreferida): array
    {
        if (! extension_loaded('zip')) {
            throw new \DomainException('Este servidor no puede abrir archivos de Excel: falta activar la extensión «zip» de PHP. '
                . 'En el archivo php.ini, quita el «;» de la línea «;extension=zip» y reinicia el servidor.');
        }

        [$opciones, $lector] = $ext === 'ods'
            ? [new \OpenSpout\Reader\ODS\Options(), \OpenSpout\Reader\ODS\Reader::class]
            : [new \OpenSpout\Reader\XLSX\Options(), \OpenSpout\Reader\XLSX\Reader::class];
        // Para que los avisos digan el número de fila que se ve en Excel.
        $opciones->SHOULD_PRESERVE_EMPTY_ROWS = true;

        $reader = new $lector($opciones);
        $reader->open($path);

        try {
            $nombres = [];
            foreach ($reader->getSheetIterator() as $sheet) {
                $nombres[] = (string) $sheet->getName();
            }

            $preferida = null;
            foreach ($nombres as $nombre) {
                // Por nombre exacto o parcial: también sirve "CONSOLIDADO_EPIDEMIOLOGIA".
                if ($hojaPreferida && str_contains($this->normalizarTexto($nombre), $this->normalizarTexto($hojaPreferida))) {
                    $preferida = $nombre;
                    break;
                }
            }

            foreach ($reader->getSheetIterator() as $sheet) {
                $nombre = (string) $sheet->getName();
                if ($preferida !== null && $nombre !== $preferida) {
                    continue;
                }

                [$filas, $repetidas] = $this->filasDeHoja($sheet);
                if ($this->pareceMicrobiologia($filas)) {
                    $this->lectura = ['hoja' => $nombre, 'repetidas' => $repetidas];

                    return $filas;
                }
            }

            $this->lectura = ['hojas' => $preferida !== null ? [$preferida] : $nombres];

            return [];
        } finally {
            $reader->close();
        }
    }

    /** Filas con las que se decide si una hoja es la de microbiología. */
    private const FILAS_DE_PRUEBA = 40;

    /**
     * Filas con datos de una hoja, cada una en su posición (0 = fila 1). Una
     * hoja que no parece de microbiología se deja en las primeras.
     *
     * Las filas idénticas entran una sola vez, en el lugar de la última: el
     * laboratorio pega el mismo listado varias veces y guardar cien mil filas
     * para quedar en nueve mil no cambia nada, solo demora.
     *
     * @return array{0: array<int, array>, 1: int} las filas y cuántas sobraban
     */
    private function filasDeHoja(\OpenSpout\Reader\SheetInterface $sheet): array
    {
        $filas = [];
        $vistas = [];
        $repetidas = 0;
        $leidas = 0;
        $numero = 0;

        try {
            foreach ($sheet->getRowIterator() as $numero => $row) {
                $fila = array_map(fn ($celda) => $this->normalizarCelda(
                    // De una fórmula interesa su resultado, no el texto «=SI(…)».
                    $celda instanceof \OpenSpout\Common\Entity\Cell\FormulaCell ? $celda->getComputedValue() : $celda->getValue()
                ), $row->getCells());

                if ($this->filaVacia($fila)) {
                    continue;
                }

                $leidas++;
                $posicion = $numero - 1;
                $huella = md5(serialize($fila));

                if (isset($vistas[$huella])) {
                    $repetidas++;
                    if ($vistas[$huella] === array_key_first($filas)) {
                        continue; // los títulos se quedan arriba
                    }
                    unset($filas[$vistas[$huella]]);
                }

                $filas[$posicion] = $fila;
                $vistas[$huella] = $posicion;

                if ($leidas === self::FILAS_DE_PRUEBA && ! $this->pareceMicrobiologia($filas)) {
                    break;
                }
            }
        } catch (\OpenSpout\Reader\Exception\InvalidValueException $e) {
            if ($this->pareceMicrobiologia($filas)) {
                throw new \DomainException("En la hoja «{$sheet->getName()}», justo después de la fila {$numero}, hay una celda con formato "
                    . "de fecha que no es una fecha («{$e->getInvalidValue()}»). Corrígela en Excel y vuelve a subir el archivo.");
            }
        }

        return [$filas, $repetidas];
    }

    /** Errores de fórmula de Excel que deben tratarse como celda vacía. */
    private const ERRORES_EXCEL = ['#REF!', '#N/A', '#VALUE!', '#DIV/0!', '#NAME?', '#NULL!', '#NUM!'];

    /** Convierte una celda de Excel a texto normalizado (fechas y números incluidos). */
    private function normalizarCelda($valor)
    {
        if ($valor instanceof \DateTimeInterface) {
            return $valor->format('H:i:s') === '00:00:00'
                ? $valor->format('Y-m-d')
                : $valor->format('Y-m-d H:i:s');
        }

        if (is_bool($valor)) {
            return $valor ? '1' : '0';
        }

        if (is_float($valor) && floor($valor) === $valor && abs($valor) < 1.0e+15) {
            return (string) (int) $valor; // 70.0 -> "70"
        }

        if (is_int($valor) || is_float($valor)) {
            return (string) $valor;
        }

        $valor = trim((string) $valor);

        // Los errores de fórmula (#REF!, #N/A, ...) no son datos.
        if (in_array(strtoupper($valor), self::ERRORES_EXCEL, true)) {
            return null;
        }

        return $valor === '' ? null : $valor;
    }

    /** Quita acentos y pasa a mayúsculas, para comparar nombres de hoja. */
    private function normalizarTexto(string $texto): string
    {
        $texto = mb_strtoupper(trim($texto));
        $texto = strtr($texto, ['Á' => 'A', 'É' => 'E', 'Í' => 'I', 'Ó' => 'O', 'Ú' => 'U', 'Ñ' => 'N']);

        return $texto;
    }

    /** Convierte texto plano (TXT/CSV) en filas, detectando el delimitador. */
    private function filasDesdeTexto(string $contenido): array
    {
        $lineas = $this->lineasValidas($contenido);
        if (empty($lineas)) {
            return [];
        }

        $delim = $this->detectarDelimitador($lineas[0]);

        $filas = [];
        foreach ($lineas as $linea) {
            $campos = in_array($delim, ["\t", '|'], true)
                ? explode($delim, $linea)
                : str_getcsv($linea, $delim);

            $filas[] = array_map(function ($v) {
                $v = trim((string) $v);

                return $v === '' ? null : $v;
            }, $campos);
        }

        return $filas;
    }

    /** El TXT de epidemiología viene con TAB; el de PROA con |; los CSV con ; o ,. */
    private function detectarDelimitador(string $linea): string
    {
        // Lo que va entre comillas es texto de una celda, no separa columnas.
        $linea = preg_replace('/"[^"]*"/', '', $linea);

        foreach (["\t", '|', ';'] as $d) {
            if (str_contains($linea, $d)) {
                return $d;
            }
        }

        return ',';
    }

    /** Rellena la fila hasta $ancho posiciones con null, para acceder por índice sin riesgo. */
    private function padFila(array $campos, int $ancho): array
    {
        return array_pad($campos, $ancho, null);
    }

    /** ¿La fila está completamente vacía? */
    private function filaVacia(array $campos): bool
    {
        foreach ($campos as $v) {
            if ($v !== null && $v !== '') {
                return false;
            }
        }

        return true;
    }

    private function procesarEpidemiologia(array $filas): array
    {
        $procesados = 0;
        $seguimientosCreados = 0;
        $omitidos = 0;
        $avisos = [];          // Filas descartadas, para informar al usuario.
        $maestro = new MaestroPacientes();
        $cachePacientes = [];  // identificador_unico => Paciente, para no repetir consultas.

        // Si la primera fila es un encabezado, mapear las columnas por nombre.
        // Así el archivo puede traer las columnas en otro orden o cantidad.
        $mapa = [];
        $primera = reset($filas);
        if ($primera !== false && $this->esEncabezado($primera)) {
            $posible = $this->mapaColumnas($primera);
            if (isset($posible['identificador_unico'])) {
                $mapa = $posible;
            }
        }

        foreach ($filas as $numeroFila => $campos) {
            $campos = $this->padFila($campos, 45);

            if ($this->filaVacia($campos) || $this->esEncabezado($campos)) {
                continue;
            }

            // Identificación del paciente para los avisos (se calcula antes del
            // try para que siga disponible si la fila falla más adelante).
            $f = $this->filaAsociativa($campos, $mapa, self::POSICIONES_EPI);
            $quien = $this->etiquetaPaciente(
                $this->limpiarNombre($f['nombre'] ?? null),
                $f['identificador_unico'] ?? null,
                $f['id_historia'] ?? null,
                $f['codigo_lis'] ?? null
            );

            // Una fila defectuosa no debe tumbar el resto de la importación.
            try {

            // ── Mapeo según estructura real del archivo de epidemiología ──
            //  0: Información del paciente   "NOMBRE COMPLETO (ID - dd/mm/aaaa)"
            //  1: ID del paciente            (cédula / identificador)
            //  2: Fecha de nacimiento
            //  3: Sexo                       (Masculino / Femenino)
            //  4: Código del paciente        (código interno del LABORATORIO,
            //                                 NO la historia clínica: ver
            //                                 POSICIONES_EPI)
            //  5: Tipo y zona                (tipo de muestra)
            //  6: N° de acceso               (n_reporte)
            //  7: ID del cliente de la muestra (sede / institución)
            //  8: Servicio                   (ubicación / sala)
            //  9: Fecha                      (fecha toma de muestra)
            // 10: Organismo                  (microorganismo)
            // 11: Cultivo                    (consecutivo de cultivo en la misma muestra)
            // 12: Fármacos sensibles
            // 13: Fármacos intermedios
            // 14: Fármacos resistentes
            // 15: Abreviaturas de los marcadores de resistencia
            $identificadorUnico = $this->limpiarValor($f['identificador_unico']);
            if (!$identificadorUnico) {
                $omitidos++;
                continue;
            }

            $datos = [
                'nombre'                 => $this->limpiarNombre($f['nombre']),
                'identificador_unico'    => $identificadorUnico,
                'fecha_nacimiento'       => $this->normalizarFecha($f['fecha_nacimiento']),
                'sexo'                   => $this->normalizarSexo($f['sexo']),
                // El código del laboratorio y la historia clínica del hospital
                // son dos cosas distintas y van a campos distintos. La
                // historia solo llega aquí si el archivo trae una columna
                // titulada "HISTORIA CLINICA"; lo normal es que la recupere
                // SERVINTE (ver App\Support\ResolucionServinte).
                'codigo_lis'             => $this->limpiarValor($f['codigo_lis'] ?? null),
                'id_historia'            => $this->limpiarValor($f['id_historia'] ?? null),
                // El tipo de muestra y el servicio llegan escritos de mil maneras:
                // se convierten al valor estandarizado si hay equivalencia, y si
                // no, entran tal cual y aparecen en Equivalencias > Pendientes.
                'tipo_muestra'           => Estandarizador::aplicar(
                                                Estandarizador::MUESTRA,
                                                $this->limpiarValor($f['tipo_muestra'])
                                            ),
                'n_reporte'              => $this->limpiarValor($f['n_reporte']),
                'sede'                   => $this->limpiarValor($f['sede']),
                'ubicacion'              => Estandarizador::aplicar(
                                                Estandarizador::SERVICIO,
                                                $this->limpiarValor($f['ubicacion'])
                                            ),
                'ubicacion_cruda'        => $this->limpiarValor($f['ubicacion']),
                'fecha_toma_muestra'     => $this->normalizarFecha($f['fecha_toma_muestra']),
                'microorganismo'         => $this->limpiarValor($f['microorganismo']),
                'cultivo_num'            => $this->limpiarValor($f['cultivo_num']),
                'sensibles'              => $this->limpiarValor($f['sensibles']),
                'intermedios'            => $this->limpiarValor($f['intermedios']),
                'resistentes'            => $this->limpiarValor($f['resistentes']),
                'marcadores_resistencia' => $this->limpiarValor($f['marcadores_resistencia']),
            ];

            // ── Datos complementarios (opcionales) ───────────────────────────
            // Solo se escriben los que vengan en el archivo; los ausentes quedan null.
            $comp = [
                'pais_origen'                => $this->limpiarValor($f['pais_origen']),
                'departamento'               => $this->limpiarValor($f['departamento']),
                'municipio'                  => $this->limpiarValor($f['municipio']),
                'diagnostico_ingreso'        => $this->limpiarValor($f['diagnostico_ingreso']),
                'asegurador'                 => $this->limpiarValor($f['asegurador']),
                'peso'                       => $this->limpiarValor($f['peso']),
                'fecha_ingreso_hosp'         => $this->normalizarFecha($f['fecha_ingreso_hosp']),
                'fecha_quirurgica_previa'    => $this->normalizarFecha($f['fecha_quirurgica_previa']),
                'categoria_quirurgica'       => $this->limpiarValor($f['categoria_quirurgica']),
                'egreso'                     => $this->limpiarValor($f['egreso']),
                'sitio'                      => Estandarizador::aplicar(
                                                    Estandarizador::SITIO,
                                                    $this->limpiarValor($f['sitio'])
                                                ),
                'tipo'                       => $this->limpiarValor($f['tipo']),
                'clasificacion'              => $this->limpiarValor($f['clasificacion']),
                'especialidad_cirugia'       => $this->limpiarValor($f['especialidad_cirugia']),
                'procedimiento_quirurgico'   => $this->limpiarValor($f['procedimiento_quirurgico']),
                'tiempo_quirurgico'          => $this->limpiarValor($f['tiempo_quirurgico']),
                'bano_quirurgico'            => $this->limpiarValor($f['bano_quirurgico']),
                'asepsia_quirurgica'         => $this->limpiarValor($f['asepsia_quirurgica']),
                'profilaxis'                 => $this->limpiarValor($f['profilaxis']),
                'antibioticos_usados'        => $this->limpiarValor($f['antibioticos_usados']),
                'asa_preoperatoria'          => $this->limpiarValor($f['asa_preoperatoria']),
                'tipo_cirugia'               => $this->limpiarValor($f['tipo_cirugia']),
                'clasificacion_cirugia'      => $this->limpiarValor($f['clasificacion_cirugia']),
                'puntaje_nnis'               => $this->limpiarValor($f['puntaje_nnis']),
                'revision_equipo'            => $this->limpiarValor($f['revision_equipo']),
                'interconsulta_infectologia' => $this->limpiarValor($f['interconsulta_infectologia']),
                'fecha_insercion'            => $this->normalizarFecha($f['fecha_insercion']),
                'fecha_retiro'               => $this->normalizarFecha($f['fecha_retiro']),
                'comentarios'                => $this->limpiarValor($f['comentarios']),
            ];
            // Derivados (igual que en la página)
            $comp['clasificacion_texto'] = $this->calcularClasificacionTexto($comp['tipo'], $comp['clasificacion'], $comp['sitio']);
            $comp['dias_entre_qx_e_infeccion'] = $this->calcularDiasQx($comp['fecha_quirurgica_previa'], $datos['fecha_toma_muestra']);
            // Solo agregar los que traen valor (no pisar con null si no vienen)
            $datos = array_merge($datos, array_filter($comp, fn ($v) => !is_null($v)));

            // Un mismo paciente aparece en muchas filas del archivo. Se resuelve
            // una sola vez por importación para no repetir SELECT + UPDATE.
            $clavePaciente = $datos['identificador_unico'];

            if (isset($cachePacientes[$clavePaciente])) {
                $paciente = $cachePacientes[$clavePaciente];
            } else {
                $paciente = $maestro->desdeMicrobiologia($datos);
                $cachePacientes[$clavePaciente] = $paciente;
            }

            // Clave única lógica: identificador + n_reporte + microorganismo + cultivo_num
            $registro = EpidemiologiaRegistro::firstOrNew([
                'identificador_unico' => $datos['identificador_unico'],
                'n_reporte'           => $datos['n_reporte'],
                'microorganismo'      => $datos['microorganismo'],
                'cultivo_num'         => $datos['cultivo_num'],
            ]);

            $payload = array_merge($datos, ['paciente_id' => $paciente->id]);

            // Integridad de datos (req. 1): CULTIVO / SENSIBLES / INTERMEDIOS /
            // RESISTENTES / MARCADORES se usan en PROA y NO se pueden perder.
            // Si el registro ya tiene valor y la fila entrante trae el campo vacío,
            // se conserva el valor existente (no se pisa con vacío).
            // id_historia y codigo_lis entran en la misma regla: la historia la
            // alimenta SERVINTE y no se puede perder porque una fila de micro
            // llegue sin ella.
            if ($registro->exists) {
                foreach (['cultivo_num', 'sensibles', 'intermedios', 'resistentes', 'marcadores_resistencia',
                          'id_historia', 'codigo_lis'] as $campo) {
                    $nuevo = $payload[$campo] ?? null;
                    if (($nuevo === null || $nuevo === '') && filled($registro->{$campo})) {
                        unset($payload[$campo]);
                    }
                }
            }

            // Lo que el maestro ya sabe del paciente (historia, tipo de
            // documento, asegurador, procedencia: casi todo de SERVINTE) llena
            // los campos que la muestra trae vacíos. Así una muestra nueva no
            // nace sin datos complementarios que la base ya conoce.
            $payload = \App\Support\ComplementosServinte::heredarDelPaciente($payload, $registro, $paciente);

            $registro->fill($payload)->save();

            if ($registro->wasRecentlyCreated) {
                $seguimientosCreados++;
            }

            $procesados++;

            } catch (\Throwable $e) {
                if (ImportadorProaTxt::esBloqueo($e)) {
                    throw $e;
                }
                $omitidos++;
                // Si el archivo trae encabezados se usa el mapa real; si no, las posiciones fijas.
                $avisos[] = 'Fila ' . ($numeroFila + 1) . ' — ' . $quien . ': '
                          . $this->motivoLegible($e, $mapa ?: self::POSICIONES_EPI);
                Log::warning('Epidemiología fila ' . ($numeroFila + 1) . ' (' . $quien . ') omitida: ' . $e->getMessage());
            }
        }

        return [
            'procesados'          => $procesados,
            'pacientesCreados'    => $maestro->creados(),
            'seguimientosCreados' => $seguimientosCreados,
            'omitidos'            => $omitidos,
            'pacientes'           => array_values(array_unique(array_map(fn ($p) => $p->id, $cachePacientes))),
            'avisos'              => array_merge($avisos, $maestro->avisos()),
        ];
    }

    /**
     * Convierte un índice de columna (0 = A) en su letra de Excel.
     */
    private function columnaExcel(int $indice): string
    {
        $letra = '';
        for ($n = $indice; $n >= 0; $n = intdiv($n, 26) - 1) {
            $letra = chr(65 + ($n % 26)) . $letra;
        }

        return $letra;
    }

    /**
     * Referencia legible a la columna del archivo de origen.
     * Devuelve cadena vacía si el campo no tiene una columna conocida.
     */
    private function referenciaColumna(string $campo, array $origen): string
    {
        if (!array_key_exists($campo, $origen) || !is_int($origen[$campo])) {
            return '';
        }

        return ' — columna ' . $this->columnaExcel($origen[$campo]) . ' del archivo';
    }

    /**
     * Etiqueta legible del paciente, para poder ubicar la fila en el archivo
     * de origen sin depender solo del número de línea.
     */
    private function etiquetaPaciente($nombre, $documento, $historia, $codigoLis = null): string
    {
        $nombre    = trim((string) $nombre);
        $documento = trim((string) $documento);
        $historia  = trim((string) $historia);
        $codigoLis = trim((string) $codigoLis);

        $identificadores = [];
        if ($documento !== '') {
            $identificadores[] = 'ID ' . $documento;
        }
        if ($historia !== '') {
            $identificadores[] = 'HC ' . $historia;
        }
        // Se rotula "LIS" y no "HC": es el código interno del laboratorio.
        // Antes el aviso decía «HC 130490» y confundía a quien importa,
        // porque ese número no es la historia clínica del hospital.
        if ($codigoLis !== '') {
            $identificadores[] = 'LIS ' . $codigoLis;
        }

        $partes = [];
        if ($nombre !== '') {
            $partes[] = $nombre;
        }
        if ($identificadores) {
            $partes[] = '(' . implode(' · ', $identificadores) . ')';
        }

        return $partes ? implode(' ', $partes) : 'paciente sin identificar';
    }

    /**
     * Traduce el error crudo de la base a algo accionable para quien importa.
     */
    private function motivoLegible(\Throwable $e, array $origen = []): string
    {
        $mensaje = $e->getMessage();

        if (preg_match("/Data too long for column '([^']+)'/", $mensaje, $m)) {
            return "el campo «{$m[1]}»" . $this->referenciaColumna($m[1], $origen)
                 . ' trae un valor más largo del permitido.';
        }

        if (preg_match("/Data truncated for column '([^']+)'/", $mensaje, $m)) {
            return "el campo «{$m[1]}»" . $this->referenciaColumna($m[1], $origen)
                 . ' trae un valor que no está entre las opciones válidas.';
        }

        if (preg_match("/Incorrect (date|datetime|integer) value: '([^']*)' for column (.+?) at row/", $mensaje, $m)) {
            // MySQL puede reportar `base`.`tabla`.`columna`; interesa el último tramo.
            $tramos = array_values(array_filter(preg_split('/[`\'.]+/', $m[3])));
            $campo  = $tramos ? end($tramos) : $m[3];

            return "el campo «{$campo}»" . $this->referenciaColumna($campo, $origen)
                 . " trae «{$m[2]}», que no es un valor de tipo {$m[1]} válido.";
        }

        if (preg_match("/Incorrect (date|datetime|integer) value: '([^']*)'/", $mensaje, $m)) {
            return "valor de tipo {$m[1]} inválido: «{$m[2]}».";
        }

        return \Illuminate\Support\Str::limit($mensaje, 160);
    }

    private function lineasValidas(string $contenido): array
    {
        // El «CSV (Macintosh)» de Excel separa las filas solo con \r: partido por
        // \n, el archivo entero queda como una sola fila. Se mira cuál se repite
        // más porque una celda puede traer un salto de línea adentro.
        $salto = preg_match_all('/\r(?!\n)/', $contenido) > substr_count($contenido, "\n") ? '/\r/' : '/\r?\n/';

        return array_values(array_filter(preg_split($salto, $contenido), fn($linea) => trim($linea) !== ''));
    }

    private function esEncabezado(array $campos): bool
    {
        $primero = mb_strtoupper((string) ($campos[0] ?? ''));
        return str_contains($primero, 'INFORMACI')         // "Información del paciente"
            || str_contains($primero, 'NOMBRE')
            || str_contains($primero, 'COD_EPISODIO');
    }

    private function limpiarValor(?string $valor): ?string
    {
        if ($valor === null) {
            return null;
        }
        $valor = trim($valor);
        return $valor === '' ? null : $valor;
    }

    private function limpiarNombre(?string $valor): ?string
    {
        if (!$valor) {
            return null;
        }
        // "ANGULO REINA LUIS ANGEL (16474122 - 26/11/1955)" → "ANGULO REINA LUIS ANGEL"
        $nombre = preg_replace('/\s*\([^)]*\)\s*$/u', '', $valor);
        $nombre = trim((string) $nombre);
        return $nombre === '' ? null : $nombre;
    }

    private function normalizarSexo(?string $valor): ?string
    {
        if (!$valor) {
            return null;
        }
        $v = mb_strtoupper(trim($valor));
        if (str_starts_with($v, 'M')) {
            return 'M';
        }
        if (str_starts_with($v, 'F')) {
            return 'F';
        }
        return $v;
    }

    private function normalizarFecha(?string $valor): ?string
    {
        if (empty($valor)) {
            return null;
        }

        try {
            return (new \DateTime(str_replace('/', '-', $valor)))->format('Y-m-d');
        } catch (\Throwable $e) {
            return null;
        }
    }

    /**
     * Clasificación en texto a partir de tipo + clasificación (+ sitio).
     * Misma lógica que EpidemiologiaController y la vista.
     */
    private function calcularClasificacionTexto(?string $tipo, ?string $clasificacion, ?string $sitio): ?string
    {
        if (!$tipo || !$clasificacion) {
            return null;
        }

        if ($tipo == '1') {
            return match ((string) $clasificacion) {
                '1' => 'Colonización Intrahospitalaria',
                '2' => 'Contaminado Intrahospitalaria',
                '3' => 'Infección',
                '4' => $sitio === '51. Infeccion Previa' ? 'Infección Previa'
                     : ($sitio === '52. No cumple criterios' ? 'No Cumple Criterios' : 'No aplica'),
                '5' => 'Infección sin Mios',
                '6' => 'Infección Polimicrobiano',
                '7' => 'Complicación',
                default => 'No aplica',
            };
        }
        if ($tipo == '2') {
            return match ((string) $clasificacion) {
                '1' => 'Colonización Extrahospitalaria',
                '2' => 'Contaminado Extrahospitalaria',
                '3' => 'Infección Extrahospitalaria',
                default => 'No aplica',
            };
        }
        return 'No aplica';
    }

    /**
     * Días entre la cirugía previa y la toma de muestra (puede ser negativo).
     * Recibe fechas ya normalizadas (Y-m-d).
     */
    private function calcularDiasQx(?string $fechaQx, ?string $fechaMuestra): ?int
    {
        if (!$fechaQx || !$fechaMuestra) {
            return null;
        }
        try {
            // Fórmula: (fecha toma de muestra) - (fecha quirúrgica previa), en días.
            $m = (new \DateTime($fechaMuestra))->setTime(0, 0, 0);
            $q = (new \DateTime($fechaQx))->setTime(0, 0, 0);
            return (int) round(($m->getTimestamp() - $q->getTimestamp()) / 86400);
        } catch (\Throwable $e) {
            return null;
        }
    }
}
