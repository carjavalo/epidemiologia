<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/**
 * Caso de microorganismo: agrupa las muestras/cultivos de un mismo germen en
 * un paciente y guarda los datos complementarios (todo lo que en el formulario
 * va después del campo Marcadores).
 *
 * Un paciente puede tener VARIOS casos del mismo microorganismo (por ejemplo
 * una colonización previa y una reinfección posterior); por eso la agrupación
 * no es única por (paciente, microorganismo) y la usuaria puede separarlos con
 * los checkboxes del formulario.
 */
class CasoMicroorganismo extends Model
{
    protected $table = 'casos_microorganismo';

    public const ORIGEN_AUTOMATICO = 'automatico';
    public const ORIGEN_MANUAL     = 'manual';

    /**
     * Campos complementarios que vive en el caso (no en la muestra).
     * Es la lista canónica: la usan el formulario, el agrupador y la migración.
     */
    public const CAMPOS_COMPLEMENTARIOS = [
        'tipo_id',
        'pais_origen', 'departamento', 'municipio',
        'diagnostico_ingreso', 'asegurador', 'peso', 'fecha_ingreso_hosp',
        'fecha_quirurgica_previa', 'categoria_quirurgica', 'egreso', 'egreso_fuente',
        'sitio', 'tipo', 'clasificacion', 'clasificacion_texto',
        'especialidad_cirugia', 'procedimiento_quirurgico', 'tiempo_quirurgico',
        'bano_quirurgico', 'asepsia_quirurgica', 'profilaxis',
        'antibioticos_usados', 'asa_preoperatoria', 'tipo_cirugia',
        'clasificacion_cirugia', 'puntaje_nnis', 'revision_equipo',
        'interconsulta_infectologia',
        'fecha_dx_infeccion', 'dias_estancia_previos_infeccion',
        'dispositivo_notificacion', 'es_iso', 'duda', 'estado', 'modificado', 'fecha_reporte_hospital_seguro',
        'fecha_insercion', 'fecha_retiro', 'comentarios',
    ];

    /**
     * Campos que solo tienen sentido juntos: no se arma uno con partes de
     * muestras que se contradicen.
     */
    private const CAMPOS_CONJUNTOS = [
        ['tipo', 'clasificacion', 'clasificacion_texto'],
        ['egreso', 'egreso_fuente'],
        ['pais_origen', 'departamento', 'municipio'],
    ];

    /** Los llena el sistema al guardar; no se avisa si difieren. */
    private const CAMPOS_CALCULADOS = ['clasificacion_texto', 'egreso_fuente', 'dias_estancia_previos_infeccion'];

    /** Nombres en pantalla de los campos cuyo nombre no se entiende solo. */
    private const ETIQUETAS = [
        'tipo_id' => 'Tipo de documento', 'pais_origen' => 'País de origen',
        'diagnostico_ingreso' => 'Diagnóstico de ingreso', 'fecha_ingreso_hosp' => 'Fecha de ingreso',
        'fecha_quirurgica_previa' => 'Fecha quirúrgica previa', 'categoria_quirurgica' => 'Categoría quirúrgica',
        'clasificacion' => 'Clasificación', 'especialidad_cirugia' => 'Especialidad de la cirugía',
        'procedimiento_quirurgico' => 'Procedimiento quirúrgico', 'tiempo_quirurgico' => 'Tiempo quirúrgico',
        'bano_quirurgico' => 'Baño quirúrgico', 'asepsia_quirurgica' => 'Asepsia quirúrgica',
        'antibioticos_usados' => 'Antibióticos usados', 'asa_preoperatoria' => 'ASA preoperatoria',
        'tipo_cirugia' => 'Tipo de cirugía', 'clasificacion_cirugia' => 'Clasificación de la cirugía',
        'puntaje_nnis' => 'Puntaje NNIS', 'revision_equipo' => 'Revisión del equipo',
        'interconsulta_infectologia' => 'Interconsulta a infectología',
        'fecha_dx_infeccion' => 'Fecha de diagnóstico de la infección',
        'dispositivo_notificacion' => 'Dispositivo de notificación', 'es_iso' => 'ISO',
        'fecha_reporte_hospital_seguro' => 'Fecha de reporte a Hospital Seguro',
        'fecha_insercion' => 'Fecha de inserción', 'fecha_retiro' => 'Fecha de retiro',
    ];

    protected $fillable = [
        'paciente_id', 'microorganismo', 'microorganismo_norm', 'origen',
        'tipo_id',
        'pais_origen', 'departamento', 'municipio',
        'diagnostico_ingreso', 'asegurador', 'peso', 'fecha_ingreso_hosp',
        'fecha_quirurgica_previa', 'categoria_quirurgica', 'egreso', 'egreso_fuente',
        'sitio', 'tipo', 'clasificacion', 'clasificacion_texto',
        'especialidad_cirugia', 'procedimiento_quirurgico', 'tiempo_quirurgico',
        'bano_quirurgico', 'asepsia_quirurgica', 'profilaxis',
        'antibioticos_usados', 'asa_preoperatoria', 'tipo_cirugia',
        'clasificacion_cirugia', 'puntaje_nnis', 'revision_equipo',
        'interconsulta_infectologia',
        'fecha_dx_infeccion', 'dias_estancia_previos_infeccion',
        'dispositivo_notificacion', 'es_iso', 'duda', 'estado', 'modificado', 'fecha_reporte_hospital_seguro',
        'fecha_insercion', 'fecha_retiro', 'comentarios',
        'edicion_bloqueada', 'creado_por',
    ];

