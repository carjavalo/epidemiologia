<?php

namespace App\Console\Commands;

use App\Support\ResolucionServinte;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;

/**
 * Escribe en pacientes.id_historia la historia clinica real recuperada del
 * extracto de SERVINTE.
 *
 * Simula por defecto: hay que pasar --aplicar para que escriba. Es la misma
 * regla que usa `estandarizar:registros`, porque toca datos del equipo.
 *
 * Reglas:
 *   - si el paciente no tiene historia, se le pone la de SERVINTE
 *   - si ya tiene la misma, no se hace nada
 *   - si ya tiene OTRA, NO se pisa: se reporta como conflicto y se necesita
 *     --forzar para sobrescribirla
 *   - si el documento esta duplicado en SERVINTE (dos historias distintas),
 *     no se elige ninguna: lo decide una persona
 *
 * Esto NO depende de las fechas del extracto. Por eso funciona aunque el
 * anclaje por episodio este en cero: la identidad solo necesita el documento.
 */
class AplicarHistoriaServintec extends Command
{
    protected $signature = 'servintec:aplicar-hc
                            {--aplicar : Escribir de verdad (sin esto solo simula)}
                            {--forzar : Sobrescribir una historia que ya existe y no coincide}';

    protected $description = 'Recupera la historia clinica real desde Servinte y la escribe en los pacientes';

    public function handle(): int
    {
        $resolvedor = new ResolucionServinte(precargar: true);

        if (! $resolvedor->hayExtracto()) {
            $this->error('No hay un extracto de Servinte cargado.');
            $this->line('  Corre primero: php artisan servintec:importar "ruta/al.xlsx"');

            return self::FAILURE;
        }

        $aplicar = (bool) $this->option('aplicar');
        $forzar  = (bool) $this->option('forzar');

        $this->line('');
        $this->line('  <fg=cyan>Extracto:</> carga #'.$resolvedor->cargaId().', cortado al '.$resolvedor->corte());
        $this->line('  <fg=cyan>Modo:</>     '.($aplicar
            ? '<fg=green>APLICAR</> (escribe en la base)'
            : '<fg=yellow>SIMULACION</> (no escribe nada)'));

        if ($forzar) {
            $this->line('  <fg=red>--forzar:</> se sobrescriben las historias que no coinciden.');
        }

        $this->line('');

        $n = [
            'revisados'     => 0,
            'sin_documento' => 0,
            'no_en_extracto' => 0,
            'ambiguos'      => 0,
            'ya_correctos'  => 0,
            'recuperados'   => 0,
            'conflictos'    => 0,
            'sobrescritos'  => 0,
        ];

        $ejemplosRecuperados = [];
        $ejemplosConflicto = [];
        $aEscribir = [];

        foreach (DB::table('pacientes')->select('id', 'identificador_unico', 'id_historia')->cursor() as $pac) {
            $n['revisados']++;

            $identidad = $resolvedor->identidad($pac->identificador_unico);

            if ($identidad === null) {
                // Puede ser que el documento no sirva o que no este en el extracto.
                if (trim((string) $pac->identificador_unico) === '') {
                    $n['sin_documento']++;
                } else {
                    $n['no_en_extracto']++;
                }

                continue;
            }

            if ($identidad['ambiguo']) {
                $n['ambiguos']++;
                continue;
            }

            $nueva = $identidad['historia'];
            $actual = trim((string) $pac->id_historia);

            if ($actual === '') {
                $n['recuperados']++;
                $aEscribir[$pac->id] = $nueva;

                if (count($ejemplosRecuperados) < 6) {
                    $ejemplosRecuperados[] = sprintf('     doc %-14s  (vacia)  ->  %s',
                        $pac->identificador_unico, $nueva);
                }

                continue;
            }

            if ($actual === (string) $nueva) {
                $n['ya_correctos']++;
                continue;
            }

            // Ya tiene una historia distinta: no se pisa sin permiso explicito.
            $n['conflictos']++;

            if (count($ejemplosConflicto) < 6) {
                $ejemplosConflicto[] = sprintf('     doc %-14s  tiene %-10s  Servinte dice %s',
                    $pac->identificador_unico, $actual, $nueva);
            }

            if ($forzar) {
                $n['sobrescritos']++;
                $aEscribir[$pac->id] = $nueva;
            }
        }

        $seguimientos = 0;

        if ($aplicar && $aEscribir !== []) {
            $seguimientos = $this->escribir($aEscribir);
        }

        $this->informe($n, $ejemplosRecuperados, $ejemplosConflicto, $aplicar, $forzar, $seguimientos);

        return self::SUCCESS;
    }

