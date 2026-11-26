<?php

namespace App\Console\Commands;

use App\Support\Identidad;
use App\Support\ResolucionServinte;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;

/**
 * Cruza los registros de microbiologia contra el extracto de SERVINTE y deja
 * el resultado escrito en servintec_resoluciones.
 *
 * NO toca la tabla pacientes ni los seguimientos: solo escribe la bitacora.
 * Aplicar la historia clinica recuperada es un paso aparte, para que se pueda
 * revisar el resultado antes de modificar datos del equipo.
 */
class CruzarServintec extends Command
{
    protected $signature = 'servintec:cruzar
                            {--desde= : Procesar solo muestras desde esta fecha (AAAA-MM-DD)}
                            {--hasta= : Procesar solo muestras hasta esta fecha (AAAA-MM-DD)}';

    protected $description = 'Cruza microbiologia contra Servinte y escribe la bitacora de resoluciones';

    private const LOTE = 1000;

    public function handle(): int
    {
        $resolvedor = new ResolucionServinte(precargar: true);

        if (! $resolvedor->hayExtracto()) {
            $this->error('No hay un extracto de Servinte cargado y completado.');
            $this->line('  Corre primero: php artisan servintec:importar "ruta/al.xlsx"');

            return self::FAILURE;
        }

        if (DB::table('servintec_episodios')->doesntExist()) {
            $this->error('Falta el resumen por episodio. Corre: php artisan servintec:consolidar');

            return self::FAILURE;
        }

        $this->line('');
        $this->line('  <fg=cyan>Extracto:</> carga #'.$resolvedor->cargaId().', cortado al '.$resolvedor->corte());

        $consulta = DB::table('seguimiento_microbiologico')
            ->select('id', 'paciente_id', 'identificador_unico', 'fecha_toma_muestra');

        if ($d = $this->option('desde')) { $consulta->where('fecha_toma_muestra', '>=', $d); }
        if ($h = $this->option('hasta')) { $consulta->where('fecha_toma_muestra', '<=', $h); }

        $total = (clone $consulta)->count();
        $this->line('  <fg=cyan>Registros:</> '.$this->n($total).' seguimientos de microbiologia');
        $this->line('');

        DB::table('servintec_resoluciones')->delete();

        $porEstado = [];
        $porMotivo = [];
        $porConfianza = [];
        $lote = [];
        $hechos = 0;

        foreach ($consulta->orderBy('id')->cursor() as $s) {
            $r = $resolvedor->anclar($s->identificador_unico, $s->fecha_toma_muestra);

            $porEstado[$r['estado']] = ($porEstado[$r['estado']] ?? 0) + 1;

            if ($r['motivo'] !== null) {
                $porMotivo[$r['motivo']] = ($porMotivo[$r['motivo']] ?? 0) + 1;
            }

            if ($r['confianza'] !== null) {
                $porConfianza[$r['confianza']] = ($porConfianza[$r['confianza']] ?? 0) + 1;
            }

            $lote[] = [
                'carga_id'          => $resolvedor->cargaId(),
                'seguimiento_id'    => $s->id,
                'paciente_id'       => $s->paciente_id,
                'documento_norm'    => Identidad::documento($s->identificador_unico) ?: null,
                'fecha_toma'        => $s->fecha_toma_muestra ?: null,
                'estado'            => $r['estado'],
                'motivo'            => $r['motivo'],
                'confianza'         => $r['confianza'],
                'episodio'          => $r['episodio'],
                'historia_servinte' => $r['historia'],
                'dias_distancia'    => $r['dias'],
                'n_candidatos'      => $r['n_candidatos'],
                'candidatos'        => $r['candidatos'] === [] ? null : json_encode($r['candidatos']),
                'created_at'        => now(),
                'updated_at'        => now(),
            ];

            $hechos++;

            if (count($lote) >= self::LOTE) {
                DB::table('servintec_resoluciones')->insert($lote);
                $lote = [];
                $this->line('     '.$this->n($hechos).' de '.$this->n($total).'...');
            }
        }

        if ($lote !== []) {
            DB::table('servintec_resoluciones')->insert($lote);
        }

        $this->informe($total, $porEstado, $porMotivo, $porConfianza);

        return self::SUCCESS;
    }

    private function informe(int $total, array $porEstado, array $porMotivo, array $porConfianza): void
    {
        $this->line('');
        $this->line('  <options=bold>Resultado del cruce</>');

        $filas = [];

        foreach (['resuelto', 'ambiguo', 'pendiente'] as $estado) {
            $n = $porEstado[$estado] ?? 0;
            $filas[] = [
                $estado,
                $this->n($n),
                $total ? number_format(100 * $n / $total, 1, ',', '.').' %' : '-',
            ];
        }

        $this->table(['estado', 'registros', 'del total'], $filas);

        if ($porConfianza !== []) {
            $this->line('  De los resueltos:');
            foreach ($porConfianza as $c => $n) {
                $etiqueta = $c === 'exacta'
                    ? 'la fecha cae dentro de la atencion'
                    : 'atencion anterior mas cercana (aproximado)';
                $this->line('     '.str_pad($this->n($n), 8).$etiqueta);
            }
            $this->line('');
        }

        if ($porMotivo !== []) {
            $this->line('  <options=bold>Por que quedaron pendientes</>');
            arsort($porMotivo);

            $filas = [];

            foreach ($porMotivo as $motivo => $n) {
                $filas[] = [$motivo, $this->n($n), ResolucionServinte::explicacion($motivo)];
            }

            $this->table(['motivo', 'registros', 'que significa'], $filas);
        }

        $this->line('  Todo quedo escrito en servintec_resoluciones.');
        $this->line('  Para ver un caso: SELECT * FROM servintec_resoluciones WHERE seguimiento_id = ?;');
        $this->line('');
    }

    private function n(int $v): string
    {
        return number_format($v, 0, ',', '.');
    }
}
