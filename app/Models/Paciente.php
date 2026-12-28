<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class Paciente extends Model
{
    protected $table = 'pacientes';

    protected $fillable = [
        'nombre',
        // Historia clínica del hospital. La alimenta SERVINTE, no el archivo
        // de microbiología (ver App\Support\ResolucionServinte).
        'id_historia',
        // Código interno del laboratorio (LIS/Epicenter). Hasta octubre de 2026
        // este valor vivía por error en id_historia.
        'codigo_lis',
        'fecha_nacimiento',
        'sexo',
        'identificador_unico',
        'tipo_identificacion',
        // Datos complementarios que aporta SERVINTE y que cada muestra del
        // paciente hereda (ver App\Support\ComplementosServinte).
        'asegurador',
        'departamento',
        'municipio',
        // De dónde salió: 'servinte', 'proa', o vacío si llegó por microbiología. Los
        // de 'proa' se borran al quedarse sin órdenes ni muestras (ver MaestroPacientes).
        'origen',
        'servinte_corte',
        // Fecha de la orden de PROA que dio el asegurador (ver App\Support\MaestroPacientes).
        'proa_corte',
    ];

    protected $casts = [
        'fecha_nacimiento' => 'date',
        'servinte_corte'   => 'date',
        'proa_corte'       => 'date',
    ];

    public function seguimientos()
    {
        return $this->hasMany(EpidemiologiaRegistro::class, 'paciente_id');
    }

    /** Órdenes de PROA. */
    public function dosis()
    {
        return $this->hasMany(Procedimiento::class, 'paciente_id');
    }
}
