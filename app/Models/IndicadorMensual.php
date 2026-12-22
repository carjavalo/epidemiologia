<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/**
 * Lo que se digita cada mes por sala: días cama y días de cada dispositivo.
 */
class IndicadorMensual extends Model
{
    protected $table = 'indicador_mensual';

    /** Campos de captura, en el orden de la pantalla. */
    public const CAMPOS = [
        'dias_cama_ocupada', 'dias_cama_disponible',
        'dias_urinario', 'dias_ventilador', 'dias_picc', 'dias_cvc',
    ];

    protected $fillable = [
        'sala_id', 'anio', 'mes',
        'dias_cama_ocupada', 'dias_cama_disponible',
        'dias_urinario', 'dias_ventilador', 'dias_picc', 'dias_cvc',
        'fuente', 'actualizado_por',
    ];

    protected $casts = [
        'anio'                 => 'integer',
        'mes'                  => 'integer',
        'dias_cama_ocupada'    => 'integer',
        'dias_cama_disponible' => 'integer',
        'dias_urinario'        => 'integer',
        'dias_ventilador'      => 'integer',
        'dias_picc'            => 'integer',
        'dias_cvc'             => 'integer',
    ];

    public function sala()
    {
        return $this->belongsTo(IndicadorSala::class, 'sala_id');
    }
}
