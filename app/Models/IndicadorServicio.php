<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/**
 * Servicio de la app (ubicación de la muestra) asignado a una sala de
 * indicadores. Se busca por la clave normalizada del Estandarizador.
 */
class IndicadorServicio extends Model
{
    protected $table = 'indicador_sala_servicio';

    protected $fillable = ['servicio', 'clave', 'sala_id'];

    public function sala()
    {
        return $this->belongsTo(IndicadorSala::class, 'sala_id');
    }
}