    protected $casts = [
        'fecha_ingreso_hosp'      => 'date',
        'fecha_quirurgica_previa' => 'date',
        'fecha_dx_infeccion'      => 'date',
        'fecha_insercion'         => 'date',
        'fecha_retiro'            => 'date',
        'fecha_reporte_hospital_seguro' => 'date',
        'peso'                    => 'decimal:2',
        'edicion_bloqueada'       => 'boolean',
    ];

    /**
     * Clave de agrupación automática a partir del nombre del microorganismo.
     */
    public static function normalizar(?string $microorganismo): string
    {
        return mb_strtoupper(trim((string) $microorganismo), 'UTF-8');
    }

    /**
     * Bloque de pantalla al que pertenece una muestra dentro de su paciente: su caso
     * o, si no tiene, el servicio y el microorganismo.
     */
    public static function claveBloque(EpidemiologiaRegistro $muestra): string
    {
        return $muestra->caso_id
            ? 'caso-' . $muestra->caso_id
            : $muestra->ubicacion . '|' . self::normalizar($muestra->microorganismo);
    }

    public function paciente()
    {
        return $this->belongsTo(Paciente::class, 'paciente_id');
    }

    /**
     * Muestras/cultivos que componen el caso (las secciones "Registro #n").
     */
    public function muestras()
    {
        return $this->hasMany(EpidemiologiaRegistro::class, 'caso_id');
    }

    public function creador()
    {
        return $this->belongsTo(User::class, 'creado_por');
    }

    /**
     * Datos complementarios del caso a partir de sus muestras: lo que muestra el
     * formulario y lo que hereda el caso al agrupar.
     *
     * Manda lo ya diligenciado (`registrado`) y, dentro de eso, el orden en que
     * llegan las muestras. Los huecos se completan con las demás; así una muestra
     * nueva y vacía no deja en blanco lo que ya se había registrado en otra.
     *
     * @param  iterable<EpidemiologiaRegistro>  $muestras
     * @return array<string, mixed> campo => valor tal como está en la base
     */
    public static function consolidar(iterable $muestras): array
    {
        [$registradas, $pendientes] = collect($muestras)->partition(fn ($m) => (bool) $m->registrado);
        $orden = $registradas->concat($pendientes);

        $datos = array_fill_keys(self::CAMPOS_COMPLEMENTARIOS, null);

        $sueltos = array_diff(self::CAMPOS_COMPLEMENTARIOS, array_merge(...self::CAMPOS_CONJUNTOS));
        foreach (array_merge(self::CAMPOS_CONJUNTOS, array_map(fn ($c) => [$c], $sueltos)) as $campos) {
            $elegidos = [];
            foreach ($orden as $muestra) {
                $valores = array_filter(
                    array_intersect_key($muestra->getAttributes(), array_flip($campos)),
                    fn ($v) => trim((string) $v) !== ''
                );
                // Solo completa si no contradice lo que ya se tomó.
                if (array_intersect_key($valores, $elegidos) == array_intersect_key($elegidos, $valores)) {
                    $elegidos += $valores;
                }
            }
            $datos = array_merge($datos, $elegidos);
        }

        return $datos;
    }

    /**
     * Datos en los que las muestras ya diligenciadas no coinciden. Al guardar el
     * caso queda un solo valor para todas, así que se avisa antes.
     *
     * @param  iterable<EpidemiologiaRegistro>  $muestras
     * @return array<string, string[]> etiqueta => valores, primero el que se muestra
     */
    public static function diferencias(iterable $muestras): array
    {
        $registradas = collect($muestras)->filter(fn ($m) => (bool) $m->registrado);
        $diferencias = [];

        foreach (self::CAMPOS_COMPLEMENTARIOS as $campo) {
            if (in_array($campo, self::CAMPOS_CALCULADOS, true)) {
                continue;
            }
            $valores = $registradas
                // El ingreso y la EPS de cada hospitalización sí pueden ser distintos.
                ->reject(fn ($m) => $m->loPusoElCruce($campo))
                ->map(function ($m) use ($campo) {
                    $valor = $m->{$campo};

                    return $valor instanceof \DateTimeInterface ? $valor->format('d/m/Y') : trim((string) $valor);
                })
                ->filter(fn ($v) => $v !== '')
                ->unique()
                ->values();

            if ($valores->count() > 1) {
                $diferencias[self::etiqueta($campo)] = $valores->all();
            }
        }

        return $diferencias;
    }

    /** Nombre en pantalla de un campo. */
    public static function etiqueta(string $campo): string
    {
        return self::ETIQUETAS[$campo] ?? ucfirst(str_replace('_', ' ', $campo));
    }

    /**
     * Un caso agrupado a mano deja de ser candidato para el importador.
     */
    public function esManual(): bool
    {
        return $this->origen === self::ORIGEN_MANUAL;
    }
}
