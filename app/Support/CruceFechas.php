<?php

namespace App\Support;

use App\Models\EpidemiologiaRegistro;
use App\Models\Procedimiento;
use Carbon\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * Dice qué muestras de microbiología y qué órdenes de PROA son de la misma
 * hospitalización. Compartir el documento no basta: el mismo paciente vuelve
 * meses después y sus muestras de entonces no tienen que ver con el
 * antibiótico de ahora.
 *
 * LA REGLA
 * Una hospitalización es un paciente y su fecha de ingreso, que viene en cada
 * orden. Una muestra es de esa hospitalización si se tomó desde DIAS_ANTES del
 * ingreso hasta DIAS_DESPUES de la última orden conocida. Si le sirven dos,
 * gana la de ingreso más reciente.
 *
 * DE DÓNDE SALEN LOS DÍAS
 * Se midió con los 993 pacientes que estaban en las dos bases, comparando
 * contra el ingreso que anota Epidemiología: con 1 y 30 acierta el 94,7 % de
 * las veces que une y encuentra el 90,8 % de las que debía. Con 7 días después
 * encuentra solo el 75 %; con más de 30 empieza a unir reingresos. Si
 * Epidemiología prefiere otro margen, se cambia aquí.
 *
 * La regla dice «misma hospitalización», no «este antibiótico trata este
 * microorganismo»: eso lo decide quien diligencia.
 */
class CruceFechas
{
    public const DIAS_ANTES = 1;

    public const DIAS_DESPUES = 30;

    /** Lo que una muestra recibe de la hospitalización en que se tomó. */
    public const COMPLETA = ['asegurador', 'fecha_ingreso_hosp'];

    /**
     * Hospitalizaciones de un paciente según sus órdenes, de la más reciente a
     * la más antigua. Una orden sin ingreso, o con un ingreso posterior a sus
     * órdenes (error de digitación), no dice a qué hospitalización pertenece.
     *
     * @param  iterable<object>  $dosis  con F_Ingreso, Fec_Sumistro y Nom_Eps
     * @return array<string, array{ingreso: Carbon, ultima: Carbon, eps: ?string}>  por fecha de ingreso
     */
    public static function hospitalizaciones(iterable $dosis): array
    {
        $lista = [];

        foreach ($dosis as $d) {
            $clave = self::claveDe($d);
            if ($clave === null) {
                continue;
            }

            $fecha = $d->Fec_Sumistro ? Carbon::parse($d->Fec_Sumistro)->startOfDay() : null;
            // Una orden del futuro (año 2028) es un error de digitación.
            $fecha = $fecha?->isFuture() ? null : $fecha;
            $lista[$clave] ??= ['ingreso' => Carbon::parse($clave), 'ultima' => null, 'eps' => null];

            if ($fecha !== null && ($lista[$clave]['ultima'] === null || $fecha->gte($lista[$clave]['ultima']))) {
                $lista[$clave]['ultima'] = $fecha;
                $lista[$clave]['eps'] = $d->Nom_Eps ?: $lista[$clave]['eps'];
            }
        }

        $lista = array_filter($lista, fn ($h) => $h['ultima'] !== null && $h['ultima']->gte($h['ingreso']));
        krsort($lista);

        return $lista;
    }

    /** Hospitalización a la que pertenece una orden, por su fecha de ingreso. */
    public static function claveDe(object $dosis): ?string
    {
        if (! $dosis->F_Ingreso) {
            return null;
        }

        $ingreso = Carbon::parse($dosis->F_Ingreso);

        // El Excel anterior traía ingresos del año 0205 o 1024.
        return $ingreso->year >= 2000 ? $ingreso->format('Y-m-d') : null;
    }

    /**
     * Hospitalización en la que se tomó una muestra, o null si ninguna calza.
     *
     * @param  array<string, array{ingreso: Carbon, ultima: Carbon, eps: ?string}>  $hospitalizaciones
     */
    public static function deMuestra(mixed $fechaToma, array $hospitalizaciones): ?string
    {
        if (! $fechaToma) {
            return null;
        }

        $toma = Carbon::parse($fechaToma)->startOfDay();

        foreach ($hospitalizaciones as $clave => $h) {
            if ($toma->gte($h['ingreso']->copy()->subDays(self::DIAS_ANTES))
                && $toma->lte($h['ultima']->copy()->addDays(self::DIAS_DESPUES))) {
                return $clave;
            }
        }

        return null;
    }

    /**
     * La muestra de la misma hospitalización que una orden, la de fecha más
     * cercana. Null si no hay ninguna.
     *
     * @param  Collection<int, EpidemiologiaRegistro>  $muestras  del paciente, la más reciente primero
     * @param  array  $hospitalizaciones  del paciente
     */
    public static function muestraDe(Procedimiento $dosis, Collection $muestras, array $hospitalizaciones): ?EpidemiologiaRegistro
    {
        $clave = self::claveDe($dosis);
        if ($clave === null) {
            return null;
        }

        $fecha = Carbon::parse($dosis->Fec_Sumistro ?: $clave)->startOfDay();

        return $muestras->filter(fn ($m) => self::deMuestra($m->fecha_toma_muestra, $hospitalizaciones) === $clave)
            ->sortBy(fn ($m) => abs($fecha->diffInDays($m->fecha_toma_muestra)))
            ->first();
    }

