<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/**
 * Grupo de clasificación de servicios (UCI adulto, hospitalización adulto…).
 * Su color pinta las tarjetas de servicio en Registros. El nombre es opcional:
 * hay servicios que solo comparten color, sin un grupo definido.
 */
class ServicioGrupo extends Model
{
    protected $table = 'servicio_grupos';

    protected $fillable = ['nombre', 'color', 'orden'];

    protected $casts = ['orden' => 'integer'];

    public function servicios()
    {
        return $this->hasMany(Servicio::class, 'grupo_id')->orderBy('nombre');
    }

    /**
     * Cómo se nombra el grupo en listas y leyendas: su nombre o, si no tiene,
     * los servicios que comparten el color. Con $max se cortan los que pasen de
     * ahí («Ana Frank, Anhelo de Vida y 4 más»).
     */
    public function etiqueta(?int $max = 2): string
    {
        if ($this->nombre !== null) {
            return $this->nombre;
        }

        $nombres = $this->servicios->pluck('nombre');
        if ($nombres->isEmpty()) {
            return "Sin nombre ({$this->color})";
        }

        return $max === null || $nombres->count() <= $max
            ? $nombres->implode(', ')
            : $nombres->take($max)->implode(', ') . ' y ' . ($nombres->count() - $max) . ' más';
    }

    public static function rules($id = null): array
    {
        return [
            'nombre' => ['nullable', 'string', 'max:80', 'unique:servicio_grupos,nombre,' . $id],
            'color'  => ['required', 'regex:/^#[0-9A-Fa-f]{6}$/'],
        ];
    }

    public static function messages(): array
    {
        return [
            'nombre.max'     => 'El nombre del grupo no puede pasar de 80 caracteres.',
            'nombre.unique'  => 'Ya existe un grupo con ese nombre.',
            'color.required' => 'Elige un color para el grupo.',
            'color.regex'    => 'El color debe tener la forma #RRGGBB.',
        ];
    }

    public function setColorAttribute($valor): void
    {
        $this->attributes['color'] = strtoupper((string) $valor);
    }

    /**
     * Color del texto que se lee bien sobre el color del grupo: oscuro sobre
     * colores claros, blanco sobre oscuros (luminancia relativa WCAG).
     */
    public function colorTexto(): string
    {
        return self::textoSobre($this->color);
    }

    /**
     * Variables CSS de los bloques en Registros: el color exacto (ícono), su
     * versión intensa (borde), el mismo color al 15 % (fondo; 26 = 0,15 × 255)
     * y el texto del ícono.
     */
    public function estiloBloque(): string
    {
        return "--tile-bg:{$this->color};--tile-borde:" . self::bordeDe($this->color)
            . ";--tile-suave:{$this->color}26;--tile-fg:{$this->colorTexto()};";
    }

    /**
     * Borde de un bloque: el mismo tono, más oscuro y saturado si el color es muy
     * claro (amarillo o rosado pastel), que si no se pierde contra la página. Los
     * demás quedan igual. Se calcula en OKLCH para que no cambie de tono.
     */
    public static function bordeDe(?string $hex): string
    {
        $limpio = ltrim((string) $hex, '#');
        if (strlen($limpio) !== 6 || ! ctype_xdigit($limpio)) {
            return (string) $hex;
        }

        [$r, $g, $b] = array_map(function (string $par): float {
            $v = hexdec($par) / 255;

            return $v <= 0.04045 ? $v / 12.92 : (($v + 0.055) / 1.055) ** 2.4;
        }, str_split($limpio, 2));

        $l = (0.4122214708 * $r + 0.5363325363 * $g + 0.0514459929 * $b) ** (1 / 3);
        $m = (0.2119034982 * $r + 0.6806995451 * $g + 0.1073969566 * $b) ** (1 / 3);
        $s = (0.0883024619 * $r + 0.2817188376 * $g + 0.6299787005 * $b) ** (1 / 3);

        $luz = 0.2104542553 * $l + 0.793617785 * $m - 0.0040720468 * $s;
        if ($luz <= 0.8) {
            return '#' . strtoupper($limpio);
        }

        $a = 1.9779984951 * $l - 2.428592205 * $m + 0.4505937099 * $s;
        $c = 0.0259040371 * $l + 0.7827717662 * $m - 0.808675766 * $s;
        $croma = min(hypot($a, $c) * 2.3, 0.14);
        $tono = atan2($c, $a);
        $luz *= 0.85;
        $a = $croma * cos($tono);
        $c = $croma * sin($tono);

        $l = ($luz + 0.3963377774 * $a + 0.2158037573 * $c) ** 3;
        $m = ($luz - 0.1055613458 * $a - 0.0638541728 * $c) ** 3;
        $s = ($luz - 0.0894841775 * $a - 1.291485548 * $c) ** 3;

        $canales = [
            4.0767416621 * $l - 3.3077115913 * $m + 0.2309699292 * $s,
            -1.2684380046 * $l + 2.6097574011 * $m - 0.3413193965 * $s,
            -0.0041960863 * $l - 0.7034186147 * $m + 1.707614701 * $s,
        ];

        return '#' . implode('', array_map(function (float $v): string {
            $v = min(1, max(0, $v));
            $v = $v <= 0.0031308 ? $v * 12.92 : 1.055 * $v ** (1 / 2.4) - 0.055;

            return sprintf('%02X', (int) round(255 * $v));
        }, $canales));
    }

    public static function textoSobre(?string $hex): string
    {
        $hex = ltrim((string) $hex, '#');
        if (strlen($hex) !== 6 || ! ctype_xdigit($hex)) {
            return '#ffffff';
        }

        $canal = function (string $par): float {
            $c = hexdec($par) / 255;
            return $c <= 0.03928 ? $c / 12.92 : (($c + 0.055) / 1.055) ** 2.4;
        };
        $l = 0.2126 * $canal(substr($hex, 0, 2))
           + 0.7152 * $canal(substr($hex, 2, 2))
           + 0.0722 * $canal(substr($hex, 4, 2));

        // Contraste contra #1f2937 (L≈0.0195) frente a contraste contra blanco.
        $contraOscuro = ($l + 0.05) / (0.0195 + 0.05);
        $contraBlanco = 1.05 / ($l + 0.05);

        return $contraOscuro >= $contraBlanco ? '#1f2937' : '#ffffff';
    }
}
