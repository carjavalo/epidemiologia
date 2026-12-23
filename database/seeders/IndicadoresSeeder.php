<?php

namespace Database\Seeders;

use App\Models\IndicadorCapacidad;
use App\Models\IndicadorSala;
use App\Models\IndicadorServicio;
use App\Support\Estandarizador;
use Illuminate\Database\Seeder;

/**
 * Catálogo base del módulo de indicadores, tomado de la hoja «DIAS CAMA
 * OCUPADA_CAMA DISPONIBLE_2026»:
 *
 *   indicadores_salas.csv      las 55 filas con su sede, orden y grupos de totales
 *   indicadores_capacidad.csv  las columnas «capa_inst» convertidas en vigencias
 *   indicadores_mapeo.csv      servicios de la app con otro nombre que su sala
 *
 * Cada sala queda además asignada al servicio que se llama igual.
 *
 * Es aditivo e idempotente: no toca lo que ya exista, así que se puede volver a
 * correr sin deshacer cambios hechos desde la pantalla de configuración.
 *
 *   php artisan db:seed --class=IndicadoresSeeder --force
 */
class IndicadoresSeeder extends Seeder
{
    public function run(): void
    {
        $salas = [];

        foreach ($this->csv('indicadores_salas.csv') as $f) {
            $sala = IndicadorSala::firstOrCreate(
                ['nombre' => $f['nombre']],
                [
                    'sede'             => $f['sede'],
                    'orden'            => (int) $f['orden'],
                    'grupos'           => array_values(array_filter(explode('|', $f['grupos']))),
                    'usa_dispositivos' => $f['dispositivos'] === 'si',
                    'activo'           => true,
                ]
            );
            $salas[$sala->nombre] = $sala;
            $this->mapear($sala->nombre, $sala->id);
        }

        foreach ($this->csv('indicadores_capacidad.csv') as $f) {
            if (! isset($salas[$f['sala']])) {
                continue;
            }
            IndicadorCapacidad::firstOrCreate(
                ['sala_id' => $salas[$f['sala']]->id, 'vigente_desde' => $f['vigente_desde']],
                ['camas' => (int) $f['camas']]
            );
        }

        foreach ($this->csv('indicadores_mapeo.csv') as $f) {
            if (isset($salas[$f['sala']])) {
                $this->mapear($f['servicio'], $salas[$f['sala']]->id);
            }
        }
    }

    private function mapear(string $servicio, int $salaId): void
    {
        $clave = Estandarizador::clave($servicio);

        if ($clave !== '') {
            IndicadorServicio::firstOrCreate(['clave' => $clave], ['servicio' => $servicio, 'sala_id' => $salaId]);
        }
    }

    /** @return array<int, array<string, string>> */
    private function csv(string $archivo): array
    {
        $ruta = database_path('data/' . $archivo);
        $filas = [];

        if (! is_file($ruta) || ($h = fopen($ruta, 'r')) === false) {
            return $filas;
        }

        $cabecera = fgetcsv($h);
        while (($f = fgetcsv($h)) !== false) {
            if (count($f) === count($cabecera)) {
                $filas[] = array_combine($cabecera, array_map('trim', $f));
            }
        }
        fclose($h);

        return $filas;
    }
}