    /**
     * Escribe las historias en pacientes y las replica a los seguimientos del
     * mismo paciente, igual que hace la pagina con los demas datos de
     * identidad del paciente.
     *
     * @param array<int,string> $aEscribir  id de paciente => historia
     * @return int  seguimientos actualizados
     */
    private function escribir(array $aEscribir): int
    {
        $seguimientos = 0;

        DB::transaction(function () use ($aEscribir, &$seguimientos) {
            foreach (array_chunk($aEscribir, 500, true) as $lote) {
                foreach ($lote as $pacienteId => $historia) {
                    DB::table('pacientes')->where('id', $pacienteId)
                        ->update(['id_historia' => $historia, 'updated_at' => now()]);

                    $seguimientos += DB::table('seguimiento_microbiologico')
                        ->where('paciente_id', $pacienteId)
                        ->update(['id_historia' => $historia, 'updated_at' => now()]);
                }
            }
        });

        return $seguimientos;
    }

    private function informe(array $n, array $recuperados, array $conflictos,
                             bool $aplicar, bool $forzar, int $seguimientos): void
    {
        $this->table(
            ['', 'pacientes'],
            [
                ['revisados',                              $this->n($n['revisados'])],
                ['sin documento',                          $this->n($n['sin_documento'])],
                ['no estan en este extracto',              $this->n($n['no_en_extracto'])],
                ['documento duplicado en Servinte',        $this->n($n['ambiguos'])],
                ['ya tenian la historia correcta',         $this->n($n['ya_correctos'])],
                ['RECUPERAN su historia clinica',          $this->n($n['recuperados'])],
                ['conflicto (tienen otra distinta)',       $this->n($n['conflictos'])],
                ['sobrescritos por --forzar',              $this->n($n['sobrescritos'])],
            ]
        );

        if ($recuperados !== []) {
            $this->line('  <options=bold>Historias que se recuperan</>');
            foreach ($recuperados as $e) { $this->line($e); }
            $this->line('');
        }

        if ($conflictos !== []) {
            $this->line('  <options=bold>Conflictos</> (no se tocan sin --forzar)');
            foreach ($conflictos as $e) { $this->line($e); }
            $this->line('');
        }

        $total = $n['recuperados'] + $n['sobrescritos'];

        if (! $aplicar) {
            $this->line('  <fg=yellow>Simulacion:</> no se escribio nada.');
            $this->line('  Para aplicar: <fg=cyan>php artisan servintec:aplicar-hc --aplicar</>');

            if ($n['conflictos'] > 0 && ! $forzar) {
                $this->line('  Los '.$this->n($n['conflictos']).' conflictos quedarian sin tocar. '
                    .'Agrega --forzar solo si Servinte debe mandar siempre.');
            }
        } else {
            $this->line('  <fg=green>Aplicado:</> '.$this->n($total).' pacientes y '
                .$this->n($seguimientos).' seguimientos actualizados.');
        }

        $this->line('');
        $this->line('  Nota: esto solo recupera la IDENTIDAD, que no depende de fechas.');
        $this->line('  El servicio y los antibioticos necesitan que el extracto cubra la');
        $this->line('  fecha de la muestra; revisa servintec_resoluciones para ver el detalle.');
        $this->line('');
    }

    private function n(int $v): string
    {
        return number_format($v, 0, ',', '.');
    }
}
