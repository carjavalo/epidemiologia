<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Builder;

class Microorganismo extends Model
{
    /**
     * The table associated with the model.
     *
     * @var string
     */
    protected $table = 'microorganismos';

    /**
     * The attributes that are mass assignable.
     *
     * @var array<int, string>
     */
    protected $fillable = [
        'descripcion',
        'es_toxico',
        'aviso',
    ];

    /**
     * The attributes that should be cast.
     *
     * @var array<string, string>
     */
    protected $casts = [
        'es_toxico' => 'boolean',
        'created_at' => 'datetime',
        'updated_at' => 'datetime',
    ];

    /**
     * Validation rules for the model.
     *
     * @return array<string, mixed>
     */
    public static function rules($id = null): array
    {
        return [
            'descripcion' => [
                'required',
                'string',
                'max:150',
                'unique:microorganismos,descripcion,' . $id,
            ],
            'es_toxico' => ['nullable', 'boolean'],
            'aviso'     => ['nullable', 'string', 'max:500'],
        ];
    }

    /**
     * Validation messages for the model.
     *
     * @return array<string, string>
     */
    public static function messages(): array
    {
        return [
            'descripcion.required' => 'La descripción es obligatoria.',
            'descripcion.string' => 'La descripción debe ser una cadena de texto.',
            'descripcion.max' => 'La descripción no puede exceder los 150 caracteres.',
            'descripcion.unique' => 'Ya existe un microorganismo con esta descripción.',
        ];
    }

    /**
     * Scope para búsqueda global en el modelo.
     *
     * @param Builder $query
     * @param string $search
     * @return Builder
     */
    public function scopeSearch(Builder $query, string $search): Builder
    {
        return $query->where('descripcion', 'LIKE', "%{$search}%");
    }

    /**
     * Microorganismos marcados como tóxicos, con la clave para reconocerlos
     * dentro del nombre que trae el laboratorio y el aviso que se muestra.
     *
     * @return array<int, array{nombre:string, clave:string, aviso:string}>
     */
    public static function toxicos(): array
    {
        static $cache = null;

        return $cache ??= static::query()->where('es_toxico', true)->orderBy('descripcion')->get()
            ->map(fn (self $m) => [
                'nombre' => $m->descripcion,
                'clave'  => \App\Support\Estandarizador::clave($m->descripcion),
                'aviso'  => $m->aviso ?: 'Este microorganismo está marcado como tóxico en el catálogo.',
            ])
            ->filter(fn ($t) => $t['clave'] !== '')
            ->values()->all();
    }

    /**
     * Aviso del microorganismo tóxico que aparece en un nombre del laboratorio
     * («Clostridium difficile toxin A/B» contiene «Clostridium difficile»),
     * o null si no es tóxico. Compara palabras completas.
     */
    public static function avisoToxico(?string $nombre): ?array
    {
        $clave = ' ' . \App\Support\Estandarizador::clave($nombre) . ' ';
        if (trim($clave) === '') {
            return null;
        }

        foreach (static::toxicos() as $t) {
            if (str_contains($clave, ' ' . $t['clave'] . ' ')) {
                return $t;
            }
        }

        return null;
    }
}
