<?php

namespace App\Console\Commands;

use App\Models\Procedimiento;
use App\Support\CruceFechas;
use App\Support\MaestroPacientes;
use App\Support\ReflejoProa;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;

/**
 * Crea en la base de pacientes a los que solo están en órdenes de PROA
 * cargadas con el formato anterior, que guardaba la orden sin su paciente, y
 * cruza con microbiología todo lo que ya estaba cargado. Al importar solo se
 * cruzan los pacientes que vienen en el archivo; esto pone al día a los demás.
 *
 * Por defecto SOLO SIMULA. Para escribir hay que pasar --aplicar.
 */
class CrearPacientesDeProa extends Command
{
    protected $signature = 'proa:crear-pacientes
                            {--aplicar : Guarda los cambios (sin esta opción solo simula)}';

    protected $description = 'Simula (o guarda) los pacientes que faltan de las órdenes de PROA ya cargadas y su cruce con microbiología';

    public function handle(): int
    {
        $aplicar = (bool) $this->option('aplicar');

        $r = DB::transaction(function () use ($aplicar) {
            $unidas = MaestroPacientes::vincularDosis();
            $maestro = new MaestroPacientes();
            $sinNombre = 0;

            // La más reciente de cada documento; las de fecha futura (mal
            // digitadas), al final.
            $ordenes = DB::table('deta_procedimientos')->whereNull('paciente_id')->where('es_antimicrobiano', true)
                ->whereNotNull('Num_Ident')->where('Num_Ident', '<>', '')->orderBy('Num_Ident')
                ->orderByRaw('CASE WHEN Fec_Sumistro > ? THEN 1 ELSE 0 END', [now()->format('Y-m-d')])
                ->orderByDesc('Fec_Sumistro')->orderByDesc('id')
                ->get(['Num_Ident', 'Medico_Trata', 'Hist_Clinica', 'Tipo_Ident', 'Sexo', 'Nom_Eps', 'F_Ingreso', 'Fec_Sumistro'])
                ->unique('Num_Ident');

            foreach ($ordenes as $o) {
                if (blank($o->Medico_Trata)) {
                    $sinNombre++;
                    continue;
                }

                $maestro->desdeProa([
                    'documento'      => trim($o->Num_Ident),
                    // Pese al nombre, esta columna guarda el del paciente.
                    'nombre'         => trim($o->Medico_Trata),
                    'historia'       => $o->Hist_Clinica ? (string) $o->Hist_Clinica : null,
                    'tipo_documento' => $o->Tipo_Ident ? mb_strtoupper(trim($o->Tipo_Ident)) : null,
                    'sexo'           => Procedimiento::normalizarSexo($o->Sexo),
                    'nacimiento'     => null,
                    'eps'            => $o->Nom_Eps ?: null,
                    'ingreso'        => $o->F_Ingreso,
                    'fecha'          => $o->Fec_Sumistro ? substr((string) $o->Fec_Sumistro, 0, 10) : null,
                ]);
            }

            $unidas += MaestroPacientes::vincularDosis();
            $quedan = DB::table('deta_procedimientos')->whereNull('paciente_id')->where('es_antimicrobiano', true)->count();

            $conProa = DB::table('deta_procedimientos')->whereNotNull('paciente_id')->where('es_antimicrobiano', true)
                ->distinct()->pluck('paciente_id')->all();
            $cruce = CruceFechas::completarMuestras($conProa);
            ReflejoProa::dePacientes($conProa);

            if (! $aplicar) {
                DB::rollBack();
                DB::beginTransaction();
            }

            return ['creados' => $maestro->creados(), 'unidas' => $unidas, 'sinNombre' => $sinNombre, 'quedan' => $quedan] + $cruce;
        });

        $this->line($aplicar ? 'Cambios guardados.' : 'SIMULACIÓN: no se escribió nada.');
        $this->table(['', 'Cantidad'], [
            ['Pacientes nuevos', $r['creados']],
            ['Órdenes que quedan unidas a su paciente', $r['unidas']],
            ['Documentos sin nombre (no se crean)', $r['sinNombre']],
            ['Órdenes que siguen sin paciente', $r['quedan']],
            ['Muestras de la misma hospitalización que sus antibióticos', $r['relacionadas']],
            ['Muestras que reciben fecha de ingreso, EPS u otro dato que tenían vacío', $r['completadas']],
        ]);

        if (! $aplicar) {
            $this->line('Para guardarlo: php artisan proa:crear-pacientes --aplicar');
        }

        return self::SUCCESS;
    }
}
