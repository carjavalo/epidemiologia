<?php

namespace App\Support;

use App\Models\Servicio;
use App\Models\ServicioGrupo;
use Illuminate\Support\Facades\DB;

/**
 * Grupos de clasificación de servicios (UCI adulto, UCI pediátrica…) con el
 * color con que se distinguen en Registros.
 *
 * Los grupos y sus colores se administran en el CRUD de servicios; esta clase
 * solo trae la clasificación inicial que pidió el comité y sabe a qué grupo
 * pertenece una ubicación tal como llega en los datos.
 */
class GruposServicio
{
    /**
     * Clasificación inicial: [grupo, color, servicios].
     *
     * Dos llegaron sin nombre a propósito: esos servicios no tienen un grupo
     * definido, solo comparten color. Van con null; no ponerles un nombre.
     */
    public const INICIALES = [
        ['UCI ADULTO', '#FFF2CC', [
            'UCI 2', 'UCI 3', 'UCI 4', 'UCI 5', 'UCI Neurocirugía',
            'UCI Coronario / UCI Cardio', 'UCI Trasplantes', 'UCI Critico QX',
            'Unidad de Quemados (UCI)',
        ]],
        ['UCI PEDIATRICA', '#B6D7A8', [
            'Recien Nacido / Cirena', 'CIPAF',
        ]],
        [null, '#C27BA0', [
            'Sala de Recién Nacidos UCIM', 'CIPAF UCIM',
        ]],
        [null, '#EAD1DC', [
            'Pediatría Urgencias', 'Pediatría General', 'Anhelo de Vida', 'Ana Frank',
            'UCEP', 'Hematoncologia Pediatrico',
        ]],
        ['HOSPITALIZACION ADULTO', '#CCCCCC', [
            'UCIM ADULTO', 'Médica Hombres', 'Médica Mujeres', 'Cirugía Hombres',
            'Cirugía Mujeres', 'Sala de Neurocirugía', 'Sala de Ortopedia',
            'Unidad de Salud Mental', 'UCE', 'Unidad de Quemados',
            'Trasplantes hospitalizacion', 'Puerperio', 'ARO (Alto Riesgo Obstétrico)',
            'Hematoncologia Adulto',
        ]],
        ['CONSULTORIOS CARTAGO', '#65A2DD', [
            'Consultorios Urgencias CARTAGO', 'Criticos Urgencias CARTAGO',
            'Observacion Hombres CARTAGO', 'Observacion Mujeres CARTAGO',
            'Observacion pediatria CARTAGO', 'Sala de Partos CARTAGO',
        ]],
    ];

    /** Nombres de la lista que en el catálogo están escritos de otra forma. */
    private const ALIAS = [
        'UCEP' => 'UCEP (Unidad Cuidado Especial Pediátrico)',
    ];

    /**
     * Crea los grupos que falten y asigna los servicios que aún no tienen
     * grupo. Si un servicio de la lista no existe en el catálogo, se crea.
     * No toca grupos ni asignaciones que ya existan: se puede correr de nuevo.
     *
     * @return array{grupos:int, asignados:int, creados:array<int,string>}
     */
    public static function sembrar(): array
    {
        $resumen = ['grupos' => 0, 'asignados' => 0, 'creados' => []];

        DB::transaction(function () use (&$resumen) {
            $porClave = Servicio::all()->keyBy(fn (Servicio $s) => Estandarizador::clave($s->nombre));
            $orden = 0;

            foreach (self::INICIALES as [$nombre, $color, $servicios]) {
                // El que no tiene nombre se reconoce por su color.
                $grupo = ServicioGrupo::firstOrCreate(
                    $nombre !== null ? ['nombre' => $nombre] : ['color' => $color],
                    ['nombre' => $nombre, 'color' => $color, 'orden' => ++$orden]
                );

                if ($grupo->wasRecentlyCreated) {
                    $resumen['grupos']++;
                }

                foreach ($servicios as $servicioNombre) {
                    // Primero como está escrito en el catálogo (alias), luego tal cual.
                    $clave = Estandarizador::clave($servicioNombre);
                    $servicio = $porClave[Estandarizador::clave(self::ALIAS[$servicioNombre] ?? '')] ?? $porClave[$clave] ?? null;

                    if ($servicio === null) {
                        $servicio = Servicio::create(['nombre' => $servicioNombre]);
                        $porClave[$clave] = $servicio;
                        $resumen['creados'][] = $servicioNombre;
                    }

                    if ($servicio->grupo_id === null) {
                        $servicio->grupo_id = $grupo->id;
                        $servicio->save();
                        $resumen['asignados']++;
                    }
                }
            }
        });

        return $resumen;
    }

    /**
     * Grupo de cada ubicación, tal como viene escrita en seguimiento
     * microbiológico. Primero por nombre exacto del catálogo; si no, por la
     * equivalencia que la estandariza.
     *
     * @param  iterable<string>  $ubicaciones
     * @return array<string, ServicioGrupo>  ubicación => grupo (solo las que tienen)
     */
    public static function deUbicaciones(iterable $ubicaciones): array
    {
        $servicios = Servicio::with('grupo')->whereNotNull('grupo_id')->get()
            ->keyBy(fn (Servicio $s) => Estandarizador::clave($s->nombre));

        if ($servicios->isEmpty()) {
            return [];
        }

        $resultado = [];
        foreach ($ubicaciones as $ubicacion) {
            $ubicacion = (string) $ubicacion;
            $servicio = $servicios[Estandarizador::clave($ubicacion)] ?? null;

            if ($servicio === null) {
                $valor = Estandarizador::estandarizar(Estandarizador::SERVICIO, $ubicacion);
                $servicio = $valor !== null ? ($servicios[Estandarizador::clave($valor)] ?? null) : null;
            }

            if ($servicio?->grupo) {
                $resultado[$ubicacion] = $servicio->grupo;
            }
        }

        return $resultado;
    }
}
