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
        // 'servinte' si el paciente lo creo el extracto de SERVINTE.
        'origen',
        'servinte_corte',
    ];

    protected $casts = [
        'fecha_nacimiento' => 'date',
        'servinte_corte'   => 'date',
    ];

    public function seguimientos()
    {
        return $this->hasMany(EpidemiologiaRegistro::class, 'paciente_id');
    }
}
