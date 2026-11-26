<?php

namespace App\Console\Commands;

use App\Support\ConsolidadoServintec;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;

/**
 * Reconstruye servintec_episodios desde las tablas crudas.
 *
 * El importador ya lo hace al terminar; este comando existe para poder
 * rehacerlo sin volver a leer el Excel (por ejemplo si se cambia la regla de
 * como se calcula el servicio actual).
 */
class ConsolidarServintec extends Command
{
    protected $signature = 'servintec:consolidar';

    protected $description = 'Reconstruye el resumen por episodio (servintec_episodios) desde las tablas crudas';

    public function handle(): int
    {
        if (DB::table('servintec_grupo1')->doesntExist()) {
            $this->error('No hay nada cargado. Corre primero servintec:importar.');

            return self::FAILURE;
        }

        $this->line('');
        $this->line('  Reconstruyendo servintec_episodios...');

        $c = ConsolidadoServintec::reconstruir();

        $this->line('');
        $this->table(
            ['', 'episodios'],
            [
                ['total',                        $this->n($c['episodios'])],
                ['con fecha ubicable',           $this->n($c['con_fecha'])],
                ['SIN ninguna fecha',            $this->n($c['sin_fecha'])],
                ['con movimiento (servicios)',   $this->n($c['con_movimiento'])],
                ['con servicio identificado',    $this->n($c['con_servicio'])],
                ['abiertos al corte',            $this->n($c['abiertos_corte'])],
                ['egresados',                    $this->n($c['egresados'])],
                ['con diagnostico',              $this->n($c['con_diagnostico'])],
                ['con orden de medicamento',     $this->n($c['con_orden'])],
            ]
        );

        $corte = DB::table('servintec_cargas')->where('estado', 'completada')
            ->latest('id')->value('corte_hasta');

        if ($corte !== null) {
            $this->line('  Los '.$this->n($c['abiertos_corte']).' episodios abiertos se mostraran como');
            $this->line('  "servicio actual · al '.date('d/m/Y', strtotime($corte)).'".');
        }

        $this->line('');

        return self::SUCCESS;
    }

    private function n(int $v): string
    {
        return number_format($v, 0, ',', '.');
    }
}
