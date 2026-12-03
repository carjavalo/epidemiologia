<?php

namespace App\Console\Commands;

use App\Models\Actividad;
use App\Support\ComplementosServinte;
use Illuminate\Console\Command;

/**
 * Cara de consola de App\Support\ComplementosServinte: usa el extracto de
 * SERVINTE ya cargado para llenar los datos complementarios de los pacientes
 * y crear los que no existen.
 *
 * Simula por defecto, igual que servintec:aplicar-hc, porque toca datos del
 * equipo. La pagina de importar hace lo mismo sola despues de cada cargue.
 *
 *   php artisan servintec:importar "ruta/datos1001-1016.xlsx"
 *   php artisan servintec:complementar            (simula)
 *   php artisan servintec:complementar --aplicar  (escribe)
 */
class ComplementarServintec extends Command
{
    protected $signature = 'servintec:complementar
                            {--aplicar : Escribir de verdad (sin esto solo simula)}';

    protected $description = 'Llena los datos complementarios de los pacientes desde Servinte y crea los pacientes nuevos';

    public function handle(): int
    {
        $aplicar = (bool) $this->option('aplicar');

        $this->line('');
        $this->line('  <fg=cyan>Modo:</> '.($aplicar
            ? '<fg=green>APLICAR</> (escribe en la base)'
            : '<fg=yellow>SIMULACION</> (no escribe nada)'));
        $this->line('');

        $r = ComplementosServinte::aplicar(! $aplicar, fn (string $m) => $this->line('  '.$m));

        if (! $r['ok']) {
            foreach ($r['avisos'] as $aviso) {
                $this->error('  '.$aviso);
            }
            $this->line('  Corre primero: php artisan servintec:importar "ruta/al.xlsx"');

            return self::FAILURE;
        }

        $this->line('');
        $this->line('  <fg=cyan>Extracto cortado al:</> '.$r['corte']);
        $this->table(['Pacientes', ''], [
            ['documentos distintos en Servinte',          $this->n($r['documentos'])],
            ['ya estaban en la base',                     $this->n($r['existentes'])],
            ['  de esos, recibieron algun dato',          $this->n($r['complementados'])],
            ['  historia clinica recuperada',             $this->n($r['historias'])],
            ['  historia distinta (no se toco)',          $this->n($r['conflictos_historia'])],
            [$aplicar ? 'NUEVOS, creados' : 'NUEVOS, se crearian', $this->n($r['nuevos'])],
            ['documento con varias historias (sin HC)',   $this->n($r['historias_ambiguas'])],
        ]);

        if ($r['campos_pacientes'] !== []) {
            $this->line('  <options=bold>Campos llenados en pacientes existentes</>');
            foreach ($r['campos_pacientes'] as $campo => $n) {
                $this->line('     '.str_pad($campo, 22).$this->n($n));
            }
            $this->line('');
        }

        $this->line('  <options=bold>Muestras (seguimiento_microbiologico)</>: '
            .$this->n($r['seguimientos']).' registro(s) con algun campo vacio llenado');
        foreach ($r['campos_seguimientos'] as $campo => $n) {
            $this->line('     '.str_pad($campo, 22).$this->n($n));
        }
        $this->line('  <options=bold>Casos de microorganismo</>: '.$this->n($r['casos']).' registro(s)');
        $this->line('');

        foreach ($r['avisos'] as $aviso) {
            $this->warn('  '.$aviso);
        }
        $this->line('');

        if (! $aplicar) {
            $this->line('  <fg=yellow>Simulacion:</> no se escribio nada. Para aplicar:');
            $this->line('  <fg=cyan>php artisan servintec:complementar --aplicar</>');
        } else {
            // Trazabilidad: el cargue por consola tambien queda en la bitacora
            // que ven los administradores en el tablero.
            Actividad::registrar([
                'tipo'             => 'importacion',
                'accion'           => 'importar',
                'descripcion'      => 'Complemento pacientes desde Servinte (corte '.$r['corte'].'): '
                    .$r['complementados'].' existente(s) completado(s), '
                    .$r['nuevos'].' paciente(s) nuevo(s), '
                    .$r['seguimientos'].' muestra(s) con datos complementarios.',
                'referencia_tabla' => 'pacientes',
            ]);

            $this->line('  <fg=green>Aplicado.</>');
        }

        $this->line('');

        return self::SUCCESS;
    }

    private function n(int $v): string
    {
        return number_format($v, 0, ',', '.');
    }
}
