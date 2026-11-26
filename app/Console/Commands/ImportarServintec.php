<?php

namespace App\Console\Commands;

use App\Support\ImportadorServintec;
use Illuminate\Console\Command;

/**
 * Cara de consola del importador de SERVINTE.
 *
 * La logica vive en App\Support\ImportadorServintec, porque la comparte con la
 * pagina de importar datos. Aqui solo se leen las opciones y se imprime el
 * resultado.
 *
 *   php artisan servintec:importar "ruta/datos1001-1016.xlsx" --simular
 *   php artisan servintec:importar "ruta/datos1001-1016.xlsx"
 */
class ImportarServintec extends Command
{
    protected $signature = 'servintec:importar
                            {archivo : Ruta del Excel crudo de SERVINTE}
                            {--simular : Lee y cuenta sin escribir en la base}
                            {--limite=0 : Procesa solo las primeras N filas de cada hoja (para probar)}
                            {--hojas= : Hojas a importar, separadas por coma (grupo1,grupo2,cie10,medicamentos)}';

    protected $description = 'Importa el extracto crudo de SERVINTE (Grupo1, Grupo2, CIe10, MedicaInsumos)';

    public function handle(): int
    {
        $ruta = $this->argument('archivo');

        if (! is_file($ruta)) {
            $this->error("No existe el archivo: {$ruta}");

            return self::FAILURE;
        }

        $simular = (bool) $this->option('simular');
        $limite  = (int) $this->option('limite');
        $hojas   = $this->hojasPedidas();

        $this->line('');
        $this->line('  <fg=cyan>Archivo:</> '.basename($ruta).'  ('.$this->pesoLegible($ruta).')');
        $this->line('  <fg=cyan>Hojas:</>   '.implode(', ', $hojas));
        $this->line('  <fg=cyan>Modo:</>    '.($simular
            ? '<fg=yellow>SIMULACION</> (no escribe nada)'
            : '<fg=green>APLICAR</> (escribe en la base)'));

        if ($limite > 0) {
            $this->line("  <fg=cyan>Limite:</>  {$limite} filas por hoja");
        }

        $this->line('');

        $importador = new ImportadorServintec(fn (string $m) => $this->line('  '.$m));
        $r = $importador->importar($ruta, $hojas, $simular, $limite);

        if (! $r['ok']) {
            $this->line('');
            $this->error('Fallo la importacion: '.$r['error']);

            foreach ($r['avisos'] as $aviso) {
                $this->warn('  '.$aviso);
            }

            return self::FAILURE;
        }

        $this->resumen($r);

        return self::SUCCESS;
    }

    /** Hojas a procesar, respetando el orden de dependencia. */
    private function hojasPedidas(): array
    {
        $todas = ImportadorServintec::hojasDisponibles();
        $opcion = trim((string) $this->option('hojas'));

        if ($opcion === '') {
            return $todas;
        }

        $pedidas = array_filter(array_map('trim', explode(',', strtolower($opcion))));
        $validas = array_values(array_intersect($todas, $pedidas));

        if ($validas === []) {
            $this->warn('Ninguna hoja valida en --hojas; se procesan todas.');

            return $todas;
        }

        return $validas;
    }

    private function pesoLegible(string $ruta): string
    {
        $bytes = filesize($ruta) ?: 0;

        return number_format($bytes / 1048576, 1, ',', '.').' MB';
    }

    private function resumen(array $r): void
    {
        $this->line('');
        $this->line('  <options=bold>Resumen</>');

        $filas = [];

        foreach ($r['hojas'] as $clave => $dato) {
            $filas[] = [
                $clave,
                $this->n($dato['filas']),
                $this->n($dato['escritas']),
                $this->n($dato['omitidas']),
            ];
        }

        $this->table(
            ['hoja', 'leidas', $r['simulado'] ? 'validas' : 'escritas', 'omitidas'],
            $filas
        );

        if ($r['avisos'] !== []) {
            $this->line('  <options=bold>Avisos</>');
            foreach ($r['avisos'] as $aviso) {
                $this->warn('     '.$aviso);
            }
            $this->line('');
        }

        if ($r['episodios'] !== []) {
            $this->line('     '.$this->n($r['episodios']['episodios']).' episodios, '
                .$this->n($r['episodios']['con_fecha']).' con fecha ubicable, '
                .$this->n($r['episodios']['con_servicio']).' con servicio.');
            $this->line('');
        }

        if ($r['corte_desde'] !== null) {
            $this->line("  Periodo del extracto: <fg=cyan>{$r['corte_desde']}</> a <fg=cyan>{$r['corte_hasta']}</>");
            $this->line('  Lo que este abierto al <fg=cyan>'.$r['corte_hasta'].'</> se mostrara como "servicio actual".');
        }

        if ($r['simulado']) {
            $this->line('');
            $this->line('  <fg=yellow>Simulacion:</> no se escribio nada. Repite sin --simular para aplicar.');
        } else {
            $this->line('');
            $this->line("  Carga registrada con id <fg=green>{$r['carga_id']}</> en servintec_cargas.");
        }

        $this->line('');
    }

    private function n(int $v): string
    {
        return number_format($v, 0, ',', '.');
    }
}
