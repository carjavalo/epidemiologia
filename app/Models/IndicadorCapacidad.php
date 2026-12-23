<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/**
 * Camas instaladas de una sala desde una fecha. Reemplaza las columnas
 * «capa_inst» de la hoja de días cama.
 */
class IndicadorCapacidad extends Model
{
    protected $table = 'indicador_capacidades';

    protected $fillable = ['sala_id', 'camas', 'vigente_desde'];

    protected $casts = [
        'camas'         => 'integer',
        'vigente_desde' => 'date',
    ];

    public function sala()
    {
        return $this->belongsTo(IndicadorSala::class, 'sala_id');
    }
}