    /**
     * @param  int[]  $pacientes
     * @return array<int, array>  hospitalizaciones de cada uno
     */
    public static function dePacientes(array $pacientes): array
    {
        return self::dosisDe($pacientes)->map(fn ($dosis) => self::hospitalizaciones($dosis))->all();
    }

    /**
     * Completa las muestras de esos pacientes con lo que se sabe de ellos y de
     * la hospitalización en que se tomaron. Lo que escribió una persona o trajo
     * el archivo del laboratorio no se toca.
     *
     * Se llama después de importar cualquiera de las dos bases. Como los
     * archivos llegan en cualquier orden, la hospitalización correcta puede
     * conocerse después: por eso cada muestra anota en `cruce_datos` lo que le
     * puso el cruce, y mientras siga igual se corrige, o se retira si ya nada lo
     * respalda (se borró el lote). Sin esa nota, un reingreso dejaba la muestra
     * con la fecha de la hospitalización anterior.
     *
     * @param  int[]  $pacientes
     * @return array{completadas: int, relacionadas: int, pacientes: int}  muestras que recibieron
     *         algún dato, muestras con PROA en la misma hospitalización y sus pacientes
     */
    public static function completarMuestras(array $pacientes): array
    {
        $r = ['completadas' => 0, 'relacionadas' => 0, 'pacientes' => 0];

        foreach (array_chunk(array_unique($pacientes), 500) as $ids) {
            $deCada = self::dePacientes($ids);
            $conProa = [];

            $muestras = EpidemiologiaRegistro::whereIn('paciente_id', $ids)
                ->with('paciente')->orderByDesc('fecha_toma_muestra')->orderBy('id')->get();

            foreach ($muestras->groupBy('paciente_id') as $pacienteId => $suyas) {
                $hospitalizaciones = $deCada[$pacienteId] ?? [];

                foreach ($suyas as $m) {
                    $clave = self::deMuestra($m->fecha_toma_muestra, $hospitalizaciones);
                    if ($clave !== null) {
                        $r['relacionadas']++;
                        $conProa[$pacienteId] = true;
                    }

                    $r['completadas'] += (int) self::completar($m, $clave, $hospitalizaciones[$clave]['eps'] ?? null);
                }
            }

            $r['pacientes'] += count($conProa);
        }

        return $r;
    }

    /** @return bool  si cambió algo en la muestra */
    private static function completar(EpidemiologiaRegistro $m, ?string $ingreso, ?string $eps): bool
    {
        $cambios = ComplementosServinte::heredarDelPaciente([], $m, $m->paciente);
        $nota = $m->cruce_datos ?? [];

        // Sin la EPS de la hospitalización sirve la del paciente, salvo que sea la
        // de otra hospitalización.
        $eps = $eps ?: (MaestroPacientes::aseguradorEsDeProa($m->paciente) ? null : ($m->paciente->asegurador ?: null));

        foreach (array_combine(self::COMPLETA, [$eps, $ingreso]) as $campo => $nuevo) {
            $actual = $m->{$campo} instanceof \DateTimeInterface
                ? $m->{$campo}->format('Y-m-d')
                : (trim((string) $m->{$campo}) ?: null);
            $puesto = $nota[$campo] ?? null;

            // Vacío, pero con nota: una persona quitó lo que puso el cruce. No se
            // vuelve a poner lo mismo, solo un dato distinto.
            $sePuede = $actual === $puesto || ($actual === null && $nuevo !== null && $nuevo !== $puesto);
            if (! $sePuede || $nuevo === $actual) {
                continue;
            }

            $cambios[$campo] = $nuevo;
            $nota[$campo] = $nuevo;
        }

        // Los días de estancia previos a la infección salen de la fecha de ingreso.
        if (array_key_exists('fecha_ingreso_hosp', $cambios) && $m->fecha_dx_infeccion) {
            $cambios['dias_estancia_previos_infeccion'] = $cambios['fecha_ingreso_hosp'] === null ? null
                : (int) Carbon::parse($cambios['fecha_ingreso_hosp'])->diffInDays($m->fecha_dx_infeccion, false);
        }

        if ($cambios === []) {
            return false;
        }

        $nota = array_filter($nota, fn ($v) => $v !== null);
        ksort($nota);
        $m->fill($cambios);
        $m->cruce_datos = $nota ?: null;
        $m->save();

        return true;
    }

    /** @return Collection<int, Collection<int, object>> órdenes de antibiótico por paciente */
    private static function dosisDe(array $pacientes): Collection
    {
        return DB::table('deta_procedimientos')->whereIn('paciente_id', $pacientes)
            ->where('es_antimicrobiano', true)
            ->get(['paciente_id', 'F_Ingreso', 'Fec_Sumistro', 'Nom_Eps'])
            ->groupBy('paciente_id');
    }
}
